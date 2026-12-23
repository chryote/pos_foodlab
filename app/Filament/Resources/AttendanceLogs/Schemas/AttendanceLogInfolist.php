<?php

namespace App\Filament\Resources\AttendanceLogs\Schemas;

use App\Models\AttendanceLog;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Schema;

class AttendanceLogInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('user.name')->label('Nama'),
            TextEntry::make('lokasi')
                ->label('Outlet / Unit')
                ->state(fn (AttendanceLog $record) => $record->outlet?->name ?? $record->company?->name ?? '—'),
            TextEntry::make('verified_at')->label('Waktu Check-In')->dateTime('d M Y H:i'),
            TextEntry::make('checked_out_at')->label('Waktu Check-Out')->dateTime('d M Y H:i')->placeholder('Belum check-out'),
            TextEntry::make('verification_status')
                ->label('Status Pemeriksaan')
                ->badge()
                ->formatStateUsing(fn (string $state) => AttendanceLog::STATUS_LABELS[$state] ?? $state)
                ->color(fn (string $state) => AttendanceLog::STATUS_COLORS[$state] ?? 'gray'),
            TextEntry::make('verifier.name')->label('Diperiksa Oleh')->placeholder('Belum diperiksa'),
            TextEntry::make('reviewed_at')->label('Waktu Pemeriksaan')->dateTime('d M Y H:i')->placeholder('—'),
            TextEntry::make('review_note')
                ->label('Catatan Pemeriksaan')
                ->columnSpanFull()
                ->visible(fn (AttendanceLog $record) => filled($record->review_note)),
            ViewEntry::make('photo_comparison')
                ->label('Perbandingan Foto')
                ->view('filament.infolists.attendance-photo-comparison')
                ->columnSpanFull(),
        ])->columns(2);
    }
}
