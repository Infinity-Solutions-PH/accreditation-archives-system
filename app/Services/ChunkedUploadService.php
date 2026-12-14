<?php

namespace App\Services;

use App\Models\Area;
use App\Models\File;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Http\UploadedFile;
use App\Models\AccreditationEvent;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use App\Notifications\FileUploadedNotification;

class ChunkedUploadService
{
    public function createTemporaryMetadata(array $data): File
    {
        $tmpId = Str::uuid()->toString();
        $user = auth()->user();

        $isGeneral = isset($data['metadata']['is_general']) ? (bool) $data['metadata']['is_general'] : true;

        $collegeId = $data['metadata']['college_id'] ?? ($user ? $user->college_id : null);
        $programId = $data['metadata']['program_id'] ?? ($user ? $user->program_id : null);

        if ($user) {
            if ($user->hasRole('taskforce')) {
                $collegeId = $user->college_id;
                $programId = $user->program_id;
            } elseif ($user->hasRole('college_officer')) {
                $collegeId = $user->college_id;
            }
        }

        if ($isGeneral) {
            $programId = null;
        }

        $file = File::create([
            'title' => $data['metadata']['title'] ?? "Untitled-File",
            'description' => $data['metadata']['description'] ?? null,
            'original_filename' => $data['filename'],
            'extension' => pathinfo($data['filename'], PATHINFO_EXTENSION),
            'tmp_id' => $tmpId,
            'status' => 'uploading',
            'uploaded_by' => $user->id ?? null,
            'college_id' => $collegeId,
            'program_id' => $programId,
            'is_general' => $isGeneral
        ]);

        Storage::makeDirectory("tmp/$tmpId");

        return $file;
    }

    public function saveChunk(File $file, UploadedFile $chunk, int $index): void
    {
        Storage::putFileAs("tmp/{$file->tmp_id}", $chunk, "chunk-$index");
    }

    public function mergeChunks(File $file): void
    {
        $chunks = Storage::files("tmp/{$file->tmp_id}");

        // Natural numeric sorting
        natsort($chunks);
        $chunks = array_values($chunks);

        $finalFilename = Str::uuid() . '.' . pathinfo($file->original_filename, PATHINFO_EXTENSION);
        $finalPath = "files/$finalFilename";

        Storage::makeDirectory('files');
        $outStream = fopen(Storage::path($finalPath), 'wb');

        foreach ($chunks as $chunkPath) {
            $chunkStream = fopen(Storage::path($chunkPath), 'rb');
            stream_copy_to_stream($chunkStream, $outStream);
            fclose($chunkStream);
        }

        fclose($outStream);

        $fileSize = Storage::size($finalPath);

        Storage::deleteDirectory("tmp/{$file->tmp_id}");

        $file->update([
            'path' => $finalPath,
            'size' => $fileSize,
            'status' => 'completed'
        ]);

        $this->recordUploadActivity($file);
    }

    public function updateMetadata(File $file, array $metadata): void
    {
        $user = auth()->user();

        $isGeneral = isset($metadata['is_general']) ? (bool) $metadata['is_general'] : (bool) $file->is_general;
        $collegeId = $metadata['college_id'] ?? $file->college_id;

        if ($isGeneral) {
            $programId = null;
        } else {
            $programId = array_key_exists('program_id', $metadata) ? $metadata['program_id'] : $file->program_id;
        }

        if ($user) {
            if ($user->hasRole('taskforce')) {
                $collegeId = $user->college_id;
                $programId = $user->program_id;
            } elseif ($user->hasRole('college_officer')) {
                $collegeId = $user->college_id;
            }
        }

        $file->update([
            'title' => $metadata['title'] ?? $file->title,
            'description' => $metadata['description'] ?? $file->description,
            'college_id' => $collegeId,
            'program_id' => $programId,
            'area_id' => $metadata['area_id'] ?? $file->area_id,
            'subfolder' => $metadata['subfolder'] ?? $file->subfolder,
            'parameter' => $metadata['parameter'] ?? $file->parameter,
            'parameter_folder' => $metadata['parameter_folder'] ?? $file->parameter_folder,
            'level' => $metadata['level'] ?? $file->level,
            'is_general' => $isGeneral
        ]);

        if (!empty($metadata['accreditation_event_id']) && !empty($metadata['area_id'])) {
            $event = AccreditationEvent::findOrFail($metadata['accreditation_event_id']);
            $pivotData = [
                'area_id' => $metadata['area_id'],
                'subfolder' => $metadata['subfolder'] ?? null,
                'parameter' => $metadata['parameter'] ?? null,
                'parameter_folder' => $metadata['parameter_folder'] ?? null,
                'shared_by' => $user ? $user->id : $file->uploaded_by,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $exists = $event->files()
                ->where('accreditation_event_files.file_id', $file->id)
                ->wherePivot('area_id', $pivotData['area_id'])
                ->wherePivot('subfolder', $pivotData['subfolder'])
                ->wherePivot('parameter', $pivotData['parameter'])
                ->wherePivot('parameter_folder', $pivotData['parameter_folder'])
                ->exists();

            if (!$exists) {
                $event->files()->attach($file->id, $pivotData);
            }
        }

        if ($file->status === 'completed') {
            $this->recordUploadActivity($file, $metadata);
        }

        // Notify if uploader is taskforce
        $uploader = $file->uploadedBy;
        if ($uploader && $uploader->hasRole('taskforce') && $file->status === 'completed') {
            $recipients = User::role(['college_officer', 'taskforce'])
                ->where('college_id', $file->college_id)
                ->where('id', '!=', $uploader->id)
                ->get();

            foreach ($recipients as $recipient) {
                $recipient->notify(new FileUploadedNotification($file));
            }
        }
    }

    public function resolveDestinationLabel(File $file, ?array $metadata = null): string
    {
        $eventId = $metadata['accreditation_event_id'] ?? null;
        $areaId = $metadata['area_id'] ?? $file->area_id;
        $subfolder = $metadata['subfolder'] ?? $file->subfolder;
        $parameter = $metadata['parameter'] ?? $file->parameter;
        $parameterFolder = $metadata['parameter_folder'] ?? $file->parameter_folder;

        if ($eventId) {
            $event = AccreditationEvent::find($eventId);
            $area = $areaId ? Area::find($areaId) : null;
            $parts = array_filter([
                $event ? "Event '{$event->title}'" : null,
                $area ? $area->code : null,
                $subfolder ?: null,
                $parameter ?: null,
                $parameterFolder ?: null,
            ]);
            if (!empty($parts)) {
                return implode(' -> ', $parts);
            }
        }

        $attachedEvent = $file->accreditationEvents()->first();
        if ($attachedEvent) {
            $area = $attachedEvent->pivot?->area_id ? Area::find($attachedEvent->pivot->area_id) : null;
            $parts = array_filter([
                "Event '{$attachedEvent->title}'",
                $area ? $area->code : null,
                $attachedEvent->pivot?->subfolder ?: null,
                $attachedEvent->pivot?->parameter ?: null,
                $attachedEvent->pivot?->parameter_folder ?: null,
            ]);
            return implode(' -> ', $parts);
        }

        return $file->is_general ? 'General Files' : 'My Drive';
    }

    public function recordUploadActivity(File $file, ?array $metadata = null): void
    {
        $actor = auth('web')->user() ?? $file->uploadedBy;
        if (!$actor) {
            return;
        }

        $destination = $this->resolveDestinationLabel($file, $metadata);
        $description = "{$actor->name} uploaded file '{$file->title}' ({$file->original_filename}) to {$destination}";
        $properties = [
            'action' => 'Uploaded File',
            'causer_name' => $actor->name,
            'causer_email' => $actor->email,
            'file_title' => $file->title,
            'filename' => $file->original_filename,
            'destination' => $destination,
        ];

        $existingLog = Activity::where('log_name', 'file_management')
            ->where('event', 'uploaded')
            ->where('subject_type', File::class)
            ->where('subject_id', $file->id)
            ->latest('id')
            ->first();

        if ($existingLog) {
            $existingLog->update([
                'description' => $description,
                'properties' => $properties,
            ]);
            return;
        }

        activity()
            ->useLog('file_management')
            ->event('uploaded')
            ->performedOn($file)
            ->causedBy($actor)
            ->withProperties($properties)
            ->log($description);
    }

    public function abort(File $file): void
    {
        Storage::deleteDirectory("tmp/{$file->tmp_id}");
        $file->delete();
    }
}
