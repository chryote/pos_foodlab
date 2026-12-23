<?php

namespace App\Filament\Resources\CashHandovers\Schemas;

use App\Filament\Support\Idr;
use App\Support\QcPhotos;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class CashHandoverInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('outlet.name')->label('Outlet'),
                TextEntry::make('spv.name')->label('SPV Regional')->visible(fn ($record) => $record->spv_id !== null),
                TextEntry::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => ['diambil' => 'Diambil', 'disetor' => 'Disetor', 'lunas' => 'Lunas'][$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'lunas' => 'success',
                        'disetor' => 'warning',
                        default => 'gray',
                    }),
                TextEntry::make('expected_amount')->label('Menurut sistem')->placeholder('—')
                    ->formatStateUsing(fn ($state) => Idr::format($state))
                    ->helperText('Kas fisik dikurangi modal yang ditinggal di outlet, dijumlahkan dari shift yang diambil.'),
                TextEntry::make('total_kas_fisik')->label('Jumlah diambil')->formatStateUsing(fn ($state) => Idr::format($state))->weight('bold'),
                TextEntry::make('taken_note')->label('Catatan SPV (bila berbeda dari sistem)')->placeholder('—')->columnSpanFull()
                    ->visible(fn ($record) => filled($record->taken_note)),
                TextEntry::make('received_amount')->label('Jumlah diterima')->placeholder('Belum dikonfirmasi')
                    ->formatStateUsing(fn ($state) => Idr::format($state))
                    ->weight('bold'),
                TextEntry::make('selisih')->label('Selisih')
                    ->state(fn ($record) => $record->variance())
                    ->formatStateUsing(fn ($state) => $state == 0 ? 'Sesuai' : Idr::format($state).($state < 0 ? ' (kurang)' : ' (lebih)'))
                    ->color(fn ($state) => $state == 0 ? 'success' : 'danger')
                    ->visible(fn ($record) => $record->received_amount !== null),
                TextEntry::make('variance_note')->label('Catatan Admin Pusat')->columnSpanFull()
                    ->visible(fn ($record) => filled($record->variance_note)),
                TextEntry::make('taken_at')->label('Diambil')->dateTime('d M Y H:i')->placeholder('—'),
                TextEntry::make('deposited_at')->label('Disetor')->dateTime('d M Y H:i')->placeholder('—'),
                TextEntry::make('confirmedBy.name')->label('Dikonfirmasi Oleh')->placeholder('—'),
                TextEntry::make('confirmed_at')->label('Dikonfirmasi Pada')->dateTime('d M Y H:i')->placeholder('—'),
                ImageEntry::make('proof_path')->label('Bukti setor')
                    ->disk(QcPhotos::DISK)
                    ->visibility('private')
                    ->imageHeight(160)
                    ->columnSpanFull()
                    ->visible(fn ($record) => filled($record->proof_path)),
                RepeatableEntry::make('shifts_rincian')
                    ->label('Rincian shift yang diambil')
                    ->columnSpanFull()
                    ->state(fn ($record) => $record->shifts()->orderBy('closed_at')->get()->map(fn ($s) => [
                        'tutup' => $s->closed_at?->format('d M Y H:i') ?? '—',
                        'modal' => Idr::format($s->modal_awal),
                        'modal_berikutnya' => Idr::format($s->retainedModal()),
                        'fisik' => Idr::format($s->kas_fisik),
                        'setoran' => Idr::format($s->setoranAmount()),
                        'selisih' => $s->selisih === null ? '—' : ((float) $s->selisih == 0 ? 'Sesuai' : Idr::format($s->selisih)),
                    ])->all())
                    ->schema([
                        TextEntry::make('tutup')->label('Shift ditutup'),
                        TextEntry::make('modal')->label('Modal awal'),
                        TextEntry::make('modal_berikutnya')->label('Modal ditinggal'),
                        TextEntry::make('fisik')->label('Kas fisik'),
                        TextEntry::make('setoran')->label('Setoran'),
                        TextEntry::make('selisih')->label('Selisih kas shift'),
                    ])
                    ->columns(6),
            ]);
    }
}
