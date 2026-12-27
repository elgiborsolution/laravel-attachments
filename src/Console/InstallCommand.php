<?php

namespace ElgiborSolution\Attachments\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'attachments:install {--force : Overwrite already published files}';

    protected $description = 'Publish the attachments config and print the next steps';

    public function handle(): int
    {
        $this->publishTags(['attachments-config']);
        $this->permissionsHint('attachments');
        $this->nextSteps([
            'php artisan migrate',
            'Set ATTACHMENTS_DISK to a private disk (local, or s3 without public visibility).',
            "Define Gate 'attachments.view' (downloads) and, for the upload API, 'attachments.create' plus attachments.attachables; both deny until defined.",
            'Optional: ATTACHMENTS_SCANNER=clamav and a queue worker; schedule attachments:prune.',
        ]);

        return self::SUCCESS;
    }
}
