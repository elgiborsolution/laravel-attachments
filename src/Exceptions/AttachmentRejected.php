<?php

namespace ElgiborSolution\Attachments\Exceptions;

use ElgiborSolution\Support\Contracts\ApiException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** The file failed validation (type, size, count, dimensions). The message is safe to show. */
class AttachmentRejected extends HttpException implements ApiException
{
    public function __construct(string $message)
    {
        parent::__construct(422, $message);
    }

    public function status(): int
    {
        return 422;
    }

    public function errorCode(): string
    {
        return 'ATTACHMENT_REJECTED';
    }
}
