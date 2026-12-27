<?php

namespace ElgiborSolution\Attachments\Console;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Jobs\ScanAttachment;
use ElgiborSolution\Attachments\Models\Attachment;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;

class RescanCommand extends Command
{
    protected $signature = 'attachments:rescan {--status=pending : pending, clean, infected or all}';

    protected $description = 'Queue a virus scan for attachments (e.g. after a signature update)';

    public function handle(AttachmentManager $attachments): int
    {
        if (! $attachments->scanning()) {
            $this->error('No scanner is configured (attachments.scanner).');

            return self::FAILURE;
        }
        $status = $this->option('status');
        if (! in_array($status, ['pending', 'clean', 'infected', 'all'], true)) {
            $this->error('--status must be pending, clean, infected or all.');

            return self::FAILURE;
        }

        $queued = 0;
        Attachment::query()->whereNotNull('sha256')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->select('id')
            ->chunkById(500, function (Collection $rows) use (&$queued) {
                foreach ($rows as $row) {
                    Bus::dispatch((new ScanAttachment($row->id))
                        ->onConnection(config('attachments.queue.connection'))
                        ->onQueue(config('attachments.queue.name')));
                    $queued++;
                }
            });

        $this->info("Queued {$queued} scan(s).");

        return self::SUCCESS;
    }
}
