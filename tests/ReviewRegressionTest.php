<?php

namespace ElgiborSolution\Attachments\Tests;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Exceptions\AttachmentNotAvailable;
use ElgiborSolution\Attachments\Exceptions\AttachmentRejected;
use ElgiborSolution\Attachments\Exceptions\ScannerException;
use ElgiborSolution\Attachments\Exceptions\TenantMismatch;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Scanning\Scanner;
use ElgiborSolution\Attachments\Tests\Fixtures\Files;
use ElgiborSolution\Attachments\Tests\Fixtures\Invoice;
use ElgiborSolution\Attachments\Tests\Fixtures\Post;
use ElgiborSolution\Attachments\Tests\Fixtures\User;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/** Regressions for the independent review of 1.0.0 (PR #1). */
class ReviewRegressionTest extends TestCase
{
    private function pdf(string $name = 'a.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, Files::pdf());
    }

    // --- tenant of attach() ------------------------------------------------------------------

    public function test_attach_without_context_takes_the_models_tenant_instead_of_null(): void
    {
        $invoice = Invoice::query()->create(['title' => 'i', 'tenant_id' => 'acme']);

        $a = $invoice->attach($this->pdf()); // e.g. a job without runAs

        $this->assertSame('acme', $a->tenant_id);
        $this->assertStringStartsWith('acme/', $a->path);
        Gate::define('attachments.view', fn () => true);
        $this->actingAs($this->user('acme'), 'api')->get(app(AttachmentManager::class)->temporaryUrl($a))->assertOk();
        $nobody = User::query()->create(['id' => 9, 'name' => 'x', 'tenant_id' => null]);
        $this->actingAs($nobody, 'api')->get(app(AttachmentManager::class)->temporaryUrl($a))->assertNotFound();
    }

    public function test_attach_refuses_a_model_of_another_tenant(): void
    {
        $invoice = Invoice::query()->create(['title' => 'i', 'tenant_id' => 'acme']);

        try {
            app(TenantResolver::class)->runAs('globex', fn () => $invoice->attach($this->pdf()));
            $this->fail('cross-tenant attach accepted');
        } catch (TenantMismatch) {
        }
        $this->expectException(TenantMismatch::class);
        $invoice->attach($this->pdf(), tenant: 'globex');
    }

    public function test_explicit_tenant_is_used_for_models_without_a_tenant(): void
    {
        $a = Post::query()->create(['title' => 'p'])->attach($this->pdf(), tenant: 'acme');

        $this->assertSame('acme', $a->tenant_id);
        $this->assertSame('acme', Invoice::query()->create(['title' => 'i', 'tenant_id' => 'acme'])->attach($this->pdf(), tenant: 'acme')->tenant_id);
    }

    // --- upload API target checks --------------------------------------------------------------

    private function uploadApi(): void
    {
        Gate::define('Attachments.Files.Create', fn () => true);
        Gate::define('attachments.create', function ($user, $model, $collection) {
            $this->assertIsString($collection);

            return true;
        });
    }

    public function test_upload_api_refuses_a_target_model_of_another_tenant(): void
    {
        $this->uploadApi();
        config(['attachments.attachables' => ['invoice' => Invoice::class]]);
        $theirs = Invoice::query()->create(['title' => 'i', 'tenant_id' => 'globex']);
        $mine = Invoice::query()->create(['title' => 'i', 'tenant_id' => 'acme']);
        $user = $this->actingAs($this->user('acme'), 'api');

        $user->post('/api/attachments', ['attachable_type' => 'invoice', 'attachable_id' => (string) $theirs->id, 'file' => $this->pdf()])->assertNotFound();
        $user->postJson('/api/attachments/presign', ['attachable_type' => 'invoice', 'attachable_id' => (string) $theirs->id, 'name' => 'a.pdf', 'size' => 10])->assertNotFound();
        $user->post('/api/attachments', ['attachable_type' => 'invoice', 'attachable_id' => (string) $mine->id, 'file' => $this->pdf()])->assertCreated();
        $this->assertSame(1, Attachment::query()->count());
    }

    public function test_upload_api_per_attachable_collections(): void
    {
        $this->uploadApi();
        config(['attachments.attachables' => ['post' => ['model' => Post::class, 'collections' => ['photos', 'invoices']]]]);
        $post = Post::query()->create(['title' => 'p']);
        $user = $this->actingAs($this->user(), 'api');
        $body = fn (string $c) => ['attachable_type' => 'post', 'attachable_id' => (string) $post->id, 'collection' => $c, 'file' => $this->pdf()];

        $user->postJson('/api/attachments', $body('contracts'))->assertUnprocessable()->assertJsonValidationErrors('collection');
        $user->postJson('/api/attachments', $body('invoices'))->assertCreated();
    }

    // --- presign quotas ------------------------------------------------------------------------

    public function test_unfinished_presigns_do_not_block_real_uploads(): void
    {
        config(['attachments.collections.invoices.max_files' => 2]);
        Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn ($path, $exp) => ['url' => 'x', 'headers' => []]);
        $post = Post::query()->create(['title' => 'p']);
        $m = app(AttachmentManager::class);
        $m->presign($post, 'invoices', 'a.pdf', 10, 'u1');
        $m->presign($post, 'invoices', 'a.pdf', 10, 'u1');

        $post->attach($this->pdf(), 'invoices');
        $post->attach($this->pdf(), 'invoices');
        $this->expectException(AttachmentRejected::class);
        $post->attach($this->pdf(), 'invoices');
    }

    public function test_pending_presigns_are_capped_per_user(): void
    {
        config(['attachments.max_pending_presigns' => 2]);
        Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn ($path, $exp) => ['url' => 'x', 'headers' => []]);
        $post = Post::query()->create(['title' => 'p']);
        $m = app(AttachmentManager::class);
        $m->presign($post, 'default', 'a.pdf', 10, 'u1');
        $m->presign($post, 'default', 'a.pdf', 10, 'u1');
        $m->presign($post, 'default', 'a.pdf', 10, 'u2');

        $this->expectExceptionObject(new AttachmentRejected('Too many unfinished uploads; complete or wait for them to expire.'));
        $m->presign($post, 'default', 'a.pdf', 10, 'u1');
    }

    public function test_prune_removes_the_staging_object_of_unfinished_presigns(): void
    {
        Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn ($path, $exp) => ['url' => 'x', 'headers' => []]);
        $a = app(AttachmentManager::class)->presign(Post::query()->create(['title' => 'p']), 'default', 'a.pdf', 10, 'u1')['attachment'];
        $staging = (string) $a->meta['staging'];
        Storage::disk('local')->put($staging, 'half');
        $this->travel(25)->hours();

        $this->artisan('attachments:prune')->expectsOutput('Purged 1 attachment(s).');

        Storage::disk('local')->assertMissing($staging);
    }

    // --- inline + redirect ---------------------------------------------------------------------

    public function test_inline_downloads_on_redirect_disks_stream_through_php_with_nosniff_and_sandbox(): void
    {
        Gate::define('attachments.view', fn () => true);
        config(['attachments.delivery' => 'redirect']);
        Storage::disk('local')->buildTemporaryUrlsUsing(fn ($path) => 'https://bucket.example.test/'.$path);
        $a = app(TenantResolver::class)->runAs('acme', fn () => Post::query()->create(['title' => 'p'])
            ->attach(UploadedFile::fake()->createWithContent('a.png', Files::png())));
        $user = $this->actingAs($this->user(), 'api');

        $inline = $user->get(app(AttachmentManager::class)->temporaryUrl($a, inline: true));
        $inline->assertOk();
        $this->assertSame('sandbox', $inline->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $inline->headers->get('X-Content-Type-Options'));
        $this->assertSame(Files::png(), $inline->streamedContent());

        $user->get(app(AttachmentManager::class)->temporaryUrl($a))->assertRedirect('https://bucket.example.test/'.$a->path);
    }

    // --- scanning failures ---------------------------------------------------------------------

    public function test_scanner_failure_on_the_sync_queue_keeps_the_file_pending_without_an_error(): void
    {
        Log::spy();
        app()->instance(Scanner::class, new class implements Scanner
        {
            public function scan($stream): ?string
            {
                throw new ScannerException('clamd unreachable');
            }
        });

        $a = Post::query()->create(['title' => 'p'])->attach($this->pdf());

        $this->assertSame(Attachment::STATUS_PENDING, $a->fresh()?->status);
        Log::shouldHaveReceived('error')->withArgs(fn ($m) => str_contains($m, 'stays pending'));
    }

    // --- misc ----------------------------------------------------------------------------------

    public function test_read_stream_refuses_soft_deleted_attachments(): void
    {
        $a = Post::query()->create(['title' => 'p'])->attach($this->pdf());
        $a->delete();

        $this->expectException(AttachmentNotAvailable::class);
        $a->readStream();
    }

    public function test_bidi_and_separator_characters_are_stripped_from_names(): void
    {
        $post = Post::query()->create(['title' => 'p']);

        $this->assertSame('fdp.exe.pdf', $post->attach($this->pdf(), name: "\u{202E}fdp.exe.pdf")->original_name);
        $this->assertSame('abcd.pdf', $post->attach($this->pdf(), name: "a\u{2028}b\u{0085}c\u{2066}d.pdf")->original_name);
    }

    public function test_dedupe_never_reuses_a_soft_deleted_rows_file(): void
    {
        config(['attachments.dedupe' => true]);
        $post = Post::query()->create(['title' => 'p']);
        $a = $post->attach($this->pdf());
        $a->delete();

        $b = $post->attach($this->pdf());

        $this->assertNotSame($a->path, $b->path);
        app(AttachmentManager::class)->purge($a);
        Storage::disk('local')->assertExists($b->path);
    }

    // --- round 2 -------------------------------------------------------------------------------

    public function test_max_files_bypass_via_presign_then_complete(): void
    {
        $this->uploadApi();
        Gate::define('attachments.view', fn () => true);
        config(['attachments.attachables' => ['post' => Post::class], 'attachments.collections.invoices.max_files' => 1]);
        Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn ($path, $exp) => ['url' => 'https://u.test/'.$path, 'headers' => []]);
        $this->actingAs($this->user('acme', 3), 'api');
        $post = Post::query()->create(['title' => 'p']);
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = (string) $this->postJson('/api/attachments/presign', ['attachable_type' => 'post', 'attachable_id' => (string) $post->id,
                'collection' => 'invoices', 'name' => 'a.pdf', 'size' => strlen(Files::pdf())])->assertCreated()->json('id');
        }
        $statuses = [];
        foreach ($ids as $id) {
            $staging = (string) Attachment::query()->findOrFail($id)->meta['staging'];
            Storage::disk('local')->put($staging, Files::pdf());
            $statuses[] = $this->postJson("/api/attachments/{$id}/complete")->status();
            if (end($statuses) === 422) {
                Storage::disk('local')->assertMissing($staging);
                $this->assertNull(Attachment::withTrashed()->find($id));
            }
        }

        $this->assertSame([200, 422, 422], $statuses);
        $this->assertSame(1, $post->attachments('invoices')->count());
        $this->postJson("/api/attachments/{$ids[0]}/complete")->assertOk(); // the completed one stays idempotent
    }

    public function test_tenant_keys_starting_with_an_underscore_never_share_reserved_prefixes(): void
    {
        $m = app(AttachmentManager::class);

        $this->assertStringStartsWith('h-', $m->path('_incoming', 'X'));
        $this->assertStringStartsWith('h-', $m->path('_', 'X'));
        $this->assertStringStartsWith('_/', $m->path(null, 'X'));
        $this->assertStringStartsWith('acme_1/', $m->path('acme_1', 'X'));
    }

    public function test_a_partially_loaded_model_still_uses_its_stored_tenant(): void
    {
        $invoice = Invoice::query()->create(['title' => 'i', 'tenant_id' => 'globex']);
        $partial = Invoice::query()->select('id', 'title')->findOrFail($invoice->id);

        $this->assertSame('globex', $partial->attach($this->pdf())->tenant_id);
        $this->expectException(TenantMismatch::class);
        app(TenantResolver::class)->runAs('acme', fn () => $partial->attach($this->pdf()));
    }

    public function test_prune_lists_staging_and_removes_unreferenced_objects_past_the_upload_ttl(): void
    {
        Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn ($path, $exp) => ['url' => 'x', 'headers' => []]);
        $pending = app(AttachmentManager::class)->presign(Post::query()->create(['title' => 'p']), 'default', 'a.pdf', 10, 'u1')['attachment'];
        Storage::disk('local')->put((string) $pending->meta['staging'], 'half');      // still awaiting complete
        Storage::disk('local')->put('_incoming/acme/01ORPHANEDSTAGINGOBJECT000', 'x');   // its row is gone
        Storage::disk('local')->put('_incoming/acme/01FRESHSTAGINGOBJECT000000', 'x');
        touch(Storage::disk('local')->path('_incoming/acme/01ORPHANEDSTAGINGOBJECT000'), time() - 600);
        touch(Storage::disk('local')->path((string) $pending->meta['staging']), time() - 600);

        $this->artisan('attachments:prune', ['--pretend' => true])->expectsOutput('Would delete 1 stale staging object(s).');
        $this->artisan('attachments:prune')->expectsOutput('Deleted 1 stale staging object(s).');

        Storage::disk('local')->assertMissing('_incoming/acme/01ORPHANEDSTAGINGOBJECT000');
        Storage::disk('local')->assertExists('_incoming/acme/01FRESHSTAGINGOBJECT000000');
        Storage::disk('local')->assertExists((string) $pending->meta['staging']);
    }
}
