<?php

namespace ElgiborSolution\Attachments\Tests;

use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Tests\Fixtures\Files;
use ElgiborSolution\Attachments\Tests\Fixtures\Post;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class ApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['attachments.attachables' => ['post' => Post::class]]);
        Gate::define('Attachments.Files.Create', fn () => true);
        Gate::define('attachments.create', fn ($user, Post $post, string $collection) => $post->title === (string) $user->tenant_id);
        Gate::define('attachments.view', fn () => true);
        Storage::disk('local')->buildTemporaryUploadUrlsUsing(fn ($path, $expiration) => [
            'url' => 'https://upload.example.test/'.$path, 'headers' => ['Content-Type' => 'application/octet-stream'],
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    private function upload(Post $post, string $content, string $name, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/attachments', $extra + [
            'attachable_type' => 'post', 'attachable_id' => (string) $post->id, 'collection' => 'invoices',
            'file' => UploadedFile::fake()->createWithContent($name, $content),
        ]);
    }

    public function test_upload_route_stores_and_returns_201(): void
    {
        $post = Post::query()->create(['title' => 'acme']);

        $response = $this->actingAs($this->user('acme', 3), 'api')->upload($post, Files::pdf(), 'a.pdf');

        $response->assertCreated()->assertJsonPath('mime', 'application/pdf')->assertJsonPath('uploaded_by', '3');
        $a = Attachment::query()->findOrFail($response->json('id'));
        $this->assertSame('acme', $a->tenant_id);
        $this->assertSame('invoices', $a->collection);
    }

    public function test_upload_requires_the_permission(): void
    {
        Gate::define('Attachments.Files.Create', fn () => false);
        $post = Post::query()->create(['title' => 'acme']);

        $this->actingAs($this->user(), 'api')->upload($post, Files::pdf(), 'a.pdf')->assertForbidden();
        $this->assertSame(0, Attachment::query()->count());
    }

    public function test_upload_requires_the_create_gate_for_the_target_model(): void
    {
        $other = Post::query()->create(['title' => 'globex']); // the gate allows only own-tenant posts

        $this->actingAs($this->user('acme'), 'api')->upload($other, Files::pdf(), 'a.pdf')->assertForbidden();
    }

    public function test_upload_is_denied_when_the_create_gate_is_not_defined(): void
    {
        $this->app->forgetInstance(\Illuminate\Contracts\Auth\Access\Gate::class); // drop the gates from setUp
        Gate::clearResolvedInstances();
        Gate::define('Attachments.Files.Create', fn () => true);
        $post = Post::query()->create(['title' => 'acme']);

        $this->actingAs($this->user(), 'api')->upload($post, Files::pdf(), 'a.pdf')->assertForbidden();
    }

    public function test_upload_only_accepts_listed_model_types(): void
    {
        $post = Post::query()->create(['title' => 'acme']);
        $user = $this->actingAs($this->user(), 'api');

        $user->upload($post, Files::pdf(), 'a.pdf', ['attachable_type' => \ElgiborSolution\Attachments\Tests\Fixtures\User::class])
            ->assertUnprocessable()->assertJsonValidationErrors('attachable_type');
        $user->upload($post, Files::pdf(), 'a.pdf', ['attachable_id' => '999'])->assertNotFound();
        $user->upload($post, Files::pdf(), 'a.pdf', ['attachable_id' => 'abc'])->assertNotFound();
    }

    public function test_upload_rejection_is_422_with_an_error_code_in_the_envelope(): void
    {
        $post = Post::query()->create(['title' => 'acme']);
        $this->actingAs($this->user(), 'api')->upload($post, Files::html(), 'a.pdf')
            ->assertUnprocessable()->assertJsonPath('message', 'This file type is not allowed.');

        config(['elgibor.responses.envelope' => true]);
        $this->actingAs($this->user(), 'api')->upload($post, Files::html(), 'a.pdf')
            ->assertUnprocessable()
            ->assertJsonPath('status', 422)
            ->assertJsonPath('code', 'ATTACHMENT_REJECTED')
            ->assertJsonPath('message', 'This file type is not allowed.');
    }

    public function test_presigned_upload_flow(): void
    {
        $post = Post::query()->create(['title' => 'acme']);
        $user = $this->actingAs($this->user('acme', 3), 'api');

        $presign = $user->postJson('/api/attachments/presign', [
            'attachable_type' => 'post', 'attachable_id' => (string) $post->id, 'name' => 'scan.pdf', 'size' => strlen(Files::pdf()),
        ])->assertCreated();

        $id = (string) $presign->json('id');
        $a = Attachment::query()->findOrFail($id);
        $this->assertSame('https://upload.example.test/_incoming/acme/'.$a->id, $presign->json('upload.url'));
        $this->assertStringStartsNotWith('_incoming', $a->path); // the final key is never client-writable
        $this->assertSame('PUT', $presign->json('upload.method'));
        $this->assertTrue($a->awaitingUpload());
        $user->get(app(\ElgiborSolution\Attachments\AttachmentManager::class)->temporaryUrl($a))->assertStatus(423);

        Storage::disk('local')->put($this->staging($id), Files::pdf()); // the client's PUT

        $user->postJson("/api/attachments/{$id}/complete")->assertOk()
            ->assertJsonPath('mime', 'application/pdf')->assertJsonPath('sha256', hash('sha256', Files::pdf()));
        $this->assertTrue($a->fresh()?->isDownloadable());
        Storage::disk('local')->assertMissing('_incoming/acme/'.$id);
        $this->assertSame(Files::pdf(), Storage::disk('local')->get($a->path));

        // idempotent; a later write to the staging key changes nothing
        Storage::disk('local')->put('_incoming/acme/'.$id, Files::html());
        $user->postJson("/api/attachments/{$id}/complete")->assertOk()->assertJsonPath('sha256', hash('sha256', Files::pdf()));
        $this->assertSame(Files::pdf(), Storage::disk('local')->get($a->path));
    }

    public function test_complete_rejects_spoofed_content_and_deletes_the_object(): void
    {
        $post = Post::query()->create(['title' => 'acme']);
        $user = $this->actingAs($this->user('acme', 3), 'api');
        $id = (string) $user->postJson('/api/attachments/presign', [
            'attachable_type' => 'post', 'attachable_id' => (string) $post->id, 'name' => 'scan.pdf', 'size' => strlen(Files::html()),
        ])->json('id');
        $a = Attachment::query()->findOrFail($id);
        Storage::disk('local')->put($this->staging($id), Files::html());

        $user->postJson("/api/attachments/{$id}/complete")->assertUnprocessable();

        Storage::disk('local')->assertMissing($a->path);
        Storage::disk('local')->assertMissing($this->stagingPath($a));
        $this->assertNull(Attachment::withTrashed()->find($id));
    }

    public function test_complete_rejects_a_size_different_from_the_declared_one(): void
    {
        $post = Post::query()->create(['title' => 'acme']);
        $user = $this->actingAs($this->user('acme', 3), 'api');
        $id = (string) $user->postJson('/api/attachments/presign', [
            'attachable_type' => 'post', 'attachable_id' => (string) $post->id, 'name' => 'scan.pdf', 'size' => 10,
        ])->json('id');
        Storage::disk('local')->put($this->staging($id), Files::pdf());

        $user->postJson("/api/attachments/{$id}/complete")->assertUnprocessable()
            ->assertJsonPath('message', 'The uploaded file size does not match the declared size.');
    }

    public function test_presign_rejects_oversized_declarations(): void
    {
        config(['attachments.defaults.max_size' => 100]);
        $post = Post::query()->create(['title' => 'acme']);

        $this->actingAs($this->user(), 'api')->postJson('/api/attachments/presign', [
            'attachable_type' => 'post', 'attachable_id' => (string) $post->id, 'name' => 'a.pdf', 'size' => 101,
        ])->assertUnprocessable();
    }

    public function test_only_the_uploader_in_the_same_tenant_may_complete(): void
    {
        $post = Post::query()->create(['title' => 'acme']);
        $id = (string) $this->actingAs($this->user('acme', 3), 'api')->postJson('/api/attachments/presign', [
            'attachable_type' => 'post', 'attachable_id' => (string) $post->id, 'name' => 'scan.pdf', 'size' => strlen(Files::pdf()),
        ])->json('id');
        Storage::disk('local')->put($this->staging($id), Files::pdf());

        $this->actingAs($this->user('acme', 4), 'api')->postJson("/api/attachments/{$id}/complete")->assertForbidden();
        $this->actingAs($this->user('globex', 5), 'api')->postJson("/api/attachments/{$id}/complete")->assertNotFound();
    }

    private function staging(string $id): string
    {
        return $this->stagingPath(Attachment::query()->findOrFail($id));
    }

    private function stagingPath(Attachment $a): string
    {
        return (string) ($a->meta['staging'] ?? '');
    }

    public function test_routes_can_be_disabled(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutesByName())->keys()->sort()->values()->all();
        $this->assertSame(['attachments.complete', 'attachments.download', 'attachments.presign', 'attachments.show', 'attachments.upload'], $routes);
    }
}
