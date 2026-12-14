<?php

use App\Models\Area;
use App\Models\File;
use App\Models\User;
use App\Models\College;
use App\Models\Program;
use App\Models\Accreditor;
use App\Models\EventAreaSetting;
use App\Models\AccreditationEvent;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use App\Services\ChunkedUploadService;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Role::create(['name' => 'admin', 'guard_name' => 'web']);
    Role::create(['name' => 'ido_staff', 'guard_name' => 'web']);
    Role::create(['name' => 'college_officer', 'guard_name' => 'web']);
    Role::create(['name' => 'taskforce', 'guard_name' => 'web']);

    College::create(['id' => 1, 'code' => 'CEIT', 'name' => 'College of Engineering and Information Technology']);
    College::create(['id' => 2, 'code' => 'CAS', 'name' => 'College of Arts and Sciences']);
    Program::create(['id' => 1, 'code' => 'BSCS', 'name' => 'BS Computer Science', 'college_id' => 1]);
    Program::create(['id' => 2, 'code' => 'BSBIO', 'name' => 'BS Biology', 'college_id' => 2]);
    Area::create(['id' => 1, 'code' => 'AREA I', 'slug' => 'area-1', 'name' => 'Vision, Mission, Goals and Objectives', 'order_no' => 1]);
    Area::create(['id' => 2, 'code' => 'AREA II', 'slug' => 'area-2', 'name' => 'Faculty', 'order_no' => 2]);
});

test('only the owner can delete general and non-general files while QAOSS and admin receive non-owner error feedback', function () {
    Storage::fake('local');

    $owner = User::factory()->create([
        'name' => 'Juan Dela Cruz',
        'college_id' => 1,
        'program_id' => 1,
        'is_active' => true,
        'role_status' => 'approved',
    ]);
    $owner->assignRole('taskforce');

    $qaoss = User::factory()->create([
        'name' => 'Carl Joseph Sidamon',
        'college_id' => null,
        'is_active' => true,
        'role_status' => 'approved',
    ]);
    $qaoss->assignRole('ido_staff');

    $admin = User::factory()->create([
        'name' => 'System Administrator',
        'is_active' => true,
        'role_status' => 'approved',
    ]);
    $admin->assignRole('admin');

    Storage::disk('local')->put('files/personal.pdf', '%PDF-1.4 personal');
    $personalFile = File::factory()->create([
        'title' => 'Taskforce Draft',
        'original_filename' => 'taskforce_draft.pdf',
        'extension' => 'pdf',
        'path' => 'files/personal.pdf',
        'college_id' => 1,
        'program_id' => 1,
        'uploaded_by' => $owner->id,
        'is_general' => false,
    ]);

    // QAOSS (ido_staff) cannot delete another user's non-general file
    $this->actingAs($qaoss, 'web')
        ->from('/file-archives')
        ->delete(route('files.destroy', $personalFile->id))
        ->assertRedirect('/file-archives')
        ->assertSessionHasErrors('message');

    expect(File::find($personalFile->id))->not->toBeNull();

    // Admin cannot delete another user's file either
    $this->actingAs($admin, 'web')
        ->from('/file-archives')
        ->delete(route('files.destroy', $personalFile->id))
        ->assertRedirect('/file-archives')
        ->assertSessionHasErrors('message');

    expect(File::find($personalFile->id))->not->toBeNull();

    // Owner CAN delete their own file and detailed log with owner's real name is recorded
    $this->actingAs($owner, 'web')
        ->from('/file-archives')
        ->delete(route('files.destroy', $personalFile->id))
        ->assertRedirect('/file-archives')
        ->assertSessionHasNoErrors();

    expect(File::find($personalFile->id))->toBeNull();

    $deleteLog = Activity::where('log_name', 'file_management')
        ->where('event', 'deleted')
        ->latest('id')
        ->first();

    expect($deleteLog)->not->toBeNull()
        ->and($deleteLog->description)->toContain('Juan Dela Cruz')
        ->and($deleteLog->description)->toContain('Taskforce Draft')
        ->and($deleteLog->description)->toContain('taskforce_draft.pdf');
});

test('owner can lock and unlock a file to prevent editing, unsharing, and deletion while locked', function () {
    Storage::fake('local');

    $owner = User::factory()->create([
        'name' => 'Maria Clara',
        'college_id' => 1,
        'program_id' => 1,
        'is_active' => true,
        'role_status' => 'approved',
    ]);
    $owner->assignRole('taskforce');

    $otherUser = User::factory()->create([
        'name' => 'Other Member',
        'college_id' => 1,
        'program_id' => 1,
        'is_active' => true,
        'role_status' => 'approved',
    ]);
    $otherUser->assignRole('college_officer');

    $event = AccreditationEvent::factory()->create([
        'college_id' => 1,
        'program_id' => 1,
        'status' => 'active',
        'expires_at' => now()->addDays(10),
    ]);

    Storage::disk('local')->put('files/important.pdf', '%PDF-1.4 content');
    $file = File::factory()->create([
        'title' => 'Compliance Report Final',
        'original_filename' => 'compliance_report.pdf',
        'extension' => 'pdf',
        'path' => 'files/important.pdf',
        'college_id' => 1,
        'program_id' => 1,
        'uploaded_by' => $owner->id,
        'is_general' => false,
        'is_locked' => false,
    ]);
    $event->files()->attach($file->id, ['area_id' => 1, 'subfolder' => 'COMPLIANCE REPORT', 'shared_by' => $owner->id]);

    // Non-owner cannot lock file
    $this->actingAs($otherUser, 'web')
        ->postJson(route('files.toggle-lock', $file->id))
        ->assertStatus(403);

    // Owner locks the file
    $this->actingAs($owner, 'web')
        ->postJson(route('files.toggle-lock', $file->id))
        ->assertStatus(200)
        ->assertJson(['is_locked' => true]);

    expect($file->fresh()->is_locked)->toBeTrue();

    // While locked, even owner cannot edit, unshare, or delete
    $this->actingAs($owner, 'web')
        ->postJson(route('files.update', $file->id), [
            'metadata' => ['title' => 'Attempted Rename'],
        ])
        ->assertStatus(423);

    $this->actingAs($otherUser, 'web')
        ->postJson(route('events.unshare', ['event' => $event->slug, 'area' => 'area-1']), [
            'file_id' => $file->id,
            'subfolder' => 'COMPLIANCE REPORT',
        ])
        ->assertStatus(423);

    $this->actingAs($owner, 'web')
        ->from('/file-archives')
        ->delete(route('files.destroy', $file->id))
        ->assertSessionHasErrors('message');

    expect(File::find($file->id))->not->toBeNull();

    // Owner unlocks the file and can now update it
    $this->actingAs($owner, 'web')
        ->postJson(route('files.toggle-lock', $file->id))
        ->assertStatus(200)
        ->assertJson(['is_locked' => false]);

    $this->actingAs($owner, 'web')
        ->postJson(route('files.update', $file->id), [
            'metadata' => ['title' => 'Compliance Report Updated'],
        ])
        ->assertStatus(200);

    expect($file->fresh()->title)->toBe('Compliance Report Updated');
});

test('chunked file upload records a single detailed upload activity log with the real user name', function () {
    Storage::fake('local');

    $uploader = User::factory()->create([
        'name' => 'Robelyn Heart Anojo',
        'email' => 'robelyn@cvsu.edu.ph',
        'college_id' => 1,
        'program_id' => 1,
        'is_active' => true,
        'role_status' => 'approved',
    ]);
    $uploader->assignRole('college_officer');

    $this->actingAs($uploader, 'web');

    /** @var ChunkedUploadService $service */
    $service = app(ChunkedUploadService::class);

    $file = $service->createTemporaryMetadata([
        'filename' => 'vmgo_evidence.pdf',
        'metadata' => [
            'title' => 'Untitled-Document',
            'is_general' => true,
            'college_id' => 1,
        ],
    ]);

    $chunk = UploadedFile::fake()->createWithContent('chunk-0', '%PDF-1.4 test payload');
    $service->saveChunk($file, $chunk, 0);
    $service->mergeChunks($file);

    // Finalize title & destination via updateMetadata (simulating UploadModal Save and Close)
    $service->updateMetadata($file->fresh(), [
        'title' => 'VMGO Evidence 2026',
        'description' => 'Official VMGO matrix',
        'is_general' => true,
        'college_id' => 1,
    ]);

    $uploadLogs = Activity::where('log_name', 'file_management')
        ->where('event', 'uploaded')
        ->where('subject_id', $file->id)
        ->get();

    expect($uploadLogs)->toHaveCount(1)
        ->and($uploadLogs->first()->description)->toContain('Robelyn Heart Anojo')
        ->and($uploadLogs->first()->description)->toContain('VMGO Evidence 2026')
        ->and($uploadLogs->first()->description)->toContain('vmgo_evidence.pdf')
        ->and($uploadLogs->first()->properties['causer_name'])->toBe('Robelyn Heart Anojo');
});

test('activity logs page works with active and soft-deleted accreditors, null causers, and role-scoped QAOSS and QAC access', function () {
    $admin = User::factory()->create(['name' => 'Admin User', 'is_active' => true, 'role_status' => 'approved']);
    $admin->assignRole('admin');

    $qaoss = User::factory()->create(['name' => 'QAOSS Staff', 'is_active' => true, 'role_status' => 'approved']);
    $qaoss->assignRole('ido_staff');

    $qacCeit = User::factory()->create(['name' => 'CEIT Coordinator', 'college_id' => 1, 'is_active' => true, 'role_status' => 'approved']);
    $qacCeit->assignRole('college_officer');

    $casUser = User::factory()->create(['name' => 'CAS Member', 'college_id' => 2, 'program_id' => 2, 'is_active' => true, 'role_status' => 'approved']);
    $casUser->assignRole('taskforce');

    $activeAccreditor = Accreditor::factory()->create([
        'name' => 'Russel Valderosa',
        'email' => 'russel@external.org',
        'college_id' => 1,
        'program_id' => 1,
        'created_by' => $admin->id,
        'is_active' => true,
        'role_status' => 'approved',
        'expires_at' => now()->addDays(7),
    ]);

    $deletedAccreditor = Accreditor::factory()->create([
        'name' => 'Past Accreditor',
        'email' => 'past@external.org',
        'college_id' => 1,
        'program_id' => 1,
        'created_by' => $admin->id,
        'is_active' => false,
        'role_status' => 'approved',
        'expires_at' => now()->subDay(),
    ]);

    activity()->useLog('authentication')->causedBy($activeAccreditor)->log('Russel Valderosa logged in');
    activity()->useLog('authentication')->causedBy($deletedAccreditor)->log('Past Accreditor logged in');
    $deletedAccreditor->delete(); // Soft-delete accreditor

    activity()->useLog('file_management')->causedBy($qacCeit)->log('CEIT Coordinator uploaded file');
    activity()->useLog('file_management')->causedBy($casUser)->log('CAS Member uploaded file');
    activity()->log('Automated system maintenance'); // Null causer

    // Admin and QAOSS (ido_staff) can view all 5 logs without error
    $this->actingAs($admin, 'web')
        ->get(route('activity-logs'))
        ->assertStatus(200)
        ->assertViewHas('page', fn ($page) => count($page['props']['logs']['data']) === 5);

    $this->actingAs($qaoss, 'web')
        ->get(route('activity-logs'))
        ->assertStatus(200)
        ->assertViewHas('page', fn ($page) => count($page['props']['logs']['data']) === 5);

    // QAC (college_officer) for College 1 can access Activity Logs and only sees College 1 logs (3 logs, excluding CAS & null system log)
    $qacResponse = $this->actingAs($qacCeit, 'web')->get(route('activity-logs'));
    $qacResponse->assertStatus(200);
    $qacLogs = $qacResponse->viewData('page')['props']['logs']['data'];
    expect($qacLogs)->toHaveCount(3);

    // Taskforce member does not have access to Activity Logs
    $this->actingAs($casUser, 'web')
        ->get(route('activity-logs'))
        ->assertStatus(403);
});

test('completed, archived, and expired events remain visible as frozen on accreditor dashboard while drive and file access are blocked', function () {
    Storage::fake('local');

    $uploader = User::factory()->create([
        'college_id' => 1,
        'program_id' => 1,
        'is_active' => true,
        'role_status' => 'approved',
    ]);
    $uploader->assignRole('taskforce');

    $accreditor = Accreditor::factory()->create([
        'name' => 'Russel Valderosa',
        'email' => 'russel@accreditor.com',
        'created_by' => $uploader->id,
        'is_active' => true,
        'role_status' => 'approved',
        'expires_at' => now()->addDays(14),
    ]);

    $activeEvent = AccreditationEvent::factory()->create([
        'title' => 'AACCUP Active Visit',
        'college_id' => 1,
        'program_id' => 1,
        'status' => 'active',
        'expires_at' => now()->addDays(5),
    ]);

    // Completed event whose expires_at hasn't even passed yet — must still be frozen!
    $completedEvent = AccreditationEvent::factory()->create([
        'title' => 'AACCUP 2nd Day Visit',
        'college_id' => 1,
        'program_id' => 1,
        'status' => 'archived',
        'expires_at' => now()->addDays(5),
    ]);

    $accreditor->events()->attach([$activeEvent->id, $completedEvent->id]);

    Storage::disk('local')->put('files/archived_doc.pdf', '%PDF-1.4 archived');
    $archivedFile = File::factory()->create([
        'title' => 'Archived Event Document',
        'original_filename' => 'archived_doc.pdf',
        'extension' => 'pdf',
        'path' => 'files/archived_doc.pdf',
        'college_id' => 1,
        'program_id' => 1,
        'uploaded_by' => $uploader->id,
        'is_general' => false,
    ]);
    $completedEvent->files()->attach($archivedFile->id, ['area_id' => 1, 'shared_by' => $uploader->id]);

    $this->actingAs($accreditor, 'accreditor');

    // 1. Active tab shows only the active event
    $activeDash = $this->get(route('accreditor.dashboard', ['tab' => 'active']));
    $activeDash->assertStatus(200);
    $activeList = $activeDash->viewData('page')['props']['events']['data'];
    expect($activeList)->toHaveCount(1)
        ->and($activeList[0]['title'])->toBe('AACCUP Active Visit')
        ->and($activeList[0]['is_frozen'])->toBeFalse();

    // 2. Archives tab still lists the archived event so the accreditor sees they participated, marked frozen
    $archiveDash = $this->get(route('accreditor.dashboard', ['tab' => 'archives']));
    $archiveDash->assertStatus(200);
    $archiveList = $archiveDash->viewData('page')['props']['events']['data'];
    expect($archiveList)->toHaveCount(1)
        ->and($archiveList[0]['title'])->toBe('AACCUP 2nd Day Visit')
        ->and($archiveList[0]['is_frozen'])->toBeTrue();

    // 3. Accreditor can access the active event drive
    $this->get(route('areas', ['event' => $activeEvent->slug]))->assertStatus(200);

    // 4. Accreditor CANNOT access the frozen event drive, area files, file download/view, or comments
    $this->get(route('areas', ['event' => $completedEvent->slug]))
        ->assertRedirect(route('accreditor.dashboard', ['tab' => 'archives']))
        ->assertSessionHas('error');

    $this->get(route('areas.slug', ['event' => $completedEvent->slug, 'area' => 'area-1']))
        ->assertRedirect(route('accreditor.dashboard', ['tab' => 'archives']));

    $this->get(route('files.view', $archivedFile->id))->assertStatus(403);
    $this->get(route('files.download', $archivedFile->id))->assertStatus(403);
    $this->getJson(route('comments.index', ['event' => $completedEvent->slug, 'area' => 1]))->assertStatus(403);
});

test('searching files in accreditation event works at both event root and area level while respecting hidden AVP folders', function () {
    $taskforce = User::factory()->create([
        'name' => 'Taskforce Uploader',
        'college_id' => 1,
        'program_id' => 1,
        'is_active' => true,
        'role_status' => 'approved',
    ]);
    $taskforce->assignRole('taskforce');

    $event = AccreditationEvent::factory()->create([
        'title' => 'BSCS Level II Survey',
        'college_id' => 1,
        'program_id' => 1,
        'status' => 'active',
        'expires_at' => now()->addDays(10),
    ]);

    $facultyFile = File::factory()->create([
        'title' => 'Untitled-Document-2026',
        'original_filename' => 'faculty_roster_2026.pdf',
        'extension' => 'pdf',
        'college_id' => 1,
        'program_id' => 1,
        'uploaded_by' => $taskforce->id,
        'is_general' => false,
    ]);
    $event->files()->attach($facultyFile->id, [
        'area_id' => 2,
        'subfolder' => 'PARAMETER',
        'parameter' => 'Parameter A - Academic Qualifications and Professional Experience',
        'parameter_folder' => 'System - Input and Process',
        'shared_by' => $taskforce->id,
    ]);

    $avpFile = File::factory()->create([
        'title' => 'Area 1 Video Presentation',
        'original_filename' => 'area1_avp.mp4',
        'extension' => 'mp4',
        'college_id' => 1,
        'program_id' => 1,
        'uploaded_by' => $taskforce->id,
        'is_general' => false,
    ]);
    $event->files()->attach($avpFile->id, [
        'area_id' => 1,
        'subfolder' => 'AVP - AUDIO-VISUAL PRESENTATION',
        'shared_by' => $taskforce->id,
    ]);

    // Hide AVP in Area 1 from taskforce
    EventAreaSetting::create([
        'accreditation_event_id' => $event->id,
        'area_id' => 1,
        'is_avp_hidden' => true,
    ]);

    $this->actingAs($taskforce, 'web');

    // 1. Event-wide search by original_filename finds the deeply nested parameter file
    $eventSearch = $this->get(route('areas', ['event' => $event->slug, 'search' => 'faculty_roster']));
    $eventSearch->assertStatus(200);
    $foundFiles = $eventSearch->viewData('page')['props']['searchFiles'];
    expect($foundFiles)->toHaveCount(1)
        ->and($foundFiles[0]['original_filename'])->toBe('faculty_roster_2026.pdf')
        ->and($foundFiles[0]['area_code'])->toBe('AREA II');

    // 2. Area-level search by original_filename also finds the file from Area root
    $areaSearch = $this->get(route('areas.slug', ['event' => $event->slug, 'area' => 'area-2', 'search' => 'faculty_roster']));
    $areaSearch->assertStatus(200);
    $areaFiles = $areaSearch->viewData('page')['props']['files']['data'];
    expect($areaFiles)->toHaveCount(1)
        ->and($areaFiles[0]['id'])->toBe($facultyFile->id);

    // 3. Hidden AVP file is excluded from taskforce search at both Event and Area root
    $hiddenSearch = $this->get(route('areas', ['event' => $event->slug, 'search' => 'Video Presentation']));
    expect($hiddenSearch->viewData('page')['props']['searchFiles'])->toHaveCount(0);

    $hiddenAreaSearch = $this->get(route('areas.slug', ['event' => $event->slug, 'area' => 'area-1', 'search' => 'Video Presentation']));
    expect($hiddenAreaSearch->viewData('page')['props']['files']['data'])->toHaveCount(0);
});
