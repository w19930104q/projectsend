<?php

declare(strict_types=1);

namespace App\Modules\Platform\Storage;

use App\Modules\Platform\Storage\Events\StorageHealthChanged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Whether an object-storage disk can be reached right now, answered
 * cheaply and cached briefly so every listing and every download shares
 * the same answer — the "same version" guarantee.
 *
 * A single lightweight operation per disk (checking one known sentinel
 * path) answers the question for the whole disk, so a single object
 * error never cascades into marking every file unavailable. The cache
 * lifetime is short enough that a transient blip is visible while it
 * lasts — files show as temporarily unavailable instead of looking fine
 * and then failing at download — and long enough that a page full of
 * file rows does not hammer the storage backend with one check per row.
 *
 * Local disks are always considered healthy: the question does not
 * apply, and a disk_free_space call here would duplicate what
 * StorageCapacity already does.
 */
class StorageHealth
{
    /**
     * How long the reachability answer is reused before probing again.
     * Short enough that a transient outage is visible to the next
     * request, long enough that a page full of file rows does not fire
     * one probe per row.
     */
    private const CACHE_TTL_SECONDS = 30;

    private const CACHE_PREFIX = 'platform.storage_health.';

    /**
     * Whether the given disk is currently reachable.
     *
     * Always true for the local 'files' disk — the question only matters
     * for object storage that lives on the other side of a network call.
     *
     * A null return means "we could not determine" — distinct from false,
     * which means "we tried and it is not." Callers should treat null as
     * a soft unknown rather than as an outage.
     */
    public function isHealthy(string $disk): ?bool
    {
        if ($disk === 'files') {
            return true;
        }

        $key = self::CACHE_PREFIX . $disk;
        $cached = Cache::get($key);

        if ($cached !== null) {
            return (bool) $cached;
        }

        $healthy = $this->probe($disk);

        if ($healthy !== null) {
            Cache::put($key, $healthy, self::CACHE_TTL_SECONDS);
        }

        // Fire an event when health changes from the last known state, so
        // listeners can react — but only for transitions, not every poll.
        $previous = Cache::get($key . '_previous');
        if ($previous !== null && $previous !== $healthy) {
            Event::dispatch(new StorageHealthChanged($disk, (bool) $healthy));
        }
        Cache::put($key . '_previous', $healthy, now()->addHour());

        return $healthy;
    }

    /**
     * Force a fresh probe and update the cached answer, so a recovery
     * is visible immediately rather than after the TTL expires.
     */
    public function refresh(string $disk): ?bool
    {
        Cache::forget(self::CACHE_PREFIX . $disk);

        return $this->isHealthy($disk);
    }

    /**
     * Whether the disk could actually be unhealthy at all. Local disks
     * are excluded — the question is about network-reachable object
     * stores, not about the local filesystem.
     */
    public function isRemote(string $disk): bool
    {
        return $disk !== 'files';
    }

    /**
     * Probe the disk with a single cheap operation: check whether the
     * root directory of the bucket is listable. One request answers
     * for every file on the disk, so a single corrupt object cannot
     * mark the whole library unavailable.
     */
    private function probe(string $disk): ?bool
    {
        try {
            Storage::disk($disk)->files('');

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
