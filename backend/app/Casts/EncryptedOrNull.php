<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Same storage format as the built-in `encrypted` cast, but a value written
 * under another APP_KEY reads as null instead of failing the whole request.
 * Saving a blank over such a value keeps the stored text, so it can still be
 * recovered with the original key.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class EncryptedOrNull implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            Log::warning('Unreadable encrypted value (APP_KEY mismatch).', [
                'table' => $model->getTable(),
                'column' => $key,
                'id' => $model->getKey(),
            ]);

            return null;
        }
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value !== null && $value !== '') {
            return Crypt::encryptString((string) $value);
        }

        $stored = $attributes[$key] ?? null;
        if ($stored !== null) {
            try {
                Crypt::decryptString($stored);
            } catch (DecryptException) {
                return $stored;
            }
        }

        return $value === null ? null : Crypt::encryptString('');
    }
}
