<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * Same storage as Laravel's `encrypted:array` (the JSON encrypted with the application key), but a value that cannot be
 * decrypted any more (the APP_KEY changed, a database restored onto another install) reads as an empty array instead of
 * a 500 on every page that touches the row. The stored value is left as it is until someone saves new secrets, the
 * problem is reported once per row, and TolerantEncryptedArray::unreadable() lets a page ask for the secrets again.
 */
class TolerantEncryptedArray implements CastsAttributes
{
    /** @var array<string,true> rows already reported in this process */
    private static array $reported = [];

    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            $decoded = json_decode(Crypt::decryptString((string) $value), true);
        } catch (DecryptException) {
            $row = $model->getTable().':'.$model->getKey().':'.$key;
            if (! isset(self::$reported[$row])) {
                self::$reported[$row] = true;
                report(new RuntimeException('The stored '.$key.' of '.$model->getTable().' row '.$model->getKey().' cannot be decrypted with the current application key; they are treated as empty until they are entered again.'));
            }

            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return Crypt::encryptString(json_encode($value, JSON_THROW_ON_ERROR));
    }

    /** Whether the stored value exists but cannot be decrypted with the current key. */
    public static function unreadable(Model $model, string $key = 'secrets'): bool
    {
        $raw = $model->getRawOriginal($key);
        if ($raw === null || $raw === '') {
            return false;
        }
        try {
            Crypt::decryptString((string) $raw);

            return false;
        } catch (DecryptException) {
            return true;
        }
    }
}
