<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * An array kept encrypted in a JSON column: the encrypted text is stored as one JSON string, so the column's own check
 * (valid JSON) still holds. A row saved before this was plain JSON and still reads.
 *
 * @implements CastsAttributes<array<mixed>|null, mixed>
 */
class EncryptedJson implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $stored = $value === null ? null : json_decode((string) $value, true);
        $plain = is_string($stored) ? json_decode(Crypt::decryptString($stored), true) : $stored;

        return is_array($plain) ? $plain : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : self::encrypt((string) json_encode($value));
    }

    /** @param string $json the plain JSON text */
    public static function encrypt(string $json): string
    {
        return (string) json_encode(Crypt::encryptString($json));
    }
}
