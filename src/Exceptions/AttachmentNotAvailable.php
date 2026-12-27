<?php

namespace ElgiborSolution\Attachments\Exceptions;

use ElgiborSolution\Support\Contracts\ApiException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** The file is not downloadable: scan pending, infected, or upload not completed. */
class AttachmentNotAvailable extends HttpException implements ApiException
{
    public function __construct(string $message = 'Attachment is not available.')
    {
        parent::__construct(423, $message);
    }

    public function status(): int
    {
        return 423;
    }

    public function errorCode(): string
    {
        return 'ATTACHMENT_NOT_AVAILABLE';
    }
}
