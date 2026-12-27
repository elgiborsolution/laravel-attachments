<?php

namespace ElgiborSolution\Attachments\Events;

use ElgiborSolution\Attachments\Models\Attachment;

/** A file was stored (status `clean`, or `pending` when a scanner is on). */
class AttachmentStored
{
    public function __construct(public Attachment $attachment) {}
}
