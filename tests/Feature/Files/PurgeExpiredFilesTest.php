<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Action;
use App\Modules\Audit\ActivityLog;
use App\Modules\Files\Models\File;
use App\Modules\Platform\Settings\Setting;
use App\Modules\Platform\Settings\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('files');
    $this->admin = User::factory()->create();

    app(Settings::class)->set(Setting::ExpiredFilesAutoDeleteEnabled, true);
    app(Settings::class)->set(Setting::ExpiredFilesDeleteAfterDays, 30);
});

function expiredFile(?Carbon $expiresAt): File
{
    $path = '2026/07/'.Str::uuid()->toString().'.pdf';
    Storage::disk('files')->put($path, 'hello-world');

    return File::factory()->create([
        'uploaded_by' => test()->admin->id,
        'name' => 'doc',
        'original_name' => 'doc.pdf',
        'mime_type' => 'application/pdf',
        'size' => 11,
        'path' => $path,
        'disk' => 'files',
        'expires_at' => $expiresAt,
    ]);
}

test('a file expired less than the grace period ago survives', function () {
    $file = expiredFile(now()->subDays(10));

    $this->artisan('projectsend:purge-expired-files')->assertSuccessful();

    expect(File::query()->find($file->id))->not->toBeNull();
    Storage::disk('files')->assertExists($file->path);
});

test('a file past its grace period is deleted, its bytes removed, and the deletion logged as a system action', function () {
    $file = expiredFile(now()->subDays(31));

    $this->artisan('projectsend:purge-expired-files')->assertSuccessful();

    expect(File::query()->find($file->id))->toBeNull()
        ->and(File::withTrashed()->findOrFail($file->id)->trashed())->toBeTrue();
    Storage::disk('files')->assertMissing($file->path);

    $entry = ActivityLog::query()->where('action', Action::ExpiredFileDeleted)->sole();
    expect($entry->actor_id)->toBeNull()
        ->and($entry->context['name'])->toBe('doc');
});

test('a file with no expiry date is never touched', function () {
    $file = expiredFile(null);

    $this->artisan('projectsend:purge-expired-files')->assertSuccessful();

    expect(File::query()->find($file->id))->not->toBeNull();
});

test('disabling auto-delete leaves every expired file untouched', function () {
    app(Settings::class)->set(Setting::ExpiredFilesAutoDeleteEnabled, false);
    $file = expiredFile(now()->subDays(60));

    $this->artisan('projectsend:purge-expired-files')->assertSuccessful();

    expect(File::query()->find($file->id))->not->toBeNull();
    Storage::disk('files')->assertExists($file->path);
});

test('a zero-day grace period deletes a file the same day it expires', function () {
    app(Settings::class)->set(Setting::ExpiredFilesDeleteAfterDays, 0);
    $file = expiredFile(now()->subMinute());

    $this->artisan('projectsend:purge-expired-files')->assertSuccessful();

    expect(File::query()->find($file->id))->toBeNull();
});

test('a file whose expiry is extended past the cutoff after the snapshot is not deleted', function () {
    $file = expiredFile(now()->subDays(31));

    // Simulate a concurrent edit that pushes the expiry into the
    // future after the snapshot query captured this file's id but
    // before the loop reaches it.  The retrieved event fires when
    // find() hydrates the model; we overwrite expires_at so the
    // isNoLongerDue guard sees it and skips the delete.
    File::retrieved(function (File $model) use ($file): void {
        if ($model->id === $file->id) {
            $model->expires_at = now()->addYear();
        }
    });

    $this->artisan('projectsend:purge-expired-files')->assertSuccessful();

    expect(File::query()->find($file->id))->not->toBeNull();
    Storage::disk('files')->assertExists($file->path);

    // No deletion audit entry should have been written for this file.
    $entries = ActivityLog::query()->where('action', Action::ExpiredFileDeleted)->get();
    expect($entries)->toHaveCount(0);
});

test('a file already soft-deleted before processing is skipped without error', function () {
    $file = expiredFile(now()->subDays(31));

    // Simulate a concurrent run (or manual deletion) having already
    // trashed this row — the snapshot captured its id, but find()
    // honours SoftDeletes and returns null.
    $file->delete();

    $this->artisan('projectsend:purge-expired-files')
        ->assertSuccessful();

    // The physical bytes are already gone from the earlier delete;
    // the command should not have double-logged anything.
    $entries = ActivityLog::query()->where('action', Action::ExpiredFileDeleted)->get();
    expect($entries)->toHaveCount(0);
});

test('new files created during the run are not caught in the batch', function () {
    // Create a file that is already expired to seed the snapshot.
    $oldFile = expiredFile(now()->subDays(31));

    // Use retrieved to inject a newly-expired file mid-run — it
    // must not be deleted because it was not in the frozen snapshot.
    // The flag ensures the side effect fires exactly once even if
    // the event triggers for other model fetches.
    $injected = false;
    File::retrieved(function (File $model) use (&$injected): void {
        if ($injected) {
            return;
        }
        $injected = true;

        // After the snapshot query returns and the loop starts,
        // create a second expired file.  The snapshot already has
        // its ids frozen, so this new file must survive.
        $path = '2026/07/'.Str::uuid()->toString().'.pdf';
        Storage::disk('files')->put($path, 'hello-world');

        File::factory()->create([
            'uploaded_by' => test()->admin->id,
            'name' => 'newfile',
            'original_name' => 'newfile.pdf',
            'mime_type' => 'application/pdf',
            'size' => 11,
            'path' => $path,
            'disk' => 'files',
            'expires_at' => now()->subDays(31),
        ]);
    });

    $this->artisan('projectsend:purge-expired-files')->assertSuccessful();

    // The original file should be deleted.
    expect(File::query()->find($oldFile->id))->toBeNull();

    // The new file created mid-run must survive — it was not in the
    // frozen snapshot.
    $newFile = File::query()->where('name', 'newfile')->first();
    expect($newFile)->not->toBeNull()
        ->and($newFile->trashed())->toBeFalse();
    Storage::disk('files')->assertExists($newFile->path);

    // Only one deletion entry (for the original file).
    $entries = ActivityLog::query()->where('action', Action::ExpiredFileDeleted)->get();
    expect($entries)->toHaveCount(1)
        ->and($entries->sole()->context['name'])->toBe('doc');
});
