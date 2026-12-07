<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

/**
 * @author  Rajeev Gupta
 *
 * @purpose The only exception whose code picks the response status and whose message the user sees; any other exception answers 500.
 */
final class ApiException extends Exception
{
    /** @param array<string, string|int> $headers sent with the response, e.g. Retry-After */
    public function __construct(string $message, int $status, public readonly array $headers = [])
    {
        parent::__construct($message, $status);
    }
}
