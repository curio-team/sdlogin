<?php

namespace App\Auditing;

use OwenIt\Auditing\Contracts\AttributeRedactor;

/**
 * Replaces a secret value (such as a password hash) entirely with a fixed marker, so audits still show that the
 * attribute changed without revealing any part of the value. The package's Left/RightRedactor are not suitable for
 * this, since they keep part of the original string (for bcrypt: the salt or part of the hash).
 */
class SecretRedactor implements AttributeRedactor
{
    public const REDACTED = '[verborgen]';

    public static function redact($value): string
    {
        return self::REDACTED;
    }
}
