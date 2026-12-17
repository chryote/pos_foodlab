<?php

namespace App\Filament\Pages;

use App\Services\Dsh\TaskInboxService;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/** Halaman "Tugas Saya" — rincian isi lonceng (tujuan tautan "Lihat semua tugas"). */
class MyTasks extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBell;

    protected static ?string $navigationLabel = 'Tugas Saya';

    protected static ?string $title = 'Tugas Saya';

    protected static ?string $slug = 'tugas-saya';

    protected string $view = 'filament.pages.my-tasks';

    // Diakses dari lonceng, tidak perlu menu sendiri di sidebar.
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function getInbox(): array
    {
        return app(TaskInboxService::class)->forUser(Auth::user());
    }

    public function markRead(string $key): void
    {
        app(TaskInboxService::class)->markRead(Auth::user(), $key);
    }

    public function markAllRead(): void
    {
        app(TaskInboxService::class)->markAllRead(Auth::user());
    }
}
