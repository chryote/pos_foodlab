<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Karyawan yang bertugas pada shift POS beserta perannya (Kasir atau Barista). */
#[Fillable(['shift_id', 'user_id', 'role', 'attendance_log_id', 'assigned_at'])]
class ShiftStaff extends Model
{
    protected $table = 'shift_staff';

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
        ];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attendanceLog(): BelongsTo
    {
        return $this->belongsTo(AttendanceLog::class);
    }
}
