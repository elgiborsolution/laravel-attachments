<?php

namespace ElgiborSolution\Attachments\Tests;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Testing\AttachmentsFake;
use ElgiborSolution\Attachments\Tests\Fixtures\Files;
use ElgiborSolution\Attachments\Tests\Fixtures\Post;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\AssertionFailedError;

class FakeTest extends TestCase
{
    public function test_fake_records_stores_and_downloads(): void
    {
        $fake = AttachmentsFake::fake();
        Gate::define('attachments.view', fn () => true);
        $fake->assertNothingStored();
        $fake->assertNothingDownloaded();

        $a = Post::query()->create(['title' => 'p'])->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()), 'invoices');

        $fake->assertStored('invoices');
        $fake->assertStored(fn (Attachment $x) => $x->mime === 'application/pdf');
        $this->actingAs($this->user('x'), 'api');
        $a->forceFill(['tenant_id' => 'x'])->save();
        $this->get(app(AttachmentManager::class)->temporaryUrl($a))->assertOk();
        $fake->assertDownloaded($a);
        $fake->assertDownloaded($a->id);

        $this->expectException(AssertionFailedError::class);
        $fake->assertStored('other');
    }

    public function test_fake_still_validates(): void
    {
        $fake = AttachmentsFake::fake();

        try {
            Post::query()->create(['title' => 'p'])->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::html()));
        } catch (\ElgiborSolution\Attachments\Exceptions\AttachmentRejected) {
        }

        $fake->assertNothingStored();
    }

    public function test_fake_refuses_outside_tests(): void
    {
        $this->app['env'] = 'production';
        $this->expectException(\LogicException::class);
        AttachmentsFake::fake();
    }
}
