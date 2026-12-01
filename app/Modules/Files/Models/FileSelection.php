<?php

declare(strict_types=1);

namespace App\Modules\Files\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A one-shot snapshot of every file and folder matching a filter at a
 * point in time — created when a user clicks "select all current filter".
 *
 * Once used for a bulk operation the row is stamped and may not be reused,
 * so the same batch can never be submitted twice.
 *
 * @property string $id
 * @property int $user_id
 * @property string $filter_hash
 * @property list<int> $file_ids
 * @property list<int> $folder_ids
 * @property list<int> $deletable_file_ids
 * @property Carbon $snapshot_at
 * @property Carbon|null $used_at
 * @property string|null $used_for
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class FileSelection extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'file_ids' => 'array',
            'folder_ids' => 'array',
            'deletable_file_ids' => 'array',
            'snapshot_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whether every file id in the payload matches what was in the snapshot.
     *
     * @param  list<int>  $submittedFileIds
     * @param  list<int>  $submittedFolderIds
     */
    public function matchesPayload(array $submittedFileIds, array $submittedFolderIds): bool
    {
        $snapshotFileIds = $this->file_ids ?? [];
        $snapshotFolderIds = $this->folder_ids ?? [];

        sort($submittedFileIds);
        sort($snapshotFileIds);
        sort($submittedFolderIds);
        sort($snapshotFolderIds);

        return $submittedFileIds === $snapshotFileIds
            && $submittedFolderIds === $snapshotFolderIds;
    }
}
