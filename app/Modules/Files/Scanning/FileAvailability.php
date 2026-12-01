<?php

declare(strict_types=1);

namespace App\Modules\Files\Scanning;

use App\Modules\Files\Events\FileBecameAvailable;
use App\Modules\Files\Models\File;
use App\Modules\Platform\Storage\StorageHealth;
use Illuminate\Support\Facades\Event;

/**
 * Whether a file may be seen and served, and what happens the moment it
 * may be.
 *
 * The one predicate every other rule asks. Three states mean yes and
 * three mean no (see ScanStatus), and the reason this is a class rather
 * than a comparison at each call site is that the list of "yes" states
 * has already changed once — `released` was added when quarantine gained
 * an override — and the day it changes again, it has to change in one
 * place or a file becomes downloadable through one route and not another.
 *
 * "Available" is about everyone *other than* staff and the uploader. Staff
 * see their library at all times, with each file's state on it; what
 * availability governs is whether recipients and visitors see a file at
 * all, and whether its bytes may leave the server.
 *
 * Storage health is now part of the answer: a clean file on an
 * unreachable object-storage disk is unavailable, and a missing file
 * whose disk has recovered becomes available again. Both are decided by
 * the same probe (StorageHealth), so the listing and the download never
 * disagree about whether a file can be had.
 */
class FileAvailability
{
    public function __construct(
        private readonly StorageHealth $storageHealth,
    ) {}

    public function isAvailable(File $file): bool
    {
        if (! $this->storageIsReachable($file)) {
            return false;
        }

        return $file->scan_status->isAvailable();
    }

    /**
     * Refuse to serve a file's bytes unless it is available.
     *
     * Called by every route that puts bytes on the wire — the download,
     * the thumbnail, the preview, the share link, the public listing and
     * the zip builder. Not by the listings: a staff member's library shows
     * a pending file with its state on it, and the uploader sees their own.
     * What this governs is the bytes.
     *
     * It refuses everybody, including staff and the file's own uploader.
     * A file the scanner has not cleared is not one this application
     * hands out, and an administrator who wants it anyway has a way to say
     * so on the record: release it from quarantine.
     *
     * 423 rather than 403: the refusal is about the file's state and it is
     * temporary in the pending case, which is exactly what "Locked" means
     * and what "Forbidden" does not. ProblemDetails renders it as JSON for
     * the API, which shares these controllers.
     *
     * A 503 (Service Unavailable) is used for storage-outage refusals:
     * the bytes are there but the storage backend cannot be reached right
     * now, which is temporary by nature and different from a file whose
     * scan has not cleared.
     */
    public function guardDelivery(File $file): void
    {
        if (! $this->storageIsReachable($file)) {
            abort(503, __('The file storage is temporarily unavailable. Please try again in a moment.'));
        }

        if ($this->isAvailable($file)) {
            return;
        }

        abort(423, match ($file->scan_status) {
            ScanStatus::Pending => __('This file is still being checked for viruses.'),
            // Said plainly, because it is not a refusal: there is nothing
            // to serve, and whoever hits this can stop looking for a
            // permission that would let them through.
            ScanStatus::Missing => __('This file is no longer on the server.'),
            default => __('This file is not available.'),
        });
    }

    /**
     * A file has finished being checked, one way or another.
     *
     * Three roads lead here and they are not interchangeable: the scan
     * passed, the scanner could not be reached and this installation lets
     * files through, or an administrator released it from quarantine. What
     * they share is the only thing this announces — the file can now be
     * had by the people it was shared with, which is when everything that
     * was waiting on it (a share email, a new-version notice) is allowed
     * to go out.
     */
    public function markAvailable(File $file): void
    {
        if (! $this->isAvailable($file)) {
            return;
        }

        Event::dispatch(new FileBecameAvailable($file));
    }

    /**
     * Whether the file's backing storage is currently reachable.
     *
     * Separate from scan_status on purpose: a clean file on an
     * unreachable disk is unavailable, and a missing file that has
     * since recovered becomes available again — both decided by the
     * same probe, the same version. Local disks are always reachable,
     * so the check costs nothing for the common case.
     *
     * A null return (probe could not run) is treated as reachable —
     * absence of evidence is not evidence of an outage.
     */
    private function storageIsReachable(File $file): bool
    {
        if (! $this->storageHealth->isRemote($file->disk)) {
            return true;
        }

        return $this->storageHealth->isHealthy($file->disk) !== false;
    }
}
