<?php

namespace App\Filament\Resources\Feedbacks\Schemas;

use App\Models\Feedback;
use App\Services\DocumentService;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class FeedbackInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('id')->label('Nomor')->formatStateUsing(fn ($state) => '#'.$state),
            TextEntry::make('created_at')->label('Dikirim')->dateTime('d M Y H:i'),
            TextEntry::make('user.name')->label('Pengirim')->placeholder('—'),
            TextEntry::make('category')->label('Jenis')->formatStateUsing(fn ($state) => Feedback::CATEGORIES[$state] ?? $state)->badge(),
            TextEntry::make('priority')->label('Prioritas')->formatStateUsing(fn ($state) => Feedback::PRIORITIES[$state] ?? $state)->badge()
                ->color(fn ($state) => match ($state) {
                    'tinggi' => 'danger', 'sedang' => 'warning', default => 'gray'
                }),
            TextEntry::make('status')->label('Status')->formatStateUsing(fn ($state) => Feedback::STATUSES[$state] ?? $state)->badge()
                ->color(fn ($state) => match ($state) {
                    'baru' => 'warning', 'diproses' => 'info', 'selesai' => 'success', default => 'gray'
                }),
            TextEntry::make('message')->label('Masukan')->columnSpanFull()->prose(),
            TextEntry::make('page_title')->label('Halaman')->placeholder('—'),
            TextEntry::make('page_url')->label('Alamat halaman')->url(fn ($record) => $record->page_url)->openUrlInNewTab()->placeholder('—')->limit(80),
            TextEntry::make('viewport')->label('Ukuran layar')->placeholder('—'),
            TextEntry::make('user_agent')->label('Browser')->placeholder('—')->limit(80),
            ImageEntry::make('screenshot_path')->label('Tangkapan layar')->getStateUsing(fn ($record) => app(DocumentService::class)->url($record->screenshot_path))->columnSpanFull()->visible(fn ($record) => (bool) $record->screenshot_path),
            TextEntry::make('admin_note')->label('Catatan penanganan')->placeholder('Belum ada catatan.')->columnSpanFull(),
        ])->columns(2);
    }
}
