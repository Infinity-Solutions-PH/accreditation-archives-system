<?php

namespace App\Http\Controllers;

use App\Models\File;
use App\Models\User;
use Inertia\Inertia;
use Illuminate\Http\Request;
use App\Models\FileAccessRequest;
use App\Services\ChunkedUploadService;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use App\Http\Requests\UploadChunkRequest;
use App\Http\Requests\CreateTempFileRequest;
use Illuminate\Support\Facades\Notification;
use App\Notifications\FileDeletedNotification;
use App\Notifications\FilePermissionApprovedNotification;
use App\Notifications\FilePermissionRequestedNotification;

class FileController extends Controller
{
    public function __construct(
        protected ChunkedUploadService $service
    ) {
        Inertia::setRootView('layouts/app');
    }

    private function checkActive() {
        /** @var \App\Models\User|null $user */
        $user = auth('web')->user();
        if ($user && $user->is_active === false) {
            abort(403, 'Inactive users cannot upload or modify files.');
        }
    }

    // 1️⃣ Create temporary metadata
    public function temp(CreateTempFileRequest $request)
    {
        $this->checkActive();
        $file = $this->service->createTemporaryMetadata($request->validated());

        return response()->json(['tmp_id' => $file->tmp_id]);
    }

    // 2️⃣ Upload chunk
    public function uploadChunk(UploadChunkRequest $request)
    {
        $this->checkActive();
        $file = File::where('tmp_id', $request->tmp_id)->firstOrFail();
        $this->service->saveChunk($file, $request->file('chunk'), $request->index);

        return response()->json(['status' => 'ok']);
    }

    // 3️⃣ Complete upload
    public function complete(Request $request)
    {
        $this->checkActive();
        $request->validate(['tmp_id' => 'required|string|exists:files,tmp_id']);

        $file = File::where('tmp_id', $request->tmp_id)->firstOrFail();
        $this->service->mergeChunks($file);

        return response()->json(['status' => 'completed']);
    }

    // 4️⃣ Update metadata
    public function updateMetadata(Request $request)
    {
        $this->checkActive();

        $user = auth()->user();
        if ($user) {
            $metadata = $request->input('metadata', []);
            if (!isset($metadata['college_id']) && $user->college_id) {
                $metadata['college_id'] = $user->college_id;
            }
            if (!isset($metadata['program_id']) && $user->program_id) {
                $metadata['program_id'] = $user->program_id;
            }
            $request->merge([
                'metadata' => $metadata,
            ]);
        }

        $rules = [
            'tmp_id' => 'required|string|exists:files,tmp_id',
            'metadata.title' => 'nullable|string|max:255',
            'metadata.description' => 'nullable|string|max:1000',
            'metadata.area_id' => ['nullable', 'exists:areas,id'],
            'metadata.accreditation_event_id' => ['nullable', 'exists:accreditation_events,id'],
            'metadata.subfolder' => ['nullable', 'string', 'max:255'],
            'metadata.parameter' => ['nullable', 'string', 'max:255'],
            'metadata.parameter_folder' => ['nullable', 'string', 'max:255'],
            'metadata.level' => ['nullable', 'int'],
            'metadata.is_general' => ['nullable', 'boolean']
        ];

        if ($user) {
            if ($user->hasRole('taskforce')) {
                $rules['metadata.college_id'] = ['required', 'exists:colleges,id'];
                $rules['metadata.program_id'] = ['required', 'exists:programs,id'];
            } elseif ($user->hasRole('college_officer')) {
                $rules['metadata.college_id'] = ['required', 'exists:colleges,id'];
                $isGeneral = $request->has('metadata.is_general') 
                    ? filter_var($request->input('metadata.is_general'), FILTER_VALIDATE_BOOLEAN) 
                    : true;
                $rules['metadata.program_id'] = [$isGeneral ? 'nullable' : 'required', 'exists:programs,id'];
            } else {
                $rules['metadata.college_id'] = ['nullable', 'exists:colleges,id'];
                $rules['metadata.program_id'] = ['nullable', 'exists:programs,id'];
            }
        } else {
            $rules['metadata.college_id'] = ['nullable', 'exists:colleges,id'];
            $rules['metadata.program_id'] = ['nullable', 'exists:programs,id'];
        }

        $request->validate($rules, [
            'metadata.college_id.required' => 'A college must be assigned to your account to upload files.',
            'metadata.program_id.required' => 'A program must be assigned to your account to upload files.',
        ]);

        $file = File::where('tmp_id', $request->tmp_id)->firstOrFail();
        
        // Authorization check for existing files (replacement/update)
        if ($file->path) {
            if ($errorResponse = $this->checkOwnerAndLock($request, $file, 'edit')) {
                return $errorResponse;
            }
        }

        $this->service->updateMetadata($file, $request->metadata);

        return response()->json(['status' => 'ok']);
    }

    // 5️⃣ Abort upload
    public function abort(Request $request)
    {
        $this->checkActive();
        $request->validate(['tmp_id' => 'required|string|exists:files,tmp_id']);

        $file = File::where('tmp_id', $request->tmp_id)->first();
        if ($file) {
            $this->service->abort($file);
        }

        return response()->json(['status' => 'aborted']);
    }

    /**
     * Inline file viewer support
     */
    public function view(File $file)
    {
        $user = auth('web')->user() ?? auth('accreditor')->user();

        // Enforce the same accessibility scope
        $isAccessible = File::accessibleBy($user)->where('id', $file->id)->exists();
        abort_unless($isAccessible, 403, 'You do not have permission to view this file.');

        $cleanPath = str_replace('private/', '', $file->path);
        
        if (!Storage::disk('local')->exists($cleanPath)) {
            abort(404, 'File not found on disk.');
        }

        return Storage::disk('local')->response($cleanPath, $file->original_filename, [
            'Content-Disposition' => 'inline; filename="' . $file->original_filename . '"',
            'Content-Type' => Storage::disk('local')->mimeType($cleanPath)
        ]);
    }

    /**
     * Standard force-download support
     */
    public function download(File $file)
    {
        $user = auth('web')->user() ?? auth('accreditor')->user();

        $isAccessible = File::accessibleBy($user)->where('id', $file->id)->exists();
        abort_unless($isAccessible, 403, 'You do not have permission to download this file.');

        $cleanPath = str_replace('private/', '', $file->path);

        if (!Storage::disk('local')->exists($cleanPath)) {
            abort(404, 'File not found on disk.');
        }

        return Storage::disk('local')->download($cleanPath, $file->original_filename);
    }

    /**
     * Shared view via permanent link (UUID)
     */
    public function sharedView($uuid)
    {
        $file = File::where('uuid', $uuid)->with(['uploadedBy.googleInfo', 'college', 'program'])->firstOrFail();
        $user = auth('web')->user() ?? auth('accreditor')->user();

        // Check if user has access via existing scope logic
        $isAccessible = File::accessibleBy($user)->where('id', $file->id)->exists();
        
        // Also check if they have a pending request (User accounts only)
        $pendingRequest = null;
        if ($user instanceof User) {
            $pendingRequest = $file->accessRequests()
                ->where('user_id', $user->id)
                ->where('status', 'pending')
                ->first();
        }

        // Organization Boundary Enforcement (User accounts only)
        $orgRestricted = false;
        if ($user instanceof User && !$user->hasRole(['admin', 'ido_staff'])) {
            // If file has a college/program context, user must match it
            if ($file->college_id && $user->college_id != $file->college_id) {
                $orgRestricted = true;
            }
            if ($file->program_id && $user->program_id != $file->program_id) {
                $orgRestricted = true;
            }
        }

        return Inertia::render('Files/SharedView', [
            'file' => $file,
            'isAccessible' => $isAccessible,
            'isOrgRestricted' => $orgRestricted,
            'hasPendingRequest' => !!$pendingRequest,
            'viewUrl' => $isAccessible ? route('files.view', $file->id) : null
        ]);
    }

    /**
     * Request access to a restricted file
     */
    public function requestAccess(File $file)
    {
        $user = auth()->user();
        if (!$user) abort(401);

        // Check if already has access
        if (File::accessibleBy($user)->where('id', $file->id)->exists()) {
            return back()->with('message', 'You already have access to this file.');
        }

        // Create or update request
        $accessRequest = FileAccessRequest::updateOrCreate(
            ['file_id' => $file->id, 'user_id' => $user->id],
            ['status' => 'pending', 'reason' => request('reason')]
        );

        // Notify Uploader and Coordinators
        $uploader = $file->uploadedBy;
        $recipients = collect([$uploader]);

        // Find college coordinators/officers
        if ($file->college_id) {
            $coordinators = User::role(['college_officer', 'coordinator'])
                ->where('college_id', $file->college_id)
                ->get();
            $recipients = $recipients->concat($coordinators);
        }

        Notification::send($recipients->filter()->unique('id'), new FilePermissionRequestedNotification($file, $user));

        return back()->with('message', 'Access request submitted successfully.');
    }

    /**
     * Get users with access and pending requests
     */
    public function getShares(File $file)
    {
        $this->authorizeAccess($file);

        return response()->json([
            'shared_users' => $file->sharedWithUsers()->with('googleInfo')->get(),
            'pending_requests' => $file->accessRequests()->where('status', 'pending')->with('user.googleInfo')->get(),
        ]);
    }

    /**
     * Approve a file access request
     */
    public function approveAccess(FileAccessRequest $accessRequest)
    {
        $file = $accessRequest->file;
        $this->authorizeAccess($file);

        $accessRequest->update([
            'status' => 'approved',
            'handled_by' => auth()->id(),
            'handled_at' => now()
        ]);

        // Add to file_user_shares for persistent access
        $file->sharedWithUsers()->syncWithoutDetaching([$accessRequest->user_id => ['shared_by' => auth()->id()]]);

        // Notify User
        $accessRequest->user->notify(new FilePermissionApprovedNotification($file, auth()->user()->name));

        return back()->with('message', 'Access request approved.');
    }

    /**
     * Toggle lock state on a file (owner only)
     */
    public function toggleLock(Request $request, File $file)
    {
        $this->checkActive();
        $user = auth('web')->user();
        $isOwner = $user && (int) $file->uploaded_by === (int) $user->id;

        if (!$isOwner) {
            $msg = "You can't lock or unlock this file because you're not the owner.";
            return $request->expectsJson()
                ? response()->json(['message' => $msg], 403)
                : back()->withErrors(['message' => $msg]);
        }

        $file->is_locked = !$file->is_locked;
        $file->save();

        $actionVerb = $file->is_locked ? 'locked' : 'unlocked';
        $actionTitle = $file->is_locked ? 'Locked File' : 'Unlocked File';

        activity()
            ->useLog('file_management')
            ->event($actionVerb)
            ->performedOn($file)
            ->causedBy($user)
            ->withProperties([
                'action' => $actionTitle,
                'causer_name' => $user->name,
                'causer_email' => $user->email,
                'file_title' => $file->title,
                'filename' => $file->original_filename,
            ])
            ->log("{$user->name} {$actionVerb} file '{$file->title}' ({$file->original_filename})");

        $successMessage = $file->is_locked
            ? 'File locked successfully. Editing and deletion are now disabled.'
            : 'File unlocked successfully.';

        return $request->expectsJson()
            ? response()->json(['status' => 'ok', 'is_locked' => $file->is_locked, 'message' => $successMessage])
            : back()->with('message', $successMessage);
    }

    /**
     * Replace file content while keeping metadata
     */
    public function updateFile(Request $request, File $file)
    {
        $this->checkActive();
        if ($errorResponse = $this->checkOwnerAndLock($request, $file, 'edit')) {
            return $errorResponse;
        }

        $request->validate([
            'tmp_id' => 'nullable|string',
            'metadata.title' => 'nullable|string|max:255',
            'metadata.description' => 'nullable|string|max:1000',
        ]);

        $user = auth('web')->user();
        $wasReplaced = false;

        if ($request->filled('tmp_id') && $request->tmp_id !== $file->tmp_id) {
            $replacement = File::where('tmp_id', $request->tmp_id)->first();
            if ($replacement && $replacement->id !== $file->id) {
                $oldPath = str_replace('private/', '', (string) $file->path);
                if ($oldPath && Storage::disk('local')->exists($oldPath)) {
                    Storage::disk('local')->delete($oldPath);
                }

                $file->path = $replacement->path;
                $file->size = $replacement->size;
                $file->original_filename = $replacement->original_filename;
                $file->extension = $replacement->extension;
                $file->tmp_id = $replacement->tmp_id;
                $wasReplaced = true;

                Activity::where('subject_type', File::class)
                    ->where('subject_id', $replacement->id)
                    ->delete();
                $replacement->path = null;
                $replacement->saveQuietly();
                $replacement->delete();
            }
        }

        $metadata = $request->input('metadata', []);
        if (array_key_exists('title', $metadata) && $metadata['title'] !== null) {
            $file->title = $metadata['title'];
        }
        if (array_key_exists('description', $metadata)) {
            $file->description = $metadata['description'];
        }
        $file->save();

        if ($user) {
            $verb = $wasReplaced ? 'replaced and updated' : 'updated';
            activity()
                ->useLog('file_management')
                ->event($wasReplaced ? 'replaced' : 'updated')
                ->performedOn($file)
                ->causedBy($user)
                ->withProperties([
                    'action' => $wasReplaced ? 'Replaced File' : 'Updated File',
                    'causer_name' => $user->name,
                    'causer_email' => $user->email,
                    'file_title' => $file->title,
                    'filename' => $file->original_filename,
                ])
                ->log("{$user->name} {$verb} file '{$file->title}' ({$file->original_filename})");
        }

        return response()->json(['status' => 'ok', 'file' => $file->fresh()]);
    }

    /**
     * Search events for sharing (Role-aware)
     */
    public function searchEvents(Request $request)
    {
        $user = auth()->user();
        $query = \App\Models\AccreditationEvent::with(['college', 'program']);

        if ($user->hasRole('admin') || $user->hasRole('ido_staff')) {
            // Full access
        } elseif ($user->hasRole('coordinator') || $user->hasRole('college_officer')) {
            $query->where('college_id', $user->college_id);
        } elseif ($user->hasRole('taskforce')) {
            $query->where('college_id', $user->college_id)
                  ->where('program_id', $user->program_id);
        } else {
            $query->whereRaw('1 = 0');
        }

        if ($request->search) {
            $query->where('title', 'like', '%' . $request->search . '%');
        }

        $events = $query->latest()->take(10)->get()->map(function($event) use ($user) {
            $isArchived = $event->status === 'archived' || ($event->expires_at && $event->expires_at->isPast());
            
            // Stakeholders calculation
            $accreditors = $event->accreditors()->with('googleInfo')->get();
            
            // To be truly comprehensive, we'd add coordinators and taskforce members here
            // For now, let's just return the counts and avatars
            return [
                'id' => $event->id,
                'title' => $event->title,
                'program_code' => $event->program?->code,
                'level' => $event->level,
                'status' => $event->status,
                'is_selectable' => !($user->hasRole('taskforce') && $isArchived),
                'stakeholder_count' => $accreditors->count(), // simplified for now
                'stakeholders' => $accreditors->take(5)->map(fn($acc) => [
                    'name' => $acc->name,
                    'avatar' => $acc->googleInfo?->avatar
                ])
            ];
        });

        return response()->json($events);
    }

    /**
     * Search users for direct sharing (Role-aware)
     */
    public function searchUsers(Request $request)
    {
        $user = auth()->user();
        $query = User::with('googleInfo');

        if ($user->hasRole('admin') || $user->hasRole('ido_staff')) {
            // Full access
        } else {
            // Restricted to college
            $query->where('college_id', $user->college_id);
            if ($user->hasRole('taskforce')) {
                $query->where('program_id', $user->program_id);
            }
        }

        if ($request->search) {
            $query->where(function($q) use ($request) {
                $q->where('name', 'like', '%' . $request->search . '%')
                  ->orWhere('email', 'like', '%' . $request->search . '%');
            });
        }

        $users = $query->take(10)->get();

        return response()->json($users);
    }

    /**
     * Delete a file and its relationships
     */
    public function destroy(Request $request, File $file)
    {
        $this->checkActive();
        // 1. Authorize strictly owner-only and ensure file is unlocked
        if ($errorResponse = $this->checkOwnerAndLock($request, $file, 'delete')) {
            return $errorResponse;
        }

        $user = auth('web')->user();
        $destination = $this->service->resolveDestinationLabel($file);

        // 2. Identify associated events and notify stakeholders
        $events = $file->accreditationEvents()->with('college')->get();
        
        if ($events->isNotEmpty()) {
            $recipients = collect();
            foreach ($events as $event) {
                if ($event->college_id) {
                    $stakeholders = User::role(['taskforce', 'college_officer'])
                        ->where('college_id', $event->college_id)
                        ->get();
                    $recipients = $recipients->concat($stakeholders);
                }
            }
            
            $recipients = $recipients->unique('id');
            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, new FileDeletedNotification($file->title, $user->name));
            }
        }

        // 3. Log detailed deletion action with real user name
        activity()
            ->useLog('file_management')
            ->event('deleted')
            ->performedOn($file)
            ->causedBy($user)
            ->withProperties([
                'action' => 'Deleted File',
                'causer_name' => $user->name,
                'causer_email' => $user->email,
                'file_title' => $file->title,
                'filename' => $file->original_filename,
                'destination' => $destination,
            ])
            ->log("{$user->name} deleted file '{$file->title}' ({$file->original_filename}) from {$destination}");

        // 4. Clean up relationships
        $file->accreditationEvents()->detach();
        $file->sharedWithUsers()->detach();
        $file->accessRequests()->delete();

        // 5. Delete file (storage deletion is handled in File model's deleting event)
        $file->delete();

        return back()->with('message', 'File deleted successfully.');
    }

    /**
     * Export a CSV report of files
     */
    public function exportReport()
    {
        $user = auth()->user();
        
        if (!$user->hasRole(['admin', 'ido_staff', 'college_officer'])) {
            abort(403, 'You do not have permission to generate this report.');
        }

        $query = File::with(['uploadedBy', 'college', 'program']);

        // If college officer, restrict to their college
        if ($user->hasRole('college_officer') && !$user->hasRole(['admin', 'ido_staff'])) {
            $query->where('college_id', $user->college_id);
        }

        $files = $query->orderBy('created_at', 'desc')->get();

        $headers = [
            "Content-type"        => "text/csv",
            "Content-Disposition" => "attachment; filename=files_report.csv",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ];

        $callback = function() use($files) {
            $file = fopen('php://output', 'w');
            
            // Output BOM for UTF-8 CSV compatibility in Excel
            fputs($file, "\xEF\xBB\xBF");
            
            fputcsv($file, ['File Name', 'Owner', 'Date Uploaded', 'College', 'Program', 'Description/Tags']);

            foreach ($files as $f) {
                fputcsv($file, [
                    $f->title ?? $f->original_filename,
                    $f->uploadedBy ? $f->uploadedBy->name : 'Unknown',
                    $f->created_at ? $f->created_at->format('Y-m-d H:i:s') : '',
                    $f->college ? $f->college->name : 'N/A',
                    $f->program ? $f->program->name : 'N/A',
                    $f->description ?? '',
                ]);
            }

            fclose($file);
        };

        // Log the action
        activity()
            ->useLog('file_management')
            ->event('exported')
            ->causedBy($user)
            ->withProperties([
                'action' => 'Exported Report',
                'causer_name' => $user->name,
                'causer_email' => $user->email,
            ])
            ->log("{$user->name} generated files CSV report");

        return response()->stream($callback, 200, $headers);
    }

    private function checkOwnerAndLock(Request $request, File $file, string $action)
    {
        $user = auth('web')->user();
        $isOwner = $user && (int) $file->uploaded_by === (int) $user->id;

        if (!$isOwner) {
            $msg = $action === 'delete'
                ? "You can't delete this file because you're not the owner."
                : "You can't edit this file because you're not the owner.";

            return $request->expectsJson()
                ? response()->json(['message' => $msg], 403)
                : back()->withErrors(['message' => $msg]);
        }

        if ($file->is_locked) {
            $msg = $action === 'delete'
                ? 'This file is locked. Unlock it first before deleting.'
                : 'This file is locked. Unlock it first before editing.';

            return $request->expectsJson()
                ? response()->json(['message' => $msg], 423)
                : back()->withErrors(['message' => $msg]);
        }

        return null;
    }

    private function authorizeAccess(File $file)
    {
        $user = auth()->user();
        $isOwner = $file->uploaded_by === $user->id;
        $isHigher = $user->hasRole(['admin', 'ido_staff', 'college_officer', 'coordinator']);
        
        if (!$isOwner && !$isHigher) abort(403);
    }
}
