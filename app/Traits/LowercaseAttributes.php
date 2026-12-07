<?php

declare(strict_types=1);

namespace App\Traits;

/**
 * @author  Rajeev Prakash
 * @purpose Columns listed in the model's $lowercase (email, username …) are trimmed and lowercased on every set; the DB CHECK rejects anything else.
 */
trait LowercaseAttributes
{
    /** Same normalising for lookups: Model::lower($request->email). */
    public static function lower(?string $value): ?string
    {
        return $value === null ? null : mb_strtolower(trim($value));
    }

    public function setAttribute($key, $value)
    {
        if (is_string($value) && in_array($key, $this->lowercase, true)) {
            $value = self::lower($value);
        }

        return parent::setAttribute($key, $value);
    }
}
