<?php

namespace App\Filament\Resources\Companies\Tables;

use App\Filament\Resources\Companies\Schemas\CompanyForm;
use App\Filament\Support\SharedCredentialSupport;
use App\Models\Company;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class CompaniesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->columns([
                TextColumn::make('code')->label('Kode')->searchable()->sortable()->fontFamily('mono'),
                TextColumn::make('name')->label('Nama Perusahaan')->searchable()->sortable(),
                TextColumn::make('type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => CompanyForm::TYPES[$state] ?? $state)
                    ->sortable(),
                TextColumn::make('outlets_count')->label('Outlet')->alignCenter(),
                TextColumn::make('employees_count')->label('Pegawai')->alignCenter(),
                TextColumn::make('shared_username')->label('Username Bersama')->fontFamily('mono')->placeholder('—')->searchable(),
                IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Jenis PT')
                    ->options(CompanyForm::TYPES),
                TernaryFilter::make('is_active')
                    ->label('Status')
                    ->trueLabel('Aktif')
                    ->falseLabel('Nonaktif')
                    ->default(true),
            ])
            ->recordActions([
                SharedCredentialSupport::rotateAction(
                    logPrefix: 'company',
                    defaultUsernameResolver: fn (Company $record): string => Str::lower($record->code).'.staff',
                    labelResolver: fn (Company $record): string => $record->name
                ),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedBuildingOffice2)
            ->emptyStateHeading('Belum ada perusahaan')
            ->emptyStateDescription('Data perusahaan disinkronkan dari sistem ERP.');
    }
}
