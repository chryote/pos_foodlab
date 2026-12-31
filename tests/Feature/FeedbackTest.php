<?php

namespace Tests\Feature;

use App\Filament\Resources\Feedbacks\FeedbackResource;
use App\Filament\Resources\Feedbacks\Pages\ListFeedbacks;
use App\Livewire\FeedbackButton;
use App\Models\Company;
use App\Models\Feedback;
use App\Models\User;
use App\Services\Dsh\TaskInboxService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Beri Masukan: formulir, konteks otomatis, kotak masuk untuk manajemen, dan tugas "masukan baru". */
class FeedbackTest extends TestCase
{
    use RefreshDatabase;

    private Company $holding;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertStringEndsWith('_test', config('database.connections.mysql.database'));
        Filament::setCurrentPanel('admin');
        Storage::fake('public');
        Storage::fake('local');
        $this->holding = Company::create(['name' => 'PT Holding', 'code' => 'HOLDING', 'type' => 'holding']);
    }

    private function user(string $role): User
    {
        $u = User::create(['name' => $role, 'username' => $role.uniqid(), 'password' => 'secret', 'is_active' => true]);
        DB::table('user_company_roles')->insert(['user_id' => $u->id, 'company_id' => $this->holding->id, 'role' => $role, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return $u;
    }

    private function submit(User $by, array $data, bool $withContext = true)
    {
        $this->actingAs($by);

        $component = Livewire::test(FeedbackButton::class);

        if ($withContext) {
            $component->call('openFeedback', 'http://127.0.0.1:8123/admin/stok-gudang', 'Stok Gudang - CBMS', 'Mozilla/5.0 (Test)', '1440x900');
        } else {
            $component->call('mountAction', 'feedback');
        }

        return $component->callMountedAction()->fillForm($data);
    }

    public function test_feedback_is_saved_with_page_context_user_and_screenshot(): void
    {
        $user = $this->user('spv_produksi');
        $this->actingAs($user);

        Livewire::test(FeedbackButton::class)
            ->call('openFeedback', 'http://127.0.0.1:8123/admin/stok-gudang', 'Stok Gudang - CBMS', 'Mozilla/5.0 (Test)', '1440x900')
            ->mountAction('feedback')
            ->setActionData([
                'category' => 'bug',
                'priority' => 'tinggi',
                'message' => 'Tombol koreksi stok tidak merespons di tablet.',
                'screenshot' => UploadedFile::fake()->image('layar.png'),
            ])
            ->callMountedAction();

        $fb = Feedback::firstOrFail();
        $this->assertSame($user->id, $fb->user_id);
        $this->assertSame('bug', $fb->category);
        $this->assertSame('tinggi', $fb->priority);
        $this->assertSame('baru', $fb->status);
        $this->assertSame('http://127.0.0.1:8123/admin/stok-gudang', $fb->page_url);
        $this->assertSame('Stok Gudang - CBMS', $fb->page_title);
        $this->assertSame('1440x900', $fb->viewport);
        $this->assertNotNull($fb->screenshot_path);
        Storage::disk('local')->assertExists($fb->screenshot_path);      // privat: tidak ada URL publik
        Storage::disk('public')->assertMissing($fb->screenshot_path);
        $this->assertDatabaseHas('activity_logs', ['action' => 'feedback.submitted', 'user_id' => $user->id]);
    }

    public function test_message_is_required_and_must_be_meaningful(): void
    {
        $this->actingAs($this->user('spv_packing'));

        foreach (['', 'pendek'] as $bad) {
            Livewire::test(FeedbackButton::class)
                ->call('openFeedback', 'http://x/y', 'T', 'UA', '1x1')
                ->mountAction('feedback')
                ->setActionData(['category' => 'saran', 'priority' => 'sedang', 'message' => $bad])
                ->callMountedAction()
                ->assertHasActionErrors(['message']);
        }

        $this->assertDatabaseCount('feedback', 0);
    }

    public function test_invalid_category_is_rejected(): void
    {
        $this->actingAs($this->user('spv_packing'));

        Livewire::test(FeedbackButton::class)
            ->mountAction('feedback')
            ->setActionData(['category' => 'sembarang', 'priority' => 'sedang', 'message' => 'Pesan yang cukup panjang.'])
            ->callMountedAction()
            ->assertHasActionErrors(['category']);
    }

    public function test_only_management_can_see_the_inbox_and_only_admin_pusat_can_change_status(): void
    {
        foreach (['admin_pusat', 'manajer_holding', 'owner'] as $role) {
            $this->actingAs($this->user($role));
            $this->assertTrue(FeedbackResource::canViewAny(), $role);
        }
        // Peran lain boleh membuka "Masukan Saya" (hanya masukannya sendiri), tetapi tanpa lencana dan tanpa aksi ubah status.
        foreach (['spv_produksi', 'spv_packing', 'spv_pengiriman', 'spv_regional'] as $role) {
            $this->actingAs($this->user($role));
            $this->assertTrue(FeedbackResource::canViewAny(), $role);
            $this->assertSame('Masukan Saya', FeedbackResource::getNavigationLabel(), $role);
            $this->assertNull(FeedbackResource::getNavigationBadge(), $role);
        }

        $fb = Feedback::create(['user_id' => null, 'message' => 'Masukan uji panjang cukup.', 'category' => 'saran']);

        // Admin Pusat: boleh ubah status & catatan.
        $this->actingAs($this->user('admin_pusat'));
        Livewire::test(ListFeedbacks::class)
            ->callAction(TestAction::make('updateStatus')->table($fb), data: ['status' => 'selesai', 'admin_note' => 'Sudah diperbaiki.'])
            ->assertHasNoFormErrors();

        $fb->refresh();
        $this->assertSame('selesai', $fb->status);
        $this->assertSame('Sudah diperbaiki.', $fb->admin_note);
        $this->assertNotNull($fb->resolved_at);

        // Manajer Holding memiliki akses setara Admin Pusat; Owner hanya bisa melihat.
        $second = Feedback::create(['user_id' => null, 'message' => 'Masukan kedua yang cukup panjang.', 'category' => 'saran']);   // berstatus baru (terlihat di filter bawaan)
        $this->actingAs($this->user('manajer_holding'));
        Livewire::test(ListFeedbacks::class)
            ->assertActionVisible(TestAction::make('updateStatus')->table($second));

        $this->actingAs($this->user('owner'));
        Livewire::test(ListFeedbacks::class)
            ->assertActionHidden(TestAction::make('updateStatus')->table($second));
    }

    public function test_new_feedback_is_a_task_for_admin_pusat_only(): void
    {
        Feedback::create(['message' => 'Masukan baru yang cukup panjang.', 'category' => 'fitur']);
        Feedback::create(['message' => 'Masukan lama sudah selesai.', 'category' => 'fitur', 'status' => 'selesai']);

        $admin = app(TaskInboxService::class)->forUser($this->user('admin_pusat'));
        $task = collect($admin['tasks'])->firstWhere('key', 'feedback_baru');
        $this->assertSame(1, $task['count']);                                       // hanya yang berstatus baru

        $manager = app(TaskInboxService::class)->forUser($this->user('manajer_holding'));
        $this->assertSame(1, collect($manager['tasks'])->firstWhere('key', 'feedback_baru')['count']);

        $owner = app(TaskInboxService::class)->forUser($this->user('owner'));
        $this->assertNull(collect($owner['tasks'])->firstWhere('key', 'feedback_baru'));
    }
}
