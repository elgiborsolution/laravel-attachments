<?php

namespace ElgiborSolution\Attachments\Tests\Performance;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Tests\Fixtures\Files;
use ElgiborSolution\Attachments\Tests\Fixtures\Post;
use ElgiborSolution\Attachments\Tests\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Group;

/** composer bench: upload throughput (10 MB) and download time-to-first-byte. Numbers go to the README. */
#[Group('performance')]
class BenchmarkTest extends TestCase
{
    private const MB = 1048576;

    public function test_upload_throughput_10mb(): void
    {
        $path = Files::temp(Files::pdf(10 * self::MB));
        $post = Post::query()->create(['title' => 'p']);
        $post->attach(UploadedFile::fake()->createWithContent('warm.pdf', Files::pdf())); // warm up
        gc_collect_cycles();
        $baseline = memory_get_usage();
        memory_reset_peak_usage();

        $times = [];
        for ($i = 0; $i < 10; $i++) {
            $t = hrtime(true);
            $post->attach(new UploadedFile($path, 'big.pdf', null, null, true));
            $times[] = (hrtime(true) - $t) / 1e6;
        }
        $peak = (memory_get_peak_usage() - $baseline) / self::MB;
        @unlink($path);

        $p50 = $this->percentile($times, 50);
        $this->report(sprintf('upload 10 MB (sniff + sha256 + write, local disk): p50 %.1f ms, p95 %.1f ms, %.0f MB/s, peak memory +%.1f MB',
            $p50, $this->percentile($times, 95), 10 / ($p50 / 1000), $peak));
        $this->assertLessThan(5, $peak, 'upload must stream, not load the file');
    }

    public function test_download_time_to_first_byte(): void
    {
        Gate::define('attachments.view', fn () => true);
        $user = $this->user('acme');
        $a = app(\ElgiborSolution\Support\Tenancy\TenantResolver::class)->runAs('acme', fn () => Post::query()->create(['title' => 'p'])
            ->attach(new UploadedFile(Files::temp(Files::pdf(10 * self::MB)), 'big.pdf', null, null, true)));
        $manager = app(AttachmentManager::class);
        $this->actingAs($user, 'api');

        $stream = [];
        for ($i = 0; $i < 200; $i++) {
            $url = $manager->temporaryUrl($a);
            $t = hrtime(true);
            $first = null;
            $response = $this->get($url)->baseResponse;
            ob_start(function (string $buffer) use (&$first) {
                $first ??= hrtime(true);

                return '';
            }, 1);
            $response->sendContent();
            ob_end_clean();
            $stream[] = ((int) $first - $t) / 1e6;
        }

        config(['filesystems.disks.s3' => [
            'driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'ap-southeast-1', 'bucket' => 'b',
            'endpoint' => 'https://s3.example.test', 'use_path_style_endpoint' => true,
        ]]);
        Attachment::query()->whereKey($a->id)->update(['disk' => 's3']);
        $redirect = [];
        for ($i = 0; $i < 200; $i++) {
            $url = $manager->temporaryUrl($a);
            $t = hrtime(true);
            $this->get($url)->assertRedirect();
            $redirect[] = (hrtime(true) - $t) / 1e6;
        }

        $this->report(sprintf('download TTFB, 10 MB file, local stream: p50 %.2f ms, p95 %.2f ms', $this->percentile($stream, 50), $this->percentile($stream, 95)));
        $this->report(sprintf('download TTFB, S3 redirect (302 to presigned URL): p50 %.2f ms, p95 %.2f ms', $this->percentile($redirect, 50), $this->percentile($redirect, 95)));
        $this->assertNotEmpty($stream);
    }

    /** @param  list<float>  $values */
    private function percentile(array $values, int $p): float
    {
        sort($values);

        return $values[(int) max(0, ceil($p / 100 * count($values)) - 1)];
    }

    private function report(string $line): void
    {
        fwrite(STDERR, PHP_EOL.'[bench] '.$line);
    }
}
