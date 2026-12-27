<?php

namespace ElgiborSolution\Attachments\Console;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

class PruneCommand extends Command
{
    protected $signature = 'attachments:prune
        {--days=30 : Purge attachments soft-deleted more than this many days ago}
        {--no-orphans : Skip attachments whose model no longer exists}';

    protected $description = 'Purge old soft-deleted attachments, unfinished presigned uploads and orphans (rows and files)';

    public function handle(AttachmentManager $attachments): int
    {
        $purged = 0;
        $purge = function (Attachment $attachment) use ($attachments, &$purged) {
            $attachments->purge($attachment);
            $purged++;
        };

        Attachment::onlyTrashed()->where('deleted_at', '<', now()->subDays(max(0, (int) $this->option('days'))))
            ->chunkById(200, fn (Collection $rows) => $rows->each($purge));

        // presigned uploads never completed: no hash yet (sha256 is indexed)
        Attachment::query()->whereNull('sha256')->where('created_at', '<', now()->subDay())
            ->chunkById(200, fn (Collection $rows) => $rows->each($purge));

        if (! $this->option('no-orphans')) {
            Attachment::query()->chunkById(500, function (Collection $rows) use ($purge) {
                foreach ($rows->groupBy('attachable_type') as $type => $group) {
                    $class = Relation::getMorphedModel($type) ?? $type;
                    if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
                        continue; // unknown type: never delete what we cannot check
                    }
                    $parent = new $class;
                    // no global scopes: soft-deleted parents (restorable) and rows hidden by tenant scopes still exist
                    $existing = $class::query()->withoutGlobalScopes()
                        ->whereIn($parent->getKeyName(), $group->pluck('attachable_id')->unique()->values()->all())
                        ->pluck($parent->getKeyName())->map(fn ($key) => (string) $key)->flip();
                    $group->reject(fn (Attachment $a) => $existing->has($a->attachable_id))->each($purge);
                }
            });
        }

        $this->info("Purged {$purged} attachment(s).");

        return self::SUCCESS;
    }
}
