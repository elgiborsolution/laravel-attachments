<?php

namespace ElgiborSolution\Attachments\Tests;

use ElgiborSolution\Attachments\Events\AttachmentInfected;
use ElgiborSolution\Attachments\Events\AttachmentScanned;
use ElgiborSolution\Attachments\Exceptions\ScannerException;
use ElgiborSolution\Attachments\Jobs\ScanAttachment;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Scanning\ClamAvScanner;
use ElgiborSolution\Attachments\Scanning\NullScanner;
use ElgiborSolution\Attachments\Scanning\Scanner;
use ElgiborSolution\Attachments\Tests\Fixtures\Files;
use ElgiborSolution\Attachments\Tests\Fixtures\Post;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

class ScanTest extends TestCase
{
    /** @var resource|null */
    private static $clamd = null;

    private static int $port = 0;

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$clamd)) {
            proc_terminate(self::$clamd);
        }
    }

    private function clamd(): string
    {
        if (self::$clamd === null) {
            self::$port = random_int(20000, 60000);
            self::$clamd = proc_open([PHP_BINARY, __DIR__.'/Fixtures/fake-clamd.php', (string) self::$port, (string) 1048576], [], $pipes);
            for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', self::$port); $i++) {
                usleep(100_000);
            }
        }

        return 'tcp://127.0.0.1:'.self::$port;
    }

    /** @return resource */
    private function stream(string $content)
    {
        $s = fopen('php://temp', 'w+b');
        fwrite($s, $content);
        rewind($s);

        return $s;
    }

    public function test_clamav_instream_protocol(): void
    {
        $scanner = new ClamAvScanner($this->clamd(), 5, chunkSize: 7); // many small chunks

        $this->assertNull($scanner->scan($this->stream(Files::pdf())));
        $this->assertSame('Eicar-Signature', $scanner->scan($this->stream(Files::pdf().'EICAR')));
    }

    public function test_clamav_size_limit_reply_is_an_error(): void
    {
        try {
            (new ClamAvScanner($this->clamd(), 5))->scan($this->stream(Files::pdf(2 * 1048576)));
            $this->fail('no error');
        } catch (ScannerException $e) {
            // the reply is read when it arrives before the reset; never a clean verdict either way
            $this->assertMatchesRegularExpression('/size limit exceeded|closed the connection/', $e->getMessage());
        }
    }

    /** Real clamd (CLAMAV_SOCKET=tcp://host:3310, e.g. the clamav/clamav image): verdicts and replies parse. */
    public function test_real_clamd(): void
    {
        $socket = getenv('CLAMAV_SOCKET');
        if (! is_string($socket) || $socket === '') {
            $this->markTestSkipped('CLAMAV_SOCKET not set');
        }
        $scanner = new ClamAvScanner($socket, 30);
        $eicar = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

        $this->assertNull($scanner->scan($this->stream(Files::pdf())));
        $this->assertStringContainsStringIgnoringCase('eicar', (string) $scanner->scan($this->stream($eicar)));
        $limit = (int) (getenv('CLAMAV_STREAM_MAX') ?: 0);
        if ($limit > 0) {
            try {
                $scanner->scan($this->stream(str_repeat('A', $limit + 1048576)));
                $this->fail('over StreamMaxLength accepted');
            } catch (ScannerException $e) {
                $this->assertStringContainsString('size limit exceeded', $e->getMessage());
            }
        }
    }

    public function test_clamav_unreachable_is_an_error_not_a_verdict(): void
    {
        $this->expectException(ScannerException::class);
        (new ClamAvScanner('tcp://127.0.0.1:1', 1))->scan($this->stream('x'));
    }

    public function test_config_selects_the_scanner(): void
    {
        $this->assertInstanceOf(NullScanner::class, app(Scanner::class));
        config(['attachments.scanner' => 'clamav']);
        $this->assertInstanceOf(ClamAvScanner::class, app(Scanner::class));
    }

    public function test_end_to_end_with_clamav_on_the_queue(): void
    {
        Event::fake([AttachmentScanned::class, AttachmentInfected::class]);
        config(['attachments.scanner' => 'clamav', 'attachments.clamav.socket' => $this->clamd()]);
        $post = Post::query()->create(['title' => 'p']);

        $clean = $post->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()));
        $bad = $post->attach(UploadedFile::fake()->createWithContent('b.pdf', Files::pdf().'EICAR'));

        $this->assertSame(Attachment::STATUS_CLEAN, $clean->fresh()?->status);
        $this->assertSame(Attachment::STATUS_INFECTED, $bad->fresh()?->status);
        Event::assertDispatched(AttachmentScanned::class);
        Event::assertDispatched(AttachmentInfected::class);
    }

    public function test_rescan_command_queues_scans(): void
    {
        $post = Post::query()->create(['title' => 'p']);
        $post->attach(UploadedFile::fake()->createWithContent('a.pdf', Files::pdf()));

        $this->artisan('attachments:rescan')->assertFailed(); // no scanner configured

        config(['attachments.scanner' => 'clamav']);
        Queue::fake();
        $this->artisan('attachments:rescan', ['--status' => 'all'])->expectsOutput('Queued 1 scan(s).')->assertSuccessful();
        Queue::assertPushed(ScanAttachment::class, 1);
        $this->artisan('attachments:rescan', ['--status' => 'bogus'])->assertFailed();
    }
}
