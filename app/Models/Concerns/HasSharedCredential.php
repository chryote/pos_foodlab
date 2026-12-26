<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Shared login credential support for Outlet and Company models.
 */
trait HasSharedCredential
{
    protected static function bootHasSharedCredential(): void
    {
        static::saving(function (self $model): void {
            if (blank($model->shared_username)) {
                $model->shared_username = null;
                $model->shared_password = null;
                $model->shared_password_encrypted = null;
            }
        });
    }

    protected function sharedPassword(): Attribute
    {
        return Attribute::make(
            set: function (?string $value): array {
                if (blank($value)) {
                    return [
                        'shared_password' => null,
                        'shared_password_encrypted' => null,
                    ];
                }

                if (Hash::info($value)['algo'] !== null) {
                    return ['shared_password' => $value];
                }

                return [
                    'shared_password' => Hash::make($value),
                    'shared_password_encrypted' => Crypt::encryptString($value),
                ];
            },
        );
    }

    public function getSharedPasswordPlainAttribute(): ?string
    {
        if (blank($this->shared_password_encrypted)) {
            return null;
        }

        try {
            return Crypt::decryptString($this->shared_password_encrypted);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Generate (or rotate) a shared password for this record and return the plaintext once.
     */
    public function rotateSharedCredential(string $defaultUsername): string
    {
        $username = filled($this->shared_username)
            ? trim((string) $this->shared_username)
            : $defaultUsername;

        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $password = '';

        for ($i = 0; $i < 10; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        $password .= '#'.random_int(10, 99);

        $this->forceFill([
            'shared_username' => $username,
            'shared_password' => $password,
        ])->save();

        return $password;
    }
}
