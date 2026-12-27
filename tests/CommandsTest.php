<?php

namespace ElgiborSolution\Attachments\Tests;

use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Tests\Fixtures\Files;
use ElgiborSolution\Attachments\Tests\Fixtures\Post;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

class CommandsTest extends TestCase
{
    private function attach(Post $post): Attachment
    {
        return $post->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()));
    }

    public function test_prune_purges_old_soft_deleted_orphans_and_stale_presigned_uploads(): void
    {
        $post = Post::query()->create(['title' => 'p']);
        $keep = $this->attach($post);
        $recent = $this->attach($post);
        $old = $this->attach($post);
        $recent->delete();
        $old->delete();
        Attachment::withTrashed()->whereKey($old->id)->update(['deleted_at' => now()->subDays(31)]);

        $gone = Post::query()->create(['title' => 'gone']);
        $orphan = $this->attach($gone);
        $gone->forceDelete();
        Attachment::query()->whereKey($orphan->id)->update(['created_at' => now()->subDays(8)]);
        $trashedParent = Post::query()->create(['title' => 'trashed']);
        $kept = $this->attach($trashedParent);
        $trashedParent->delete();

        $stale = Attachment::query()->create([
            'tenant_id' => null, 'attachable_type' => $post->getMorphClass(), 'attachable_id' => (string) $post->id,
            'collection' => 'default', 'disk' => 'local', 'path' => '_/2026/01/stale', 'original_name' => 'x.pdf',
            'status' => 'pending', 'meta' => ['awaiting_upload' => true, 'expected_size' => 5],
        ]);
        Attachment::query()->whereKey($stale->id)->update(['created_at' => now()->subDays(2)]);

        $this->artisan('attachments:prune', ['--pretend' => true])->expectsOutput('Would purge 3 attachment(s).')->assertSuccessful();
        $this->assertNotNull(Attachment::withTrashed()->find($old->id));
        $this->artisan('attachments:prune')->expectsOutput('Purged 3 attachment(s).')->assertSuccessful();

        $this->assertNotNull(Attachment::query()->find($keep->id));
        $this->assertNotNull(Attachment::withTrashed()->find($recent->id));
        $this->assertNotNull(Attachment::query()->find($kept->id));
        $this->assertNull(Attachment::withTrashed()->find($old->id));
        $this->assertNull(Attachment::withTrashed()->find($orphan->id));
        $this->assertNull(Attachment::withTrashed()->find($stale->id));
        Storage::disk('local')->assertMissing($old->path);
        Storage::disk('local')->assertMissing($orphan->path);
        Storage::disk('local')->assertExists($keep->path);
    }

    public function test_prune_skips_orphans_on_request_and_unknown_types(): void
    {
        $post = Post::query()->create(['title' => 'p']);
        $a = $this->attach($post);
        Attachment::query()->whereKey($a->id)->update(['attachable_type' => 'App\\Models\\Removed', 'attachable_id' => '99']);
        $post->forceDelete();
        $b = $this->attach(Post::query()->create(['title' => 'x']));
        Post::query()->forceDelete();

        $this->artisan('attachments:prune', ['--no-orphans' => true, '--older-than' => 0])->expectsOutput('Purged 0 attachment(s).');
        $this->artisan('attachments:prune')->expectsOutput('Purged 0 attachment(s).'); // within the 7-day grace
        $this->travel(2)->seconds();
        $this->artisan('attachments:prune', ['--older-than' => 0])->expectsOutput('Purged 1 attachment(s).');
        $this->assertNotNull(Attachment::query()->find($a->id));
        $this->assertNull(Attachment::query()->find($b->id));
    }

    public function test_install_is_idempotent_and_never_migrates(): void
    {
        $target = config_path('attachments.php');
        File::delete($target);

        $this->artisan('attachments:install')->assertSuccessful();
        $this->assertFileExists($target);
        file_put_contents($target, "<?php return ['edited' => true];");

        $this->artisan('attachments:install')->assertSuccessful();
        $this->assertStringContainsString('edited', (string) file_get_contents($target));

        $this->artisan('attachments:install', ['--force' => true])->assertSuccessful();
        $this->assertStringNotContainsString("'edited'", (string) file_get_contents($target));
        File::delete($target);
    }
}
