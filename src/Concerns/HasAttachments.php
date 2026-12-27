<?php

namespace ElgiborSolution\Attachments\Concerns;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use Illuminate\Http\UploadedFile;

/**
 * Attach files to an Eloquent model.
 *
 * @mixin \Illuminate\Database\Eloquent\Model
 */
trait HasAttachments
{
    /**
     * Attachments of this model (all collections when $collection is null). One indexed query;
     * `with('attachments')` eager-loads without N+1.
     *
     * @return AttachmentsRelation<$this>
     */
    public function attachments(?string $collection = null): AttachmentsRelation
    {
        $instance = new Attachment;
        $relation = new AttachmentsRelation(
            $instance->newQuery(), $this, 'attachments.attachable_type', 'attachments.attachable_id', $this->getKeyName()
        );
        if ($collection !== null) {
            $relation->where('attachments.collection', $collection);
        }

        return $relation;
    }

    public function firstAttachment(?string $collection = null): ?Attachment
    {
        return $this->attachments($collection)->orderBy('attachments.id')->first();
    }

    /**
     * Validate and store a file. $file: an UploadedFile, a local file path (trusted, from your code) or a
     * readable stream. $name: download name (default: the client/base name; required for useful names from streams).
     * $tenant: default TenantResolver::current(), else this model's tenant attribute (config attachments.tenant_attribute).
     *
     * @param  UploadedFile|string|resource  $file
     *
     * @throws \ElgiborSolution\Attachments\Exceptions\AttachmentRejected
     * @throws \ElgiborSolution\Attachments\Exceptions\TenantMismatch when this model belongs to another tenant
     */
    public function attach($file, string $collection = 'default', ?string $name = null, ?string $tenant = null): Attachment
    {
        return app(AttachmentManager::class)->store($this, $file, $collection, $name, null, $tenant);
    }

    /** Soft-delete one attachment of this model (by model or id). */
    public function detach(Attachment|string $attachment): void
    {
        $found = $this->attachments()->whereKey($attachment instanceof Attachment ? $attachment->getKey() : $attachment)->first();
        if ($found !== null) {
            app(AttachmentManager::class)->detach($found);
        }
    }

    /** Remove one attachment of this model and its file (also when already soft-deleted). */
    public function purge(Attachment|string $attachment): void
    {
        $found = $this->attachments()->withTrashed()->whereKey($attachment instanceof Attachment ? $attachment->getKey() : $attachment)->first();
        if ($found !== null) {
            app(AttachmentManager::class)->purge($found);
        }
    }
}
