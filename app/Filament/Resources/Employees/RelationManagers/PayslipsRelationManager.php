<?php

namespace App\Filament\Resources\Employees\RelationManagers;

use App\Filament\Support\Idr;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Read-only (2026-09-22) — slip gaji dibuat lewat aksi "Generate Slip Gaji"
 * di modul Penggajian (Fase 3), bukan dari sini. Panel ini murni riwayat.
 */
class PayslipsRelationManager extends RelationManager
{
    protected static string $relationship = 'payslips';

    protected static ?string $title = 'Riwayat Slip Gaji';

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->columns([
                TextColumn::make('payrollPeriod.period_month')
                    ->label('Periode')
                    ->date('M Y')
                    ->sortable(),
                TextColumn::make('payrollPeriod.status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => \App\Models\PayrollPeriod::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => \App\Models\PayrollPeriod::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('total_shift_hadir')
                    ->label('Hari Hadir'),
                TextColumn::make('total_gaji')
                    ->label('Total Diterima')
                    ->formatStateUsing(fn ($state) => Idr::format($state)),
            ])
            ->headerActions([])
            ->recordActions([
                \App\Filament\Support\DocumentActions::print('cetakPdf', 'payslip', 'Cetak')->color('gray'),
                \Filament\Actions\Action::make('unduhPdf')
                    ->label('Unduh PDF')
                    ->icon(\Filament\Support\Icons\Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->action(fn ($record) => app(\App\Services\Pdf\DocumentPdf::class)->payslip($record)),
            ])
            ->toolbarActions([]);
    }
}
