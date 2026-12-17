<?php

namespace App\Livewire;

use App\Services\Dsh\TaskInboxService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/** Lonceng tugas di topbar; polling 30 detik (konsisten dengan dasbor, bukan WebSocket). */
class TaskBell extends Component
{
    /** Tandai satu tugas/peringatan sudah dibaca (tetap tampil sampai tugasnya selesai). */
    public function markRead(string $key): void
    {
        if ($user = Auth::user()) {
            app(TaskInboxService::class)->markRead($user, $key);
        }
    }

    public function markAllRead(): void
    {
        if ($user = Auth::user()) {
            app(TaskInboxService::class)->markAllRead($user);
        }
    }

    public function render(): View
    {
        $user = Auth::user();

        return view('filament.livewire.task-bell', $user
            ? app(TaskInboxService::class)->forUser($user)
            : ['tasks' => [], 'alerts' => [], 'total' => 0, 'overdue' => 0, 'unread' => 0, 'unread_overdue' => 0]);
    }
}
