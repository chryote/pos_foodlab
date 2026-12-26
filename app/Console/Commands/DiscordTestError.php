<?php

namespace App\Console\Commands;

use App\Services\DiscordErrorReporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Mengirim notifikasi uji ke Discord Error Webhook untuk verifikasi pasca-deploy.
 */
#[Signature('discord:test-error')]
#[Description('Kirim simulasi error ke Discord Webhook untuk memastikan konfigurasi notifikasi aktif')]
class DiscordTestError extends Command
{
    public function handle(DiscordErrorReporter $reporter): int
    {
        $webhookUrl = config('services.discord.error_webhook_url');
        if (! is_string($webhookUrl) || trim($webhookUrl) === '') {
            $this->error('DISCORD_ERROR_WEBHOOK_URL belum diisi atau tidak valid.');

            return self::FAILURE;
        }

        $exception = new RuntimeException(
            sprintf('Uji notifikasi error dari %s (%s)', (string) config('app.name'), (string) app()->environment()),
        );

        $sent = $reporter->report($exception, force: true);

        if (! $sent) {
            $this->error('Gagal mengirim uji notifikasi ke Discord Webhook (periksa URL atau konektivitas keluar server).');

            return self::FAILURE;
        }

        $this->info('Notifikasi uji berhasil dikirim ke Discord.');

        return self::SUCCESS;
    }
}
