<?php

namespace App\Livewire;

use App\Filament\Support\FileUploadCopy;
use App\Models\Feedback;
use App\Services\ActivityLogger;
use App\Services\DocumentService;
use App\Support\QcPhotos;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * Tombol "Beri Masukan" di topbar + modal formulir. Konteks (halaman, judul,
 * browser, ukuran layar) diambil otomatis dari browser saat modal dibuka —
 * pengguna cukup menulis pesan.
 */
class FeedbackButton extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public string $pageUrl = '';

    public string $pageTitle = '';

    public string $userAgent = '';

    public string $viewport = '';

    public function openFeedback(string $url, string $title, string $userAgent, string $viewport): void
    {
        $this->pageUrl = mb_substr($url, 0, 500);
        $this->pageTitle = mb_substr($title, 0, 255);
        $this->userAgent = mb_substr($userAgent, 0, 500);
        $this->viewport = mb_substr($viewport, 0, 20);

        $this->mountAction('feedback');
    }

    public function feedbackAction(): Action
    {
        return Action::make('feedback')
            ->label('Beri Masukan')
            ->modalHeading('Beri Masukan')
            ->modalDescription('Ceritakan temuan atau ide Anda. Halaman yang sedang Anda buka dan jenis perangkat ikut tercatat otomatis.')
            ->modalWidth('lg')
            ->schema([
                Select::make('category')
                    ->label('Jenis masukan')
                    ->options(Feedback::CATEGORIES)
                    ->default('saran')
                    ->required()
                    ->native(false),
                Select::make('priority')
                    ->label('Seberapa penting?')
                    ->options(Feedback::PRIORITIES)
                    ->default('sedang')
                    ->required()
                    ->native(false),
                Textarea::make('message')
                    ->label('Masukan Anda')
                    ->placeholder('Apa yang Anda lihat, apa yang diharapkan, atau apa idenya?')
                    ->required()
                    ->minLength(10)
                    ->maxLength(3000)
                    ->rows(5),
                FileUpload::make('screenshot')
                    ->label('Tangkapan layar (opsional)')
                    ->placeholder(FileUploadCopy::placeholder('tangkapan layar'))
                    ->image()
                    ->maxSize(5120)
                    ->disk(QcPhotos::DISK)
                    ->directory('masukan')
                    ->visibility('private')
                    ->imageResizeMode('contain')
                    ->imageResizeTargetWidth((string) QcPhotos::MAX_SIDE),
            ])
            ->modalSubmitActionLabel('Kirim Masukan')
            ->modalCancelActionLabel('Batal')
            ->action(function (array $data) {
                $feedback = Feedback::create([
                    'user_id' => Auth::id(),
                    'category' => $data['category'],
                    'priority' => $data['priority'],
                    'message' => $data['message'],
                    'page_url' => $this->pageUrl ?: null,
                    'page_title' => $this->pageTitle ?: null,
                    'user_agent' => $this->userAgent ?: null,
                    'viewport' => $this->viewport ?: null,
                    'screenshot_path' => $data['screenshot'] ?? null,
                    'status' => 'baru',
                ]);

                if (! empty($data['screenshot'])) {
                    app(DocumentService::class)->registerExisting(
                        path: $data['screenshot'],
                        disk: QcPhotos::DISK,
                        visibility: 'private',
                        documentable: $feedback,
                        uploadedBy: Auth::user(),
                        collection: 'masukan',
                    );
                }

                ActivityLogger::log('feedback.submitted', 'Mengirim masukan #'.$feedback->id.' ('.(Feedback::CATEGORIES[$feedback->category]).')', $feedback);

                Notification::make()
                    ->title('Terima kasih, masukan Anda tercatat.')
                    ->body('Nomor masukan #'.$feedback->id)
                    ->success()
                    ->send();
            });
    }

    public function render(): View
    {
        return view('filament.livewire.feedback-button');
    }
}
