<?php

namespace ElgiborSolution\Attachments\Tests;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Events\AttachmentInfected;
use ElgiborSolution\Attachments\Exceptions\AttachmentRejected;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Scanning\Scanner;
use ElgiborSolution\Attachments\Tests\Fixtures\Files;
use ElgiborSolution\Attachments\Tests\Fixtures\Post;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

class SecurityTest extends TestCase
{
    private function attachAs(string $tenant, string $content, string $name, string $collection = 'default'): Attachment
    {
        $post = Post::query()->create(['title' => 'p']);

        return app(TenantResolver::class)->runAs($tenant, fn () => $post->attach(UploadedFile::fake()->createWithContent($name, $content), $collection));
    }

    private function allowView(): void
    {
        Gate::define('attachments.view', fn ($user, Attachment $a) => true);
    }

    // --- path traversal -------------------------------------------------------------------------

    public function test_client_file_name_never_reaches_the_storage_path(): void
    {
        $a = $this->attachAs('acme', Files::pdf(), '../../../etc/passwd.pdf');

        $this->assertMatchesRegularExpression('#^acme/\d{4}/\d{2}/[0-9A-HJKMNP-TV-Z]{26}$#', $a->path);
        $this->assertSame($a->id, basename($a->path));
        $this->assertSame('passwd.pdf', $a->original_name);
        Storage::disk('local')->assertExists($a->path);
    }

    public function test_windows_separators_and_control_characters_are_stripped_from_the_name(): void
    {
        $a = $this->attachAs('acme', Files::pdf(), "..\\..\\evil\r\n\"x.pdf");

        $this->assertSame('evilx.pdf', $a->original_name);
    }

    public function test_tenant_keys_with_path_characters_are_hashed_into_a_safe_segment(): void
    {
        $a = $this->attachAs('../../other', Files::pdf(), 'a.pdf');

        $this->assertStringStartsWith('h-', $a->path);
        $this->assertStringNotContainsString('..', $a->path);
    }

    public function test_route_rejects_non_ulid_ids(): void
    {
        $this->allowView();
        $this->actingAs($this->user(), 'api')->getJson('/api/attachments/..%2F..%2Fetc%2Fpasswd')->assertNotFound();
    }

    // --- mime spoofing --------------------------------------------------------------------------

    /** @return array<string, array{string, string}> */
    public static function spoofed(): array
    {
        return [
            'png named .pdf' => [Files::png(), 'invoice.pdf'],
            'html named .pdf' => [Files::html(), 'invoice.pdf'],
            'php named .jpg' => [Files::php(), 'photo.jpg'],
            'exe named .pdf' => [Files::exe(), 'invoice.pdf'],
            'svg named .png' => [Files::svg(), 'logo.png'],
            'html named .html' => [Files::html(), 'page.html'],
        ];
    }

    #[DataProvider('spoofed')]
    public function test_content_type_is_sniffed_and_cross_checked_with_the_extension(string $content, string $name): void
    {
        $this->expectException(AttachmentRejected::class);

        try {
            $this->attachAs('acme', $content, $name);
        } finally {
            $this->assertSame(0, Attachment::query()->count());
            $this->assertSame([], Storage::disk('local')->allFiles());
        }
    }

    public function test_denied_types_stay_denied_even_when_a_collection_lists_them(): void
    {
        config(['attachments.collections.pages.mimes' => ['text/html', 'application/vnd.microsoft.portable-executable', 'text/x-php']]);

        foreach ([[Files::html(), 'a.html'], [Files::exe(), 'a.exe'], [Files::php(), 'a.php']] as [$content, $name]) {
            try {
                $this->attachAs('acme', $content, $name, 'pages');
                $this->fail("{$name} was accepted");
            } catch (AttachmentRejected) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_svg_needs_explicit_opt_in_and_is_then_never_served_inline(): void
    {
        try {
            $this->attachAs('acme', Files::svg(), 'logo.svg');
            $this->fail('SVG accepted by default');
        } catch (AttachmentRejected) {
        }

        config(['attachments.collections.logos.allow_svg' => true]);
        $a = $this->attachAs('acme', Files::svg(), 'logo.svg', 'logos');
        $this->allowView();

        $response = $this->actingAs($this->user(), 'api')->get(app(AttachmentManager::class)->temporaryUrl($a, inline: true));

        $response->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertNull($response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    // --- size limits ----------------------------------------------------------------------------

    public function test_oversized_files_are_rejected(): void
    {
        config(['attachments.defaults.max_size' => 100]);

        $this->expectExceptionObject(new AttachmentRejected('The file is too large.'));
        $this->attachAs('acme', Files::pdf(500), 'big.pdf');
    }

    public function test_oversized_streams_stop_copying_at_the_limit(): void
    {
        config(['attachments.defaults.max_size' => 1000]);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, Files::pdf(5_000_000));
        rewind($stream);

        try {
            Post::query()->create(['title' => 'p'])->attach($stream, name: 'big.pdf');
            $this->fail('accepted');
        } catch (AttachmentRejected $e) {
            $this->assertSame('The file is too large.', $e->getMessage());
            $this->assertLessThan(5_000_000, ftell($stream), 'the stream was read to the end');
        }
    }

    public function test_image_decompression_bombs_are_rejected_by_pixel_count(): void
    {
        $this->expectExceptionObject(new AttachmentRejected('The image dimensions are too large.'));
        $this->attachAs('acme', Files::png(50_000, 50_000), 'bomb.png');
    }

    public function test_empty_files_are_rejected(): void
    {
        $this->expectException(AttachmentRejected::class);
        $this->attachAs('acme', '', 'empty.pdf');
    }

    // --- download authorization -----------------------------------------------------------------

    public function test_download_is_denied_until_the_app_defines_the_view_gate(): void
    {
        $a = $this->attachAs('acme', Files::pdf(), 'a.pdf');
        $url = app(AttachmentManager::class)->temporaryUrl($a);

        $this->actingAs($this->user('acme', 1), 'api')->get($url)->assertForbidden();

        Gate::define('attachments.view', fn ($user, Attachment $attachment) => $attachment->uploaded_by === (string) $user->id);
        $this->actingAs($this->user('acme', 2), 'api')->get($url)->assertForbidden();
    }

    public function test_a_gate_before_callback_alone_does_not_open_downloads(): void
    {
        Gate::before(fn () => true); // e.g. an app's super-admin rule
        $a = $this->attachAs('acme', Files::pdf(), 'a.pdf');

        $this->actingAs($this->user(), 'api')->get(app(AttachmentManager::class)->temporaryUrl($a))->assertForbidden();
    }

    public function test_another_tenant_gets_404_even_with_a_valid_signed_url(): void
    {
        $this->allowView();
        $a = $this->attachAs('acme', Files::pdf(), 'a.pdf');
        $url = app(AttachmentManager::class)->temporaryUrl($a);

        $this->actingAs($this->user('globex', 2), 'api')->get($url)->assertNotFound();
        $this->actingAs($this->user('globex', 2), 'api')->getJson("/api/attachments/{$a->id}")->assertNotFound();
        $this->actingAs($this->user('acme', 1), 'api')->get($url)->assertOk();
    }

    public function test_a_tenant_named_by_header_must_be_one_the_user_may_access(): void
    {
        $this->allowView();
        $a = $this->attachAs('acme', Files::pdf(), 'a.pdf');

        $this->actingAs($this->user('globex', 2), 'api')
            ->get(app(AttachmentManager::class)->temporaryUrl($a), ['X-Tenant' => 'acme'])
            ->assertForbidden();
    }

    public function test_unauthenticated_downloads_are_refused(): void
    {
        $this->allowView();
        $a = $this->attachAs('acme', Files::pdf(), 'a.pdf');

        $this->getJson(app(AttachmentManager::class)->temporaryUrl($a))->assertUnauthorized();
    }

    public function test_expired_signature_is_refused(): void
    {
        $this->allowView();
        $a = $this->attachAs('acme', Files::pdf(), 'a.pdf');
        $url = app(AttachmentManager::class)->temporaryUrl($a);

        $this->travel(301)->seconds();

        $this->actingAs($this->user(), 'api')->get($url)->assertForbidden();
    }

    public function test_tampered_signature_is_refused(): void
    {
        $this->allowView();
        $a = $this->attachAs('acme', Files::pdf(), 'a.pdf');
        $b = $this->attachAs('acme', Files::pdf(), 'b.pdf');
        $url = app(AttachmentManager::class)->temporaryUrl($a);
        $user = $this->actingAs($this->user(), 'api');

        $user->get(str_replace($a->id, $b->id, $url))->assertForbidden();               // other file
        $user->get($url.'&inline=1')->assertForbidden();                                 // added parameter
        $user->get(preg_replace('/signature=[0-9a-f]+/', 'signature='.str_repeat('0', 64), $url))->assertForbidden();
        $user->get(preg_replace('/expires=\d+/', 'expires='.(time() + 86400), $url))->assertForbidden();
        $user->get("/api/attachments/{$a->id}/download")->assertForbidden();             // unsigned
        $user->get($url)->assertOk();
    }

    // --- scanning -------------------------------------------------------------------------------

    public function test_infected_files_are_never_served(): void
    {
        Event::fake([AttachmentInfected::class]);
        $this->allowView();
        app()->instance(Scanner::class, new class implements Scanner
        {
            public function scan($stream): ?string
            {
                return str_contains((string) stream_get_contents($stream), 'EICAR') ? 'Eicar-Test-Signature' : null;
            }
        });

        $a = $this->attachAs('acme', Files::pdf()."EICAR\n", 'bad.pdf'); // sync queue: scanned at once

        $this->assertSame(Attachment::STATUS_INFECTED, $a->fresh()?->status);
        Event::assertDispatched(AttachmentInfected::class, fn ($e) => $e->signature === 'Eicar-Test-Signature');
        $this->actingAs($this->user(), 'api')->get(app(AttachmentManager::class)->temporaryUrl($a))->assertStatus(423);
        $this->expectException(\ElgiborSolution\Attachments\Exceptions\AttachmentNotAvailable::class);
        $a->fresh()?->readStream();
    }

    public function test_downloads_wait_for_the_scan(): void
    {
        $this->allowView();
        app()->instance(Scanner::class, new class implements Scanner
        {
            public function scan($stream): ?string
            {
                return null;
            }
        });
        \Illuminate\Support\Facades\Queue::fake();

        $a = $this->attachAs('acme', Files::pdf(), 'a.pdf');

        $this->assertSame(Attachment::STATUS_PENDING, $a->status);
        $this->actingAs($this->user(), 'api')->get(app(AttachmentManager::class)->temporaryUrl($a))->assertStatus(423);
        \Illuminate\Support\Facades\Queue::assertPushed(\ElgiborSolution\Attachments\Jobs\ScanAttachment::class);
    }

    // --- storage --------------------------------------------------------------------------------

    public function test_public_disks_are_refused(): void
    {
        config(['attachments.disk' => 'public', 'filesystems.disks.public' => ['driver' => 'local', 'root' => '/tmp', 'visibility' => 'public']]);
        $this->expectException(\LogicException::class);
        Post::query()->create(['title' => 'p'])->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()));
    }

    public function test_disks_with_public_visibility_are_refused_at_boot(): void
    {
        config(['filesystems.disks.cdn' => ['driver' => 'local', 'root' => '/tmp', 'visibility' => 'public']]);
        $this->assertSame("attachments.disk 'cdn' has public visibility; use a private disk.", AttachmentManager::publicDiskProblem('cdn'));
        $this->assertNull(AttachmentManager::publicDiskProblem('local'));

        config(['attachments.disk' => 'public']);
        (new \ReflectionProperty($this->app, 'isRunningInConsole'))->setValue($this->app, false); // as on HTTP
        $this->expectException(\ElgiborSolution\Support\Exceptions\LegacyConfigException::class);
        (new \ElgiborSolution\Attachments\AttachmentsServiceProvider(app()))->boot();
    }
}
