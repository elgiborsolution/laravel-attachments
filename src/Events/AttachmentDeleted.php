<?php

namespace ElgiborSolution\Attachments\Events;

use ElgiborSolution\Attachments\Models\Attachment;

/** detach() (soft delete, $purged false) or purge() (row and file removed, $purged true). */
class AttachmentDeleted
{
    public function __construct(public Attachment $attachment, public bool $purged) {}
}
