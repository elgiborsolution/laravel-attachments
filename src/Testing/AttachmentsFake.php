<?php

namespace ElgiborSolution\Attachments\Testing;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test double: swaps the attachments disk for Storage::fake() and records stores and downloads.
 * The real manager code runs (validation, sniffing, tenancy, events, download headers), so tests exercise
 * the same paths as production. Never active unless AttachmentsFake::fake() is called; throws outside tests.
 */
final class AttachmentsFake extends AttachmentManager
{
    /** @var list<Attachment> */
    private array $stored = [];

    /** @var list<Attachment> */
    private array $downloaded = [];

    public static function fake(): self
    {
        if (! app()->runningUnitTests() && ! app()->environment('testing')) {
            throw new \LogicException('AttachmentsFake can only be used in tests.');
        }
        Storage::fake((string) config('attachments.disk'));
        $fake = new self(app());
        app()->instance(AttachmentManager::class, $fake);

        return $fake;
    }

    public function store(Model $model, $file, string $collection = 'default', ?string $name = null, ?string $uploadedBy = null, ?string $tenant = null): Attachment
    {
        return $this->stored[] = parent::store($model, $file, $collection, $name, $uploadedBy, $tenant);
    }

    public function complete(Attachment $attachment): Attachment
    {
        $completed = parent::complete($attachment);
        if (! in_array($completed, $this->stored, true)) {
            $this->stored[] = $completed;
        }

        return $completed;
    }

    public function response(Attachment $attachment, bool $inline = false): Response
    {
        $response = parent::response($attachment, $inline);
        $this->downloaded[] = $attachment;

        return $response;
    }

    /** @param  (callable(Attachment): bool)|string|null  $filter  a collection name or a callback */
    public function assertStored(callable|string|null $filter = null, int $times = 1): void
    {
        $matches = $this->matching($this->stored, $filter);
        Assert::assertCount($times, $matches, "Expected {$times} stored attachment(s), found ".count($matches).'.');
        foreach ($matches as $attachment) {
            Storage::disk($attachment->disk)->assertExists($attachment->path);
        }
    }

    public function assertNothingStored(): void
    {
        Assert::assertSame([], $this->stored, 'Attachments were stored.');
    }

    /** @param  Attachment|string|(callable(Attachment): bool)|null  $attachment  model, id or callback */
    public function assertDownloaded(Attachment|string|callable|null $attachment = null): void
    {
        $filter = match (true) {
            $attachment instanceof Attachment => fn (Attachment $a) => $a->is($attachment),
            is_string($attachment) => fn (Attachment $a) => $a->getKey() === $attachment,
            default => $attachment,
        };
        Assert::assertNotEmpty($this->matching($this->downloaded, $filter), 'The expected attachment was not downloaded.');
    }

    public function assertNothingDownloaded(): void
    {
        Assert::assertSame([], $this->downloaded, 'Attachments were downloaded.');
    }

    /**
     * @param  list<Attachment>  $attachments
     * @param  (callable(Attachment): bool)|string|null  $filter
     * @return list<Attachment>
     */
    private function matching(array $attachments, callable|string|null $filter): array
    {
        return array_values(array_filter($attachments, match (true) {
            $filter === null => fn () => true,
            is_string($filter) => fn (Attachment $a) => $a->collection === $filter,
            default => $filter,
        }));
    }
}
