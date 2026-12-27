<?php

namespace ElgiborSolution\Attachments\Models;

use ElgiborSolution\Attachments\Exceptions\AttachmentNotAvailable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * A stored file. The id is a ULID (not enumerable); the path never contains the client's file name.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $attachable_type
 * @property string $attachable_id
 * @property string $collection
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string|null $mime
 * @property int|null $size
 * @property string|null $sha256
 * @property string|null $uploaded_by
 * @property string $status
 * @property array<string, mixed>|null $meta
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 */
class Attachment extends Model
{
    use HasUlids;
    use SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_CLEAN = 'clean';

    public const STATUS_INFECTED = 'infected';

    protected $table = 'attachments';

    protected $guarded = [];

    protected $hidden = ['disk', 'path', 'attachable_type', 'meta', 'deleted_at'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'size' => 'integer'];
    }

    /** @return MorphTo<Model, $this> */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    /** Scanned clean (or no scanner) and fully uploaded. (Not isClean(): that is Eloquent's dirty check.) */
    public function isDownloadable(): bool
    {
        return $this->status === self::STATUS_CLEAN && ! $this->awaitingUpload();
    }

    /** True while a presigned upload has not been completed. */
    public function awaitingUpload(): bool
    {
        return (bool) ($this->meta['awaiting_upload'] ?? false);
    }

    /**
     * Readable stream of the file. Refuses files that are not clean. Does NOT check the tenant or the
     * `attachments.view` Gate: callers outside the download route must do that themselves.
     *
     * @return resource
     */
    public function readStream()
    {
        if (! $this->isDownloadable() || $this->trashed()) {
            throw new AttachmentNotAvailable;
        }
        $stream = Storage::disk($this->disk)->readStream($this->path);
        if (! is_resource($stream)) {
            throw new AttachmentNotAvailable;
        }

        return $stream;
    }
}
