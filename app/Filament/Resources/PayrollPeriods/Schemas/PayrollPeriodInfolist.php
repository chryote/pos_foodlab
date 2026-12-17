<?php

namespace App\Filament\Resources\PayrollPeriods\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class PayrollPeriodInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('company.name')->label('PT'),
                TextEntry::make('period_month')->label('Periode')->date('F Y'),
                TextEntry::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => \App\Models\PayrollPeriod::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => \App\Models\PayrollPeriod::STATUS_COLORS[$state] ?? 'gray'),
                TextEntry::make('paid_on')->label('Tanggal dibayar')->date('d M Y')->placeholder('Belum dibayar'),
                TextEntry::make('payment_note')->label('Catatan pembayaran')->placeholder('—'),
                TextEntry::make('generated_at')->label('Terakhir Digenerate')->dateTime('d M Y H:i'),
            ]);
    }
}
