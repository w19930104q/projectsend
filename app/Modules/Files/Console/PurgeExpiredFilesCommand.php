<?php

declare(strict_types=1);

namespace App\Modules\Files\Console;

use App\Modules\Audit\Action;
use App\Modules\Audit\ActivityLogger;
use App\Modules\Files\Models\File;
use App\Modules\Platform\Settings\Setting;
use App\Modules\Platform\Settings\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PurgeExpiredFilesCommand extends Command
{
    protected $signature = 'projectsend:purge-expired-files';

    protected $description = 'Permanently delete files whose expiry grace period has passed (runs daily)';

    public function handle(Settings $settings, ActivityLogger $activity): int
    {
        if ($settings->get(Setting::ExpiredFilesAutoDeleteEnabled) !== true) {
            $this->info('Auto-delete of expired files is disabled.');

            return self::SUCCESS;
        }

        $graceDays = (int) $settings->get(Setting::ExpiredFilesDeleteAfterDays);
        $cutoff = now()->subDays($graceDays);

        // Freeze the set of expired-file ids at the moment the task
        // starts.  Every file that expires after this point, every
        // share link created during the run, and every file whose
        // expiry is extended by a concurrent edit are never part of
        // this batch — the snapshot is the authority.
        $dueIds = File::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $cutoff)
            ->pluck('id');

        $this->info("Purging expired files with expiry <= {$cutoff->toDateTimeString()}: {$dueIds->count()} candidate(s).");

        $deleted = 0;

        foreach ($dueIds as $fileId) {
            // Fetch the file individually by its frozen id — the row
            // may have been deleted, or had its expiry extended, since
            // the snapshot was taken.  A regular find() honours the
            // SoftDeletes global scope, so an already-trashed file is
            // skipped harmlessly.
            $file = File::query()->find($fileId);

            if ($file === null) {
                continue;
            }

            // Defence in depth: a file whose expiry was pushed past
            // the cutoff after the snapshot is no longer due.
            if ($this->isNoLongerDue($file, $cutoff)) {
                continue;
            }

            $activity->logSystem(Action::ExpiredFileDeleted, ['name' => $file->name, 'id' => $file->id]);

            // Soft-delete triggers File::booted()'s `deleted` hook,
            // which runs FileDiskCleanup — same as a manual delete
            // from the editor.  ActivityLog entries (downloads,
            // shares) are independent rows with no foreign-key
            // cascade, so the audit history survives intact.
            $file->delete();
            $deleted++;
        }

        $skipped = $dueIds->count() - $deleted;

        $this->info("Deleted {$deleted} expired file(s)"
            .($skipped > 0 ? " ({$skipped} skipped — already gone or expiry extended)." : '.'));

        return self::SUCCESS;
    }

    private function isNoLongerDue(File $file, Carbon $cutoff): bool
    {
        return $file->expires_at === null || $file->expires_at->greaterThan($cutoff);
    }
}
