<?php

namespace App\Models;

use App\Models\Concerns\HasDocuments;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'category', 'priority', 'message', 'page_url', 'page_title', 'user_agent', 'viewport', 'screenshot_path', 'status', 'admin_note', 'resolved_at'])]
class Feedback extends Model
{
    use HasDocuments;

    protected $table = 'feedback';

    public const CATEGORIES = [
        'bug' => 'Ada yang salah (bug)',
        'saran' => 'Saran perbaikan',
        'pertanyaan' => 'Pertanyaan',
        'fitur' => 'Usulan fitur baru',
        'lainnya' => 'Lainnya',
    ];

    public const PRIORITIES = ['rendah' => 'Rendah', 'sedang' => 'Sedang', 'tinggi' => 'Tinggi'];

    public const STATUSES = ['baru' => 'Baru', 'diproses' => 'Diproses', 'selesai' => 'Selesai', 'ditolak' => 'Tidak dikerjakan'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
