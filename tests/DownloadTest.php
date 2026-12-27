<?php

namespace ElgiborSolution\Attachments\Tests;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Tests\Fixtures\Files;
use ElgiborSolution\Attachments\Tests\Fixtures\Post;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

class DownloadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('attachments.view', fn ($user, Attachment $a) => true);
    }

    private function attach(string $content, string $name): Attachment
    {
        return app(TenantResolver::class)->runAs('acme', fn () => Post::query()->create(['title' => 'p'])
            ->attach(UploadedFile::fake()->createWithContent($name, $content)));
    }

    private function url(Attachment $a, bool $inline = false): string
    {
        return app(AttachmentManager::class)->temporaryUrl($a, $inline);
    }

    public function test_streams_the_file_as_an_attachment_with_safe_headers(): void
    {
        $a = $this->attach(Files::pdf(), 'Faktur Ñandú "Mei".pdf');

        $response = $this->actingAs($this->user(), 'api')->get($this->url($a));

        $response->assertOk();
        $this->assertSame(Files::pdf(), $response->streamedContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame((string) strlen(Files::pdf()), $response->headers->get('Content-Length'));
        $this->assertNull($response->headers->get('Content-Security-Policy'));
        $this->assertSame(
            'attachment; filename="Faktur Nandu Mei.pdf"; filename*=utf-8\'\'Faktur%20%C3%91and%C3%BA%20Mei.pdf',
            $response->headers->get('Content-Disposition'),
        );
    }

    public function test_inline_is_only_for_images_and_pdfs_and_adds_a_sandbox_csp(): void
    {
        $png = $this->attach(Files::png(), 'a.png');
        $response = $this->actingAs($this->user(), 'api')->get($this->url($png, inline: true));

        $this->assertStringStartsWith('inline;', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('sandbox', $response->headers->get('Content-Security-Policy'));
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
    }

    public function test_show_returns_metadata_and_a_signed_url(): void
    {
        $a = $this->attach(Files::pdf(), 'a.pdf');

        $response = $this->actingAs($this->user(), 'api')->getJson("/api/attachments/{$a->id}");

        $response->assertOk()->assertJsonPath('id', $a->id)->assertJsonPath('mime', 'application/pdf')->assertJsonMissingPath('path');
        $this->assertStringContainsString('signature=', (string) $response->json('download_url'));
        $this->actingAs($this->user(), 'api')->get((string) $response->json('download_url'))->assertOk();
    }

    public function test_show_uses_the_envelope_when_enabled(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $a = $this->attach(Files::pdf(), 'a.pdf');

        $this->actingAs($this->user(), 'api')->getJson("/api/attachments/{$a->id}")
            ->assertOk()->assertJsonPath('status', 200)->assertJsonPath('data.id', $a->id)->assertJsonPath('errors', null);
        $this->actingAs($this->user('globex', 2), 'api')->getJson("/api/attachments/{$a->id}")
            ->assertNotFound()->assertJsonPath('status', 404)->assertJsonPath('data', null);
    }

    public function test_s3_disks_redirect_to_a_temporary_url_with_the_disposition(): void
    {
        config(['filesystems.disks.s3' => [
            'driver' => 's3', 'key' => 'test', 'secret' => 'test', 'region' => 'ap-southeast-1', 'bucket' => 'files',
            'endpoint' => 'https://s3.example.test', 'use_path_style_endpoint' => true,
        ]]);
        $a = $this->attach(Files::pdf(), 'a.pdf');
        $a->forceFill(['disk' => 's3'])->save();

        $response = $this->actingAs($this->user(), 'api')->get($this->url($a));

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://s3.example.test/files/'.$a->path.'?', $location);
        $this->assertStringContainsString('response-content-disposition=attachment', $location);
        $this->assertStringContainsString('response-content-type=application%2Fpdf', $location);
        $this->assertStringContainsString('X-Amz-Expires=300', $location);
    }

    public function test_x_accel_redirect_and_x_sendfile_modes(): void
    {
        $a = $this->attach(Files::pdf(), 'a.pdf');

        config(['attachments.delivery' => 'x-accel-redirect']);
        $response = $this->actingAs($this->user(), 'api')->get($this->url($a));
        $this->assertSame('/protected-attachments/'.$a->path, $response->headers->get('X-Accel-Redirect'));
        $this->assertSame('', $response->getContent());
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        config(['attachments.delivery' => 'x-sendfile']);
        $response = $this->actingAs($this->user(), 'api')->get($this->url($a));
        $this->assertStringEndsWith($a->path, (string) $response->headers->get('X-Sendfile'));
    }

    public function test_download_ttl_is_configurable(): void
    {
        config(['attachments.url_ttl' => 60]);
        $a = $this->attach(Files::pdf(), 'a.pdf');
        $url = $this->url($a);

        $this->travel(61)->seconds();
        $this->actingAs($this->user(), 'api')->get($url)->assertForbidden();
    }
}
