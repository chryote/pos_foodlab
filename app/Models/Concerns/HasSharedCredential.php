<?php

namespace App\Models\Concerns;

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
            }
        });
    }

    /**
     * Generate (or rotate) a shared password for this record and return the plaintext once.
     */
    public function rotateSharedCredential(string $defaultUsername): string
    {
        $username = filled($this->shared_username)
            ? trim((string) $this->shared_username)
            : $defaultUsername;

        $password = (string) random_int(100000, 999999);

        $this->forceFill([
            'shared_username' => $username,
            'shared_password' => $password,
        ])->save();

        return $password;
    }
}
