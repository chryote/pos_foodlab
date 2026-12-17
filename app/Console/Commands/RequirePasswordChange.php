<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('users:require-password-change {username?* : Username yang diwajibkan ganti password} {--all : Semua pengguna aktif yang punya akses panel} {--clear : Cabut kewajiban (bukan memberlakukan)}')]
#[Description('Tandai pengguna wajib mengganti password saat masuk panel berikutnya (dipakai saat go-live agar password awal tidak terus dipakai).')]
class RequirePasswordChange extends Command
{
    public function handle(): int
    {
        $value = ! $this->option('clear');

        $query = User::query();

        if ($this->option('all')) {
            $query->whereHas('companyRoles', fn ($q) => $q->where('is_active', true));
        } elseif ($usernames = $this->argument('username')) {
            $query->whereIn('username', $usernames);
        } else {
            $this->error('Sebutkan username atau pakai --all.');

            return self::FAILURE;
        }

        $count = $query->update(['must_change_password' => $value]);

        $this->info($count.' pengguna '.($value ? 'wajib' : 'tidak lagi wajib').' mengganti password.');

        return self::SUCCESS;
    }
}
