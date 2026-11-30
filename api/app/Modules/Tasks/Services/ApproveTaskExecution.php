<?php

namespace App\Modules\Tasks\Services;

use App\Models\Task;
use App\Models\TaskExecution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApproveTaskExecution
{
    public function __construct(
        private readonly RecordTaskAuditEvent $audit,
    ) {}

    public function execute(
        int $taskId,
        int $executionId,
        User $reviewer,
        string $reason,
    ): TaskExecution {
        return DB::transaction(function () use ($taskId, $executionId, $reviewer, $reason): TaskExecution {
            $task = Task::query()->whereKey($taskId)->lockForUpdate()->firstOrFail();

            $execution = TaskExecution::query()
                ->whereKey($executionId)
                ->where('task_id', $taskId)
                ->lockForUpdate()
                ->firstOrFail();

            $latestExecutionId = TaskExecution::query()
                ->where('task_id', $taskId)
                ->orderByDesc('id')
                ->value('id');

            if ((int) $latestExecutionId !== $execution->id) {
                throw ValidationException::withMessages([
                    'execution_id' => 'Só é possível aprovar a execução mais recente da tarefa.',
                ]);
            }

            if (
                $execution->rejection()->exists()
                || DB::table('task_audit_events')
                    ->where('task_execution_id', $execution->id)
                    ->exists()
            ) {
                abort(409, 'Esta execução já foi revista.');
            }

            $this->audit->record(
                $task,
                $reviewer->id,
                'execution_approved',
                $reason,
                $execution,
            );

            return $execution->load(['evidences', 'rejection']);
        });
    }
}
