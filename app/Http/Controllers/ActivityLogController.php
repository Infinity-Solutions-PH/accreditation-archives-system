<?php

namespace App\Http\Controllers;

use App\Models\File;
use App\Models\User;
use Inertia\Inertia;
use App\Models\Accreditor;
use Illuminate\Http\Request;
use App\Models\AccreditationEvent;
use Spatie\Permission\Models\Role;
use Spatie\Activitylog\Models\Activity;
use App\Http\Resources\ActivityLogResource;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ActivityLogController extends Controller
{
    public function __construct()
    {
        Inertia::setRootView('layouts/app');
    }

    public function index(Request $request)
    {
        /** @var \App\Models\User|null $currentUser */
        $currentUser = auth('web')->user();

        $query = Activity::with(['causer' => function (MorphTo $morphTo) {
            $morphTo->constrain([
                User::class => fn ($q) => $q->withTrashed(),
                Accreditor::class => fn ($q) => $q->withTrashed(),
            ])->morphWith([
                User::class => ['roles', 'googleInfo'],
                Accreditor::class => ['googleInfo'],
            ]);
        }])->latest();

        // Scope to college for Quality Assurance Coordinators (college_officer)
        if ($currentUser && $currentUser->hasRole('college_officer') && !$currentUser->hasRole(['admin', 'ido_staff'])) {
            $collegeId = $currentUser->college_id;
            $collegeUserIds = User::withTrashed()->where('college_id', $collegeId)->select('id');
            $collegeEventIds = AccreditationEvent::where('college_id', $collegeId)->select('id');
            $collegeFileIds = File::where('college_id', $collegeId)->select('id');
            $collegeAccreditorIds = Accreditor::withTrashed()
                ->where(function ($aq) use ($collegeId) {
                    $aq->where('college_id', $collegeId)
                       ->orWhereHas('events', fn ($eq) => $eq->where('accreditation_events.college_id', $collegeId));
                })
                ->select('id');

            $query->where(function ($scope) use ($collegeUserIds, $collegeAccreditorIds, $collegeEventIds, $collegeFileIds) {
                $scope->where(function ($q) use ($collegeUserIds) {
                    $q->where('causer_type', User::class)->whereIn('causer_id', $collegeUserIds);
                })
                ->orWhere(function ($q) use ($collegeAccreditorIds) {
                    $q->where('causer_type', Accreditor::class)->whereIn('causer_id', $collegeAccreditorIds);
                })
                ->orWhere(function ($q) use ($collegeUserIds) {
                    $q->where('subject_type', User::class)->whereIn('subject_id', $collegeUserIds);
                })
                ->orWhere(function ($q) use ($collegeEventIds) {
                    $q->where('subject_type', AccreditationEvent::class)->whereIn('subject_id', $collegeEventIds);
                })
                ->orWhere(function ($q) use ($collegeFileIds) {
                    $q->where('subject_type', File::class)->whereIn('subject_id', $collegeFileIds);
                });
            });
        }
        
        // Search filter (User name/email, properties, or Description)
        if ($search = $request->input('search')) {
            $matchingUserIds = User::withTrashed()
                ->where(fn ($uq) => $uq->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                ->select('id');
            $matchingAccreditorIds = Accreditor::withTrashed()
                ->where(fn ($aq) => $aq->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))
                ->select('id');

            $query->where(function ($q) use ($search, $matchingUserIds, $matchingAccreditorIds) {
                $q->where('description', 'like', "%{$search}%")
                  ->orWhere('properties->causer_name', 'like', "%{$search}%")
                  ->orWhere('properties->file_title', 'like', "%{$search}%")
                  ->orWhere('properties->filename', 'like', "%{$search}%")
                  ->orWhere(function ($sub) use ($matchingUserIds) {
                      $sub->where('causer_type', User::class)->whereIn('causer_id', $matchingUserIds);
                  })
                  ->orWhere(function ($sub) use ($matchingAccreditorIds) {
                      $sub->where('causer_type', Accreditor::class)->whereIn('causer_id', $matchingAccreditorIds);
                  });
            });
        }

        // Action Type Filter (log_name)
        if ($type = $request->input('type')) {
            $query->where('log_name', $type);
        }

        // Role Filter
        if ($role = $request->input('role')) {
            if ($role === 'accreditor') {
                $query->where('causer_type', Accreditor::class);
            } else {
                $roleUserIds = User::withTrashed()
                    ->whereHas('roles', fn ($rq) => $rq->where('name', $role))
                    ->select('id');
                $query->where('causer_type', User::class)->whereIn('causer_id', $roleUserIds);
            }
        }

        $logs = $query->paginate(15)->withQueryString();

        return Inertia::render('ActivityLogs/Index', [
            'logs' => $logs->through(fn($log) => ActivityLogResource::make($log)->resolve()),
            'filters' => $request->only(['search', 'type', 'role']),
            'logTypes' => Activity::distinct()->pluck('log_name'),
            'roles' => Role::all()
        ]);
    }
}
