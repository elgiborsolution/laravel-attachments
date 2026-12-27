<?php

namespace ElgiborSolution\Attachments\Scanning;

interface Scanner
{
    /**
     * Scan a readable stream (read in chunks, never whole).
     *
     * @param  resource  $stream
     * @return string|null the malware signature found, or null when clean
     *
     * @throws \ElgiborSolution\Attachments\Exceptions\ScannerException when no verdict could be reached
     */
    public function scan($stream): ?string;
}
