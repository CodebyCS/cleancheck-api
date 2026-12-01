<?php

namespace App\Modules\Tasks\Services;

use App\Models\Task;
use App\Models\TaskExecution;
use Illuminate\Support\Facades\DB;

class RecordTaskAuditEvent
{
    public function record(
        Task $task,
        int $actorUserId,
        string $action,
        string $reason,
        ?TaskExecution $execution = null,
    ): void {
        DB::table('task_audit_events')->insert([
            'task_id' => $task->id,
            'task_execution_id' => $execution?->id,
            'actor_user_id' => $actorUserId,
            'represented_service_provider_id' => $execution === null
                ? $task->service_provider_id
                : null,
            'action' => $action,
            'reason' => $reason,
            'occurred_at' => now(),
        ]);
    }
}
