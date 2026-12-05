<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Zlecenie i metadane pełnego eksportu danych sklepu do archiwum ZIP na dysku prywatnym (`local`).
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $requested_by
 * @property ShopArchiveState $state
 * @property string|null $file_path
 * @property int|null $file_size_bytes
 * @property string|null $file_sha256
 * @property int $files_count
 * @property int $rows_count
 * @property string|null $error_message
 * @property Carbon|null $ready_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $downloaded_at
 * @property int $downloads_count
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Shop $shop
 * @property-read User|null $requester
 */
#[Table('shop_archive_exports')]
class ShopArchiveExport extends Model
{
    public const DISK = 'local';

    protected $guarded = [];

    protected $attributes = [
        'state' => 'queued',
        'files_count' => 0,
        'rows_count' => 0,
        'downloads_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'state' => ShopArchiveState::class,
            'file_size_bytes' => 'integer',
            'files_count' => 'integer',
            'rows_count' => 'integer',
            'downloads_count' => 'integer',
            'ready_at' => 'datetime:Y-m-d H:i:s.u',
            'expires_at' => 'datetime:Y-m-d H:i:s.u',
            'downloaded_at' => 'datetime:Y-m-d H:i:s.u',
            'created_at' => 'datetime:Y-m-d H:i:s.u',
            'updated_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    public function isQueued(): bool
    {
        return $this->state === ShopArchiveState::Queued;
    }

    public function isReady(): bool
    {
        return $this->state === ShopArchiveState::Ready;
    }

    public function isFailed(): bool
    {
        return $this->state === ShopArchiveState::Failed;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && ! $this->expires_at->isFuture();
    }

    public function isDownloadable(): bool
    {
        return $this->isReady()
            && $this->file_path !== null
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    public function deleteFile(): void
    {
        if ($this->file_path === null) {
            return;
        }

        Storage::disk(self::DISK)->delete($this->file_path);
        $this->forceFill(['file_path' => null])->save();
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
