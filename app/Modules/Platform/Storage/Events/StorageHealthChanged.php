<?php

declare(strict_types=1);

namespace App\Modules\Platform\Storage\Events;

/**
 * Dispatched when a storage disk transitions between healthy and
 * unhealthy, so listeners (the dashboard widget, the file delivery
 * path) can respond without polling.
 */
final class StorageHealthChanged
{
    public function __construct(
        public readonly string $disk,
        public readonly bool $healthy,
    ) {}
}
