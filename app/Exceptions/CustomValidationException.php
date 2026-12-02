<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * @author  Rajeev Prakash
 * @purpose Throw field-keyed 422 errors from anywhere: throw new CustomValidationException(['email' => 'Already taken.']).
 */
final class CustomValidationException extends ValidationException
{
    /** @param array<string, string|string[]> $messages */
    public function __construct(array $messages)
    {
        parent::__construct(ValidationException::withMessages($messages)->validator);
    }
}
