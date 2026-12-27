<?php

namespace ElgiborSolution\Attachments\Scanning;

/** No scanning: every file is clean. The default; files are stored as `clean` without a scan job. */
class NullScanner implements Scanner
{
    public function scan($stream): ?string
    {
        return null;
    }
}
