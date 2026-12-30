<?php

namespace App\Jobs;

use App\Services\Erp\ErpAttendanceSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PushAttendanceToErpJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    /**
     * @param  list<array<string, mixed>>  $attendances
     */
    public function __construct(
        public readonly array $attendances,
    ) {}

    public function handle(ErpAttendanceSyncService $sync): void
    {
        $sync->pushBatch($this->attendances);
    }
}
