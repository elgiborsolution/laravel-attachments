<?php

namespace ElgiborSolution\Attachments\Tests;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Tests\Fixtures\Files;
use ElgiborSolution\Attachments\Tests\Fixtures\Post;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Against a real S3-compatible server (CI: SeaweedFS). Set S3_TEST_ENDPOINT (e.g. http://127.0.0.1:8333),
 * optionally S3_TEST_KEY / S3_TEST_SECRET / S3_TEST_BUCKET.
 */
class S3Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $endpoint = getenv('S3_TEST_ENDPOINT');
        if (! is_string($endpoint) || $endpoint === '') {
            $this->markTestSkipped('S3_TEST_ENDPOINT not set');
        }
        $bucket = getenv('S3_TEST_BUCKET') ?: 'att';
        config(['filesystems.disks.s3' => [
            'driver' => 's3', 'key' => getenv('S3_TEST_KEY') ?: 'minio', 'secret' => getenv('S3_TEST_SECRET') ?: 'minio12345',
            'region' => 'us-east-1', 'bucket' => $bucket, 'endpoint' => $endpoint, 'use_path_style_endpoint' => true, 'throw' => true,
        ], 'attachments.disk' => 's3']);
        Storage::forgetDisk('s3');
        try {
            Storage::disk('s3')->getClient()->createBucket(['Bucket' => $bucket]);
        } catch (\Throwable) {
            // exists
        }
        config(['attachments.attachables' => ['post' => Post::class]]);
        Gate::define('Attachments.Files.Create', fn () => true);
        Gate::define('attachments.create', fn () => true);
        Gate::define('attachments.view', fn () => true);
    }

    /**
     * @param  array<string, string>  $fields
     * @return array{0: int, 1: string}
     */
    private function postForm(string $url, array $fields, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields + ['file' => new \CURLStringFile($body, 'upload.bin', 'application/octet-stream')],
            CURLOPT_RETURNTRANSFER => true,
        ]);
        $out = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $out];
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private function fetch(string $url): array
    {
        $headers = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }

            return strlen($line);
        }]);
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $headers, $body];
    }

    private function presign(int $size): \Illuminate\Testing\TestResponse
    {
        $post = Post::query()->create(['title' => 'p']);

        return $this->postJson('/api/attachments/presign', [
            'attachable_type' => 'post', 'attachable_id' => (string) $post->id, 'name' => 'a.pdf', 'size' => $size,
        ])->assertCreated()->assertJsonPath('upload.method', 'POST');
    }

    public function test_presigned_post_flow_keeps_the_final_key_out_of_client_reach(): void
    {
        $this->actingAs($this->user('acme', 3), 'api');
        $p = $this->presign(strlen(Files::pdf()));
        $url = (string) $p->json('upload.url');
        $fields = (array) $p->json('upload.fields');
        $id = (string) $p->json('id');
        $a = Attachment::query()->findOrFail($id);

        // the policy pins the byte size: bigger or smaller bodies are refused by S3
        $this->assertGreaterThanOrEqual(400, $this->postForm($url, $fields, Files::pdf(3 * 1048576))[0]);
        // the policy pins the key: the final key cannot be targeted with it
        $this->assertGreaterThanOrEqual(400, $this->postForm($url, ['key' => $a->path] + $fields, Files::pdf())[0]);

        [$status] = $this->postForm($url, $fields, Files::pdf());
        $this->assertLessThan(300, $status);
        $this->postJson("/api/attachments/{$id}/complete")->assertOk()->assertJsonPath('status', 'clean');
        $this->assertSame(Files::pdf(), Storage::disk('s3')->get($a->path));
        $this->assertFalse(Storage::disk('s3')->exists((string) $a->meta['staging']));

        // replaying the still-valid upload form after complete only recreates a staging object
        $this->postForm($url, $fields, str_pad(Files::html(), strlen(Files::pdf())));
        $this->assertSame(hash('sha256', Files::pdf()), hash('sha256', (string) Storage::disk('s3')->get($a->path)));
        $this->postJson("/api/attachments/{$id}/complete")->assertOk()->assertJsonPath('sha256', hash('sha256', Files::pdf()));
        $this->assertSame(Files::pdf(), Storage::disk('s3')->get($a->path));
        Storage::disk('s3')->delete((string) $a->meta['staging']);
    }

    public function test_complete_rejects_spoofed_content_and_cleans_up(): void
    {
        $this->actingAs($this->user('acme', 3), 'api');
        $body = str_pad(Files::html(), 200);
        $p = $this->presign(strlen($body));
        $a = Attachment::query()->findOrFail((string) $p->json('id'));
        $this->postForm((string) $p->json('upload.url'), (array) $p->json('upload.fields'), $body);

        $this->postJson("/api/attachments/{$a->id}/complete")->assertUnprocessable();

        $this->assertFalse(Storage::disk('s3')->exists((string) $a->meta['staging']));
        $this->assertFalse(Storage::disk('s3')->exists($a->path));
        $this->assertNull(Attachment::withTrashed()->find($a->id));
    }

    public function test_downloads_redirect_with_a_short_ttl_and_inline_streams_through_php(): void
    {
        $user = $this->user('acme');
        $a = app(\ElgiborSolution\Support\Tenancy\TenantResolver::class)->runAs('acme', fn () => Post::query()->create(['title' => 'p'])
            ->attach(UploadedFile::fake()->createWithContent('a.png', Files::png())));
        $this->assertSame(Files::png(), stream_get_contents($a->readStream()));
        $this->actingAs($user, 'api');

        $redirect = $this->get(app(AttachmentManager::class)->temporaryUrl($a));
        $redirect->assertRedirect();
        $location = (string) $redirect->headers->get('Location');
        $this->assertStringContainsString('X-Amz-Expires=60', $location);
        [$status, $headers, $body] = $this->fetch($location);
        $this->assertSame(200, $status);
        $this->assertSame(Files::png(), $body);
        $this->assertStringStartsWith('attachment', $headers['content-disposition'] ?? '');

        $inline = $this->get(app(AttachmentManager::class)->temporaryUrl($a, inline: true));
        $inline->assertOk();
        $this->assertSame('sandbox', $inline->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $inline->headers->get('X-Content-Type-Options'));
        $this->assertSame(Files::png(), $inline->streamedContent());
    }
}
