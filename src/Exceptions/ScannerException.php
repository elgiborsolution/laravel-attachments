<?php

namespace ElgiborSolution\Attachments\Exceptions;

use RuntimeException;

/** The scanner could not give a verdict (connection, timeout, size limit). The scan job retries. */
class ScannerException extends RuntimeException {}
