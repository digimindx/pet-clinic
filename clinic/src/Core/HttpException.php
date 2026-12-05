<?php
declare(strict_types=1);

namespace Clinic\Core;

use RuntimeException;

/** Thrown anywhere to stop with an HTTP status. ErrorHandler turns it into a friendly page. */
final class HttpException extends RuntimeException
{
    /** @param array<string,string> $headers */
    public function __construct(public readonly int $status, string $message = '', public readonly array $headers = [])
    {
        parent::__construct($message !== '' ? $message : 'HTTP ' . $status, $status);
    }
}
