<?php

namespace ElgiborSolution\Attachments\Scanning;

use ElgiborSolution\Attachments\Exceptions\ScannerException;

/**
 * clamd INSTREAM over a unix socket or TCP (config attachments.clamav.socket).
 * The file is sent in length-prefixed chunks; clamd answers "stream: OK" or "stream: <name> FOUND".
 */
class ClamAvScanner implements Scanner
{
    public function __construct(
        private string $socket,
        private int $timeout = 30,
        private int $chunkSize = 8192,
    ) {}

    public function scan($stream): ?string
    {
        $connection = @stream_socket_client($this->socket, $errno, $error, $this->timeout);
        if ($connection === false) {
            throw new ScannerException("clamd unreachable: {$error} ({$errno})");
        }

        try {
            stream_set_timeout($connection, $this->timeout);
            try {
                $this->write($connection, "zINSTREAM\0");
                while (! feof($stream)) {
                    $chunk = fread($stream, max(1, $this->chunkSize));
                    if ($chunk === false) {
                        throw new ScannerException('Could not read the file to scan.');
                    }
                    if ($chunk !== '') {
                        $this->write($connection, pack('N', strlen($chunk)).$chunk);
                    }
                }
                $this->write($connection, pack('N', 0));
            } catch (ScannerException $e) {
                // clamd stops reading past StreamMaxLength and replies "INSTREAM size limit exceeded. ERROR"
                $early = @stream_get_contents($connection, 4096);
                throw new ScannerException(is_string($early) && trim($early, "\0\r\n ") !== '' ? 'clamd error: '.substr(trim($early, "\0\r\n "), 0, 200) : $e->getMessage());
            }

            $reply = stream_get_contents($connection, 4096);
            if ($reply === false || stream_get_meta_data($connection)['timed_out']) {
                throw new ScannerException('clamd timed out.');
            }
        } finally {
            fclose($connection);
        }

        $reply = trim($reply, "\0\r\n ");
        if (str_ends_with($reply, ' OK')) {
            return null;
        }
        if (preg_match('/^stream: (.+) FOUND$/', $reply, $m) === 1) {
            return $m[1];
        }

        throw new ScannerException('clamd error: '.substr($reply, 0, 200));
    }

    /** @param  resource  $connection */
    private function write($connection, string $data): void
    {
        $length = strlen($data);
        for ($written = 0; $written < $length; $written += $n) {
            $n = @fwrite($connection, substr($data, $written));
            if ($n === false || $n === 0) {
                // clamd closes the socket early when the stream exceeds StreamMaxLength
                throw new ScannerException('clamd closed the connection (stream size limit?).');
            }
        }
    }
}
