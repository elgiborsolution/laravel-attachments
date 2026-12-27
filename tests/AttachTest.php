<?php

namespace ElgiborSolution\Attachments\Tests;

use ElgiborSolution\Attachments\Events\AttachmentDeleted;
use ElgiborSolution\Attachments\Events\AttachmentStored;
use ElgiborSolution\Attachments\Exceptions\AttachmentRejected;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Tests\Fixtures\Doc;
use ElgiborSolution\Attachments\Tests\Fixtures\Files;
use ElgiborSolution\Attachments\Tests\Fixtures\Post;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

class AttachTest extends TestCase
{
    public function test_attach_stores_metadata_and_fires_stored(): void
    {
        Event::fake([AttachmentStored::class]);
        $user = $this->user('acme', 7);
        $this->app['request']->setUserResolver(fn () => $user); // as inside an HTTP request
        $post = Post::query()->create(['title' => 'p']);

        $a = $post->attach(UploadedFile::fake()->createWithContent('Faktur Mei.pdf', Files::pdf()), 'invoices');

        $this->assertSame(26, strlen($a->id));
        $this->assertSame('acme', $a->tenant_id);
        $this->assertSame((string) $post->id, $a->attachable_id);
        $this->assertSame($post->getMorphClass(), $a->attachable_type);
        $this->assertSame('invoices', $a->collection);
        $this->assertSame('application/pdf', $a->mime);
        $this->assertSame(strlen(Files::pdf()), $a->size);
        $this->assertSame(hash('sha256', Files::pdf()), $a->sha256);
        $this->assertSame('7', $a->uploaded_by);
        $this->assertSame(Attachment::STATUS_CLEAN, $a->status);
        $this->assertSame('Faktur Mei.pdf', $a->original_name);
        $this->assertSame(Files::pdf(), Storage::disk('local')->get($a->path));
        Event::assertDispatched(AttachmentStored::class);
    }

    public function test_attach_accepts_paths_and_streams(): void
    {
        $post = Post::query()->create(['title' => 'p']);
        $byPath = $post->attach(Files::temp(Files::pdf()), 'docs', 'a.pdf');
        $stream = fopen(Files::temp(Files::png()), 'rb');
        $byStream = $post->attach($stream, 'docs');

        $this->assertSame('application/pdf', $byPath->mime);
        $this->assertSame('image/png', $byStream->mime);
        $this->assertSame('file.png', $byStream->original_name);
        $this->assertNull($byStream->tenant_id);
        $this->assertStringStartsWith('_/', $byStream->path);
    }

    public function test_uuid_parents_work(): void
    {
        $doc = Doc::query()->create(['title' => 'd']);
        $a = $doc->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()));

        $this->assertSame($doc->id, $a->attachable_id);
        $this->assertTrue($doc->attachments()->first()?->is($a));
        $this->assertTrue($a->attachable?->is($doc));
    }

    public function test_listing_is_one_query_and_eager_loading_has_no_n_plus_one(): void
    {
        $posts = collect(range(1, 5))->map(fn ($i) => Post::query()->create(['title' => "p{$i}"]));
        foreach ($posts as $post) {
            $post->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()), 'invoices');
            $post->attach(UploadedFile::fake()->createWithContent('b.png', Files::png()), 'photos');
        }

        DB::enableQueryLog();
        $invoices = $posts[0]->attachments('invoices')->get();
        $this->assertCount(1, DB::getQueryLog());
        $this->assertCount(1, $invoices);

        DB::flushQueryLog();
        $loaded = Post::query()->with('attachments')->get();
        $loaded->each(fn (Post $p) => $p->attachments->count());
        $this->assertCount(2, DB::getQueryLog());
        $this->assertSame(10, $loaded->sum(fn (Post $p) => $p->attachments->count()));

        DB::flushQueryLog();
        Post::query()->with(['attachments' => fn ($q) => $q->where('collection', 'photos')])->get();
        $this->assertCount(2, DB::getQueryLog());
    }

    public function test_listing_uses_the_attachable_index(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('EXPLAIN format checked on sqlite');
        }
        $post = Post::query()->create(['title' => 'p']);
        $query = $post->attachments('invoices');
        $plan = collect(DB::select('EXPLAIN QUERY PLAN '.$query->toSql(), $query->getBindings()))->pluck('detail')->implode(' ');

        $this->assertStringContainsString('attachments_attachable_type_attachable_id_collection_index', $plan);
    }

    public function test_first_attachment(): void
    {
        $post = Post::query()->create(['title' => 'p']);
        $first = $post->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()));
        $post->attach(UploadedFile::fake()->createWithContent('b.pdf', Files::pdf()));

        $this->assertTrue($post->firstAttachment()?->is($first));
        $this->assertNull($post->firstAttachment('other'));
    }

    public function test_max_files_per_collection(): void
    {
        config(['attachments.collections.avatar' => ['max_files' => 1, 'mimes' => ['image/png']]]);
        $post = Post::query()->create(['title' => 'p']);
        $post->attach(UploadedFile::fake()->createWithContent('a.png', Files::png()), 'avatar');

        $this->expectExceptionObject(new AttachmentRejected('This collection holds at most 1 files.'));
        $post->attach(UploadedFile::fake()->createWithContent('b.png', Files::png()), 'avatar');
    }

    public function test_per_collection_mimes(): void
    {
        config(['attachments.collections.invoices.mimes' => ['application/pdf']]);

        $this->expectException(AttachmentRejected::class);
        Post::query()->create(['title' => 'p'])->attach(UploadedFile::fake()->createWithContent('a.png', Files::png()), 'invoices');
    }

    public function test_dotted_collection_names_do_not_traverse_config(): void
    {
        config(['attachments.collections.invoices' => ['mimes' => ['image/png']]]);

        $this->assertSame((array) config('attachments.defaults.mimes'), app(\ElgiborSolution\Attachments\AttachmentManager::class)->rules('invoices.mimes')['mimes']);
    }

    public function test_invalid_collection_name(): void
    {
        $this->expectException(AttachmentRejected::class);
        Post::query()->create(['title' => 'p'])->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()), '../x');
    }

    public function test_missing_extension_gets_the_sniffed_one(): void
    {
        $a = Post::query()->create(['title' => 'p'])->attach(UploadedFile::fake()->createWithContent('scan', Files::pdf()));

        $this->assertSame('scan.pdf', $a->original_name);
    }

    public function test_detach_soft_deletes_and_purge_removes_the_file(): void
    {
        Event::fake([AttachmentDeleted::class]);
        $post = Post::query()->create(['title' => 'p']);
        $a = $post->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()));

        $post->detach($a);
        $this->assertSoftDeleted($a);
        $this->assertCount(0, $post->attachments()->get());
        Storage::disk('local')->assertExists($a->path);

        $post->purge($a->id);
        $this->assertNull(Attachment::withTrashed()->find($a->id));
        Storage::disk('local')->assertMissing($a->path);
        Event::assertDispatchedTimes(AttachmentDeleted::class, 2);
    }

    public function test_detach_ignores_other_models_attachments(): void
    {
        $mine = Post::query()->create(['title' => 'a']);
        $other = Post::query()->create(['title' => 'b']);
        $a = $other->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()));

        $mine->detach($a);
        $mine->purge($a);

        $this->assertNotNull($a->fresh());
        $this->assertNull($a->fresh()->deleted_at);
    }

    public function test_dedupe_reuses_the_file_within_a_tenant_only(): void
    {
        config(['attachments.dedupe' => true]);
        $resolver = app(TenantResolver::class);
        $post = Post::query()->create(['title' => 'p']);
        $attach = fn () => $post->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()));

        $a = $resolver->runAs('acme', $attach);
        $b = $resolver->runAs('acme', $attach);
        $c = $resolver->runAs('globex', $attach);

        $this->assertSame($a->path, $b->path);
        $this->assertNotSame($a->path, $c->path);
        $this->assertCount(2, Storage::disk('local')->allFiles());

        $post->purge($a);
        Storage::disk('local')->assertExists($b->path); // still referenced
        $post->purge($b);
        Storage::disk('local')->assertMissing($b->path);
    }
}
