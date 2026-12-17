<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('pos:set-password {user : User ID or username} {password? : Password baru (kosongkan untuk digenerate acak)}')]
#[Description('Set/rotasi password user — dipakai untuk mengganti password default seed sebelum sistem dipakai di luar localhost.')]
class SetUserPassword extends Command
{
    public function handle(): int
    {
        $identifier = $this->argument('user');
        $user = is_numeric($identifier)
            ? User::find($identifier)
            : User::where('username', $identifier)->first();

        if (! $user) {
            $this->error("User \"{$identifier}\" tidak ditemukan.");

            return self::FAILURE;
        }

        $password = $this->argument('password') ?? Str::password(12);

        $user->update(['password' => $password]);

        $this->info("Password \"{$user->name}\" ({$user->username}) berhasil diganti:");
        $this->line($password);

        return self::SUCCESS;
    }
}
