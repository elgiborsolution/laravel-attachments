<?php

namespace ElgiborSolution\Attachments\Console;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToListContents;

/**
 * With database-per-tenant tenancy, run it inside each tenant (e.g. tenants:run), never only in the central
 * context: there the tenants' models do not exist and every attachment would look orphaned.
 */
class PruneCommand extends Command
{
    protected $signature = 'attachments:prune
        {--days=30 : Purge attachments soft-deleted more than this many days ago}
        {--older-than=7 : Orphans: only attachments created more than this many days ago}
        {--no-orphans : Skip attachments whose model no longer exists}
        {--pretend : Only count what would be purged}';

    protected $description = 'Purge old soft-deleted attachments, unfinished presigned uploads and orphans (rows and files)';

    public function handle(AttachmentManager $attachments): int
    {
        $pretend = (bool) $this->option('pretend');
        $purged = 0;
        $purge = function (Attachment $attachment) use ($attachments, $pretend, &$purged) {
            if (! $pretend) {
                $attachments->purge($attachment);
            }
            $purged++;
        };

        Attachment::onlyTrashed()->where('deleted_at', '<', now()->subDays(max(0, (int) $this->option('days'))))
            ->chunkById(200, fn (Collection $rows) => $rows->each($purge));

        // presigned uploads never completed (no hash yet; sha256 is indexed): row + staging object
        Attachment::query()->whereNull('sha256')->where('created_at', '<', now()->subDay())
            ->chunkById(200, fn (Collection $rows) => $rows->each($purge));

        if (! $this->option('no-orphans')) {
            $cutoff = now()->subDays(max(0, (int) $this->option('older-than')));
            Attachment::query()->where('created_at', '<', $cutoff)->chunkById(500, function (Collection $rows) use ($purge) {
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

        $this->info(($pretend ? 'Would purge' : 'Purged')." {$purged} attachment(s).");
        $staged = $this->pruneStaging($pretend);
        $this->info(($pretend ? 'Would delete' : 'Deleted')." {$staged} stale staging object(s).");

        return self::SUCCESS;
    }

    /**
     * Staged uploads (`_incoming/`) older than the upload URL lifetime that no unfinished upload row still needs:
     * leftovers of rejected or purged uploads, or a form replayed after complete. Listed lazily.
     */
    private function pruneStaging(bool $pretend): int
    {
        $disk = Storage::disk((string) config('attachments.disk'));
        $cutoff = now()->subSeconds(max(1, (int) config('attachments.url_ttl', 300)))->getTimestamp();
        $deleted = 0;
        try {
            foreach ($disk->getDriver()->listContents('_incoming', true) as $item) {
                if (! $item->isFile() || ($item->lastModified() ?? PHP_INT_MAX) >= $cutoff) {
                    continue;
                }
                if (Attachment::query()->whereKey(basename($item->path()))->whereNull('sha256')->exists()) {
                    continue; // still awaiting complete: expires with its row after a day
                }
                if (! $pretend) {
                    $disk->delete($item->path());
                }
                $deleted++;
            }
        } catch (UnableToListContents) {
            // no staging prefix yet
        }

        return $deleted;
    }
}
