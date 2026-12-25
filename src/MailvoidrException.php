<?php

declare(strict_types=1);

namespace Mailvoidr;

/** Thrown when Mailvoidr rejects a request or cannot be reached. */
final class MailvoidrException extends \RuntimeException
{
    /**
     * @param  int  $status  HTTP status, or 0 when there was no response.
     * @param  array<string, list<string>>  $errors  Validation messages per field.
     * @param  mixed  $body  The decoded response body.
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly array $errors = [],
        public readonly mixed $body = null,
    ) {
        parent::__construct($message, $status);
    }
}
