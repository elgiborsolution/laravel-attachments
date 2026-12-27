<?php

namespace ElgiborSolution\Attachments\Events;

use ElgiborSolution\Attachments\Models\Attachment;

/** The scanner found malware (status `infected`); the file is never served. */
class AttachmentInfected
{
    public function __construct(public Attachment $attachment, public string $signature) {}
}
