<?php

namespace App\Models;

use Carbon\Carbon;
use App\Models\User;
use App\Models\Accreditor;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class File extends Model
{
    use HasFactory;
    protected  $fillable = [
        'title',
        'description',
        'college_id',
        'program_id',
        'level',
        'area_id',
        'subfolder',
        'parameter',
        'parameter_folder',
        'expiration',
        'path',
        'original_filename',
        'extension',
        'size',
        'tmp_id',
        'uploaded_by',
        'status',
        'is_general',
        'is_locked',
    ];

    protected $casts = [
        'expiration' => 'date',
        'is_general' => 'boolean',
        'is_locked' => 'boolean',
    ];

    protected $hidden = [];

    protected $appends = [
        'uploaded_by_id',
        'size',
        'size_human',
        'created_at_clean',
        'created_at_timeago',
        'updated_at_timeago'
    ];

    public function getUploadedByIdAttribute(): ?int
    {
        return isset($this->attributes['uploaded_by']) ? (int) $this->attributes['uploaded_by'] : null;
    }

    // Delete temp file when record deleted
    protected static function booted()
    {
        static::creating(function ($file) {
            if (!$file->uuid) {
                $file->uuid = (string) Str::uuid();
            }
        });

        static::deleting(function ($file) {
            $cleanPath = str_replace('private/', '', $file->path);
            if ($file->path && Storage::exists($cleanPath)) {
                Storage::delete($cleanPath);
            }
        });
    }

    public function college()
    {
        return $this->belongsTo(College::class);
    }

    public function program()
    {
        return $this->belongsTo(Program::class);
    }

    public function uploadedBy()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function accreditationEvents()
    {
        return $this->belongsToMany(AccreditationEvent::class, 'accreditation_event_files')
                    ->withPivot('area_id', 'shared_by', 'subfolder', 'parameter', 'parameter_folder')
                    ->withTimestamps();
    }

    public function sharedWithUsers()
    {
        return $this->belongsToMany(User::class, 'file_user_shares')
                    ->withPivot('shared_by')
                    ->withTimestamps();
    }

    public function accessRequests()
    {
        return $this->hasMany(FileAccessRequest::class);
    }

    public function scopeAccessibleBy($query, $user)
    {
        if (!$user) {
            return $query->where('files.is_general', true);
        }

        if ($user instanceof User) {
            if ($user->hasRole('admin') || $user->hasRole('ido_staff')) {
                return $query; // Admin and IDO staff see all
            }

            return $query->where(function ($q) use ($user) {
                // General Drive: Visible if 'is_general' AND (belongs to user's college OR is global/NULL)
                $q->where(function ($general) use ($user) {
                    $general->where('files.is_general', true)
                        ->where(function($col) use ($user) {
                            $col->where('files.college_id', $user->college_id)
                                ->orWhereNull('files.college_id');
                        });
                });

                // Personal files (My Drive): Always visible to the uploader
                $q->orWhere('files.uploaded_by', $user->id);

                if ($user->hasRole('college_officer')) {
                    $q->orWhere('files.college_id', $user->college_id);
                }

                if ($user->hasRole('taskforce')) {
                    $q->orWhere(function ($subQ) use ($user) {
                        $subQ->where('files.college_id', $user->college_id);
                        if ($user->program_id) {
                            $subQ->where('files.program_id', $user->program_id);
                        }
                    });
                }

                // Explicitly shared with the user
                $q->orWhereHas('sharedWithUsers', function ($subQ) use ($user) {
                    $subQ->where('users.id', $user->id);
                });
            });
        }

        if ($user instanceof Accreditor) {
            // Accreditors see files shared specifically to active, non-expired events they are assigned to
            return $query->whereHas('accreditationEvents', function ($q) use ($user) {
                $q->whereIn('accreditation_events.id', $user->events()->pluck('accreditation_events.id'))
                  ->where('accreditation_events.status', 'active')
                  ->where(function ($exp) {
                      $exp->whereNull('accreditation_events.expires_at')
                          ->orWhere('accreditation_events.expires_at', '>', now());
                  });
            });
        }

        return $query->where('files.is_general', true);
    }

    public function getSizeAttribute(): int
    {
        return (int) ($this->attributes['size'] ?? 0);
    }

    public function getSizeHumanAttribute(): string
    {
        $bytes = $this->size ?? 0;

        return match (true) {
            $bytes >= 1073741824 => number_format($bytes / 1073741824, 2) . ' GB',
            $bytes >= 1048576    => number_format($bytes / 1048576, 2) . ' MB',
            $bytes >= 1024       => number_format($bytes / 1024, 2) . ' KB',
            default              => $bytes . ' bytes',
        };
    }

    public function getCreatedAtCleanAttribute(): string
    {
        return $this->created_at
            ? Carbon::parse($this->created_at)->format('F d, Y')
            : '';
    }

    // Created at timeago
    public function getCreatedAtTimeagoAttribute(): string
    {
        return $this->created_at
            ? Carbon::parse($this->created_at)->diffForHumans()
            : '';
    }

    // Updated at timeago
    public function getUpdatedAtTimeagoAttribute(): string
    {
        return $this->updated_at
            ? Carbon::parse($this->updated_at)->diffForHumans()
            : '';
    }
}
