<?php

namespace ElgiborSolution\Attachments\Jobs;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;

/** Scans one attachment; retries when the scanner gives no verdict. */
class ScanAttachment implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public string $attachmentId) {}

    /** Out of retries: the file stays `pending` (never served); attachments:rescan queues it again. */
    public function failed(?\Throwable $e): void
    {
        Log::error("attachments: scan of {$this->attachmentId} failed, file stays pending: ".($e?->getMessage() ?? 'unknown error'));
    }

    public function handle(AttachmentManager $attachments): void
    {
        $attachment = Attachment::query()->find($this->attachmentId);
        if ($attachment !== null && ! $attachment->awaitingUpload()) {
            $attachments->scan($attachment);
        }
    }
}
