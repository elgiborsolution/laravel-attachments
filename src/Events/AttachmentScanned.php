<?php

namespace ElgiborSolution\Attachments\Events;

use ElgiborSolution\Attachments\Models\Attachment;

/** The scanner found the file clean (status `clean`). */
class AttachmentScanned
{
    public function __construct(public Attachment $attachment) {}
}
