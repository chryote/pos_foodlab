<?php

namespace App\Filament\Resources\Feedbacks\Tables;

use App\Filament\Support\CompanyRoleAccess;
use App\Models\Feedback;
use App\Services\ActivityLogger;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class FeedbackTable
{
    public static function configure(Table $table): Table
    {
        return $table

            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('created_at')->label('Dikirim')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('user.name')->label('Pengirim')->placeholder('—')->searchable(),
                TextColumn::make('category')->label('Jenis')->badge()
                    ->formatStateUsing(fn ($state) => Feedback::CATEGORIES[$state] ?? $state),
                TextColumn::make('priority')->label('Prioritas')->badge()
                    ->formatStateUsing(fn ($state) => Feedback::PRIORITIES[$state] ?? $state)
                    ->color(fn ($state) => match ($state) {
                        'tinggi' => 'danger', 'sedang' => 'warning', default => 'gray'
                    }),
                TextColumn::make('message')->label('Masukan')->limit(70)->tooltip(fn ($record) => $record->message)->searchable()->wrap(),
                TextColumn::make('page_title')->label('Halaman')->limit(28)->placeholder('—')->toggleable(),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn ($state) => Feedback::STATUSES[$state] ?? $state)
                    ->color(fn ($state) => match ($state) {
                        'baru' => 'warning', 'diproses' => 'info', 'selesai' => 'success', default => 'gray'
                    }),
            ])
            // Yang masih terbuka (baru, lalu diproses) di atas; di dalamnya prioritas tinggi dulu, lalu yang terlama.
            ->modifyQueryUsing(fn ($query) => $query->with('user')
                ->orderByRaw("FIELD(status, 'baru', 'diproses', 'selesai', 'ditolak')")
                ->orderByRaw("FIELD(priority, 'tinggi', 'sedang', 'rendah')")
                ->orderBy('id'))
            ->persistFiltersInSession(false)
            ->filters([
                Filter::make('perlu_tindakan')->label('Perlu tindakan (baru & diproses)')
                    ->query(fn ($query) => $query->whereIn('status', ['baru', 'diproses']))->default(),
                SelectFilter::make('status')->label('Status')->options(Feedback::STATUSES),
                SelectFilter::make('category')->label('Jenis')->options(Feedback::CATEGORIES),
                SelectFilter::make('priority')->label('Prioritas')->options(Feedback::PRIORITIES),
            ])
            ->recordActions([
                ViewAction::make()->label('Buka'),
                Action::make('updateStatus')
                    ->label('Ubah status')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn () => CompanyRoleAccess::check(['admin_pusat']))
                    ->authorize(fn (): bool => CompanyRoleAccess::check(['admin_pusat']))
                    ->modalHeading(fn ($record) => 'Ubah status masukan #'.$record->id)
                    ->fillForm(fn ($record) => ['status' => $record->status, 'admin_note' => $record->admin_note])
                    ->schema([
                        Select::make('status')->label('Status')->options(Feedback::STATUSES)->required()->native(false),
                        Textarea::make('admin_note')->label('Catatan penanganan')->rows(3)->maxLength(2000),
                    ])
                    ->action(function (array $data, Feedback $record) {
                        $record->update([
                            'status' => $data['status'],
                            'admin_note' => $data['admin_note'] ?? null,
                            'resolved_at' => in_array($data['status'], ['selesai', 'ditolak'], true) ? now() : null,
                        ]);

                        ActivityLogger::log('feedback.updated', "Mengubah status masukan #{$record->id} menjadi ".Feedback::STATUSES[$data['status']], $record);

                        Notification::make()->title('Status masukan diperbarui.')->success()->send();
                    }),
            ], position: RecordActionsPosition::BeforeCells)
            ->recordActionsAlignment('start')
            ->emptyStateIcon(Heroicon::OutlinedChatBubbleLeftEllipsis)
            ->emptyStateHeading('Belum ada masukan')
            ->emptyStateDescription('Masukan dari pengguna (lewat tombol "Beri Masukan") muncul di sini.');
    }
}
