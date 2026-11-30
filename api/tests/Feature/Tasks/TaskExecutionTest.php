<?php

use App\Models\Task;
use App\Modules\Tasks\Actions\CompleteTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function makeTaskForExecutionTest(int $serviceProviderId): Task
{
    $now = now();

    $propertyId = DB::table('properties')->insertGetId([
        'name' => 'Casa de execução',
        'address' => 'Rua de teste, 10',
        'postal_code' => '1000-010',
        'city' => 'Lisboa',
        'is_active' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $bookingSourceId = DB::table('booking_sources')->insertGetId([
        'property_id' => $propertyId,
        'channel' => 'test',
        'type' => 'url',
        'is_active' => true,
    ]);

    $bookingId = DB::table('bookings')->insertGetId([
        'booking_source_id' => $bookingSourceId,
        'external_uid' => 'task-execution-test',
        'source_check_in_at' => $now->copy()->addDay(),
        'source_check_out_at' => $now->copy()->addDays(2),
        'status' => 'confirmed',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    return Task::create([
        'booking_id' => $bookingId,
        'property_id' => $propertyId,
        'service_provider_id' => $serviceProviderId,
        'type' => 'checkout_cleaning',
        'status' => 'pending',
        'scheduled_start_at' => $now->copy()->addDay(),
    ]);
}

it('starts and completes an assigned task without requiring evidence and safely handles retries', function () {
    $providerUser = userWithRole('service_provider');
    $provider = $providerUser->serviceProvider()->create([
        'phone' => '910000201',
    ]);
    $task = makeTaskForExecutionTest($provider->id);

    $task->update(['scheduled_start_at' => now()->subMinute()]);

    authenticateApiUser($providerUser);

    $startResponse = $this->postJson("/api/my/tasks/{$task->id}/start")
        ->assertOk()
        ->assertJsonPath('data.id', $task->id)
        ->assertJsonPath('data.status', 'in_progress');

    $startedAt = $startResponse->json('data.started_at');
    expect($startedAt)->not->toBeNull();

    $this->postJson("/api/my/tasks/{$task->id}/start")
        ->assertOk()
        ->assertJsonPath('data.started_at', $startedAt);

    // No photo/video is sent: completion must still be allowed.
    $completeResponse = $this->postJson("/api/my/tasks/{$task->id}/complete")
        ->assertOk()
        ->assertJsonPath('data.id', $task->id)
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.has_video', false)
        ->assertJsonPath('data.missing_evidence', true)
        ->assertJsonPath('data.started_at', $startedAt);

    $completedAt = $completeResponse->json('data.completed_at');
    expect($completedAt)->not->toBeNull()->and($task->fresh()->completed_by_user_id)->toBe($providerUser->id);

    // Repeating the completion must not change the saved timestamp.
    $this->postJson("/api/my/tasks/{$task->id}/complete")
        ->assertOk()
        ->assertJsonPath('data.completed_at', $completedAt);

    expect($task->fresh()->status)->toBe('completed')
        ->and($task->fresh()->started_at)->not->toBeNull()
        ->and($task->fresh()->completed_at)->not->toBeNull();
});

it('does not allow starting an assigned task before its scheduled start', function () {
    $providerUser = userWithRole('service_provider');
    $provider = $providerUser->serviceProvider()->create([
        'phone' => '910000209',
    ]);

    $task = makeTaskForExecutionTest($provider->id);
    $task->update(['scheduled_start_at' => now()->addHour()]);

    authenticateApiUser($providerUser);

    $this->postJson("/api/my/tasks/{$task->id}/start")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('scheduled_start_at');

    expect($task->fresh()->status)->toBe('pending')
        ->and($task->fresh()->started_at)->toBeNull();
});

it('rejects completing a pending task and executing a cancelled task', function () {
    $providerUser = userWithRole('service_provider');
    $provider = $providerUser->serviceProvider()->create([
        'phone' => '910000202',
    ]);

    $pendingTask = makeTaskForExecutionTest($provider->id);
    $cancelledTask = makeTaskForExecutionTest($provider->id);
    $cancelledTask->update(['status' => 'cancelled']);

    authenticateApiUser($providerUser);

    $this->postJson("/api/my/tasks/{$pendingTask->id}/complete")
        ->assertUnprocessable();

    $this->postJson("/api/my/tasks/{$cancelledTask->id}/start")
        ->assertUnprocessable();

    $this->postJson("/api/my/tasks/{$cancelledTask->id}/complete")
        ->assertUnprocessable();

    expect($pendingTask->fresh()->status)->toBe('pending')
        ->and($pendingTask->fresh()->completed_at)->toBeNull()
        ->and($cancelledTask->fresh()->status)->toBe('cancelled')
        ->and($cancelledTask->fresh()->started_at)->toBeNull()
        ->and($cancelledTask->fresh()->completed_at)->toBeNull();
});

it('does not allow another provider to start or complete a task', function () {
    $ownerUser = userWithRole('service_provider');
    $owner = $ownerUser->serviceProvider()->create([
        'phone' => '910000203',
    ]);

    $otherProviderUser = userWithRole('service_provider');
    $otherProviderUser->serviceProvider()->create([
        'phone' => '910000204',
    ]);

    $task = makeTaskForExecutionTest($owner->id);

    authenticateApiUser($otherProviderUser);

    $this->postJson("/api/my/tasks/{$task->id}/start")
        ->assertNotFound();

    $this->postJson("/api/my/tasks/{$task->id}/complete")
        ->assertNotFound();

    expect($task->fresh()->status)->toBe('pending')
        ->and($task->fresh()->started_at)->toBeNull()
        ->and($task->fresh()->completed_at)->toBeNull();
});

it('allows admin and supervisor to complete an in-progress task without evidence', function (string $role) {
    $staffUser = userWithRole($role);

    $providerUser = userWithRole('service_provider');
    $provider = $providerUser->serviceProvider()->create([
        'phone' => '910000205',
    ]);

    $task = makeTaskForExecutionTest($provider->id);
    $task->update([
        'status' => 'in_progress',
        'scheduled_start_at' => now()->subMinutes(15),
        'started_at' => now()->subMinutes(10),
    ]);

    $completedTask = app(CompleteTask::class)->forStaff(
        $task->id,
        $staffUser->id,
        'Conclusão pela gestão para validação do teste.',
    );

    expect($completedTask->status)->toBe('completed')
        ->and($completedTask->completed_by_user_id)->toBe($staffUser->id)
        ->and($completedTask->completed_at)->not->toBeNull();
})->with(['admin', 'supervisor']);

it('completes an in-progress task through the staff endpoint', function (string $role) {
    $staffUser = userWithRole($role);
    $providerUser = userWithRole('service_provider');
    $provider = $providerUser->serviceProvider()->create([
        'phone' => '910000210',
    ]);

    $task = makeTaskForExecutionTest($provider->id);
    $task->update([
        'status' => 'in_progress',
        'scheduled_start_at' => now()->subMinutes(15),
        'started_at' => now()->subMinutes(5),
    ]);

    authenticateApiUser($staffUser);

    $this->postJson("/api/tasks/{$task->id}/complete", [
        'reason' => 'Conclusão pela gestão para validação do teste.',
    ])
        ->assertOk()
        ->assertJsonPath('data.id', $task->id)
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.has_video', false)
        ->assertJsonPath('data.missing_evidence', false)
        ->assertJsonPath('data.completed_by', $staffUser->name);

    expect($task->fresh()->completed_by_user_id)->toBe($staffUser->id)
        ->and($task->fresh()->completed_at)->not->toBeNull();
})->with(['admin', 'supervisor']);

it('allows staff to complete a pending task', function (string $role) {
    $staffUser = userWithRole($role);

    $providerUser = userWithRole('service_provider');
    $provider = $providerUser->serviceProvider()->create([
        'phone' => '910000206',
    ]);

    $task = makeTaskForExecutionTest($provider->id);

    $task->update(['scheduled_start_at' => now()->subMinute()]);

    authenticateApiUser($staffUser);

    $this->postJson("/api/tasks/{$task->id}/complete", [
        'reason' => 'Conclusão de tarefa pendente pela gestão.',
    ])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.completed_by', $staffUser->name);

    expect($task->fresh()->completed_by_user_id)->toBe($staffUser->id)
        ->and($task->fresh()->completed_at)->not->toBeNull();
})->with(['admin', 'supervisor']);

it('returns the name of the staff member who completed the task', function () {
    $staffUser = userWithRole('admin');

    $providerUser = userWithRole('service_provider');
    $provider = $providerUser->serviceProvider()->create([
        'phone' => '910000207',
    ]);

    $task = makeTaskForExecutionTest($provider->id);
    $task->update([
        'status' => 'in_progress',
        'scheduled_start_at' => now()->subMinutes(15),
        'started_at' => now()->subMinutes(10),
    ]);

    app(CompleteTask::class)->forStaff(
        $task->id,
        $staffUser->id,
        'Conclusão pela gestão para validar o nome do responsável.',
    );

    authenticateApiUser($staffUser);
    $this->getJson("/api/tasks/{$task->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.completed_by', $staffUser->name);
});

it('allows the assigned provider to update and clear notes while the task is in progress', function () {
    $providerUser = userWithRole('service_provider');
    $provider = $providerUser->serviceProvider()->create([
        'phone' => '910000208',
    ]);

    $task = makeTaskForExecutionTest($provider->id);
    $task->update([
        'status' => 'in_progress',
        'started_at' => now(),
    ]);

    authenticateApiUser($providerUser);

    $this->patchJson("/api/my/tasks/{$task->id}/notes", [
        'provider_notes' => 'Apartamento muito sujo; um copo quebrado.',
    ])
        ->assertOk()
        ->assertJsonPath('data.provider_notes', 'Apartamento muito sujo; um copo quebrado.');

    expect($task->fresh()->provider_notes)
        ->toBe('Apartamento muito sujo; um copo quebrado.');

    $this->patchJson("/api/my/tasks/{$task->id}/notes", [
        'provider_notes' => null,
    ])
        ->assertOk()
        ->assertJsonPath('data.provider_notes', null);

    expect($task->fresh()->provider_notes)->toBeNull();
});

it('records who completed a task on behalf of a provider only once', function () {
    $this->freezeTime();

    $providerUser = userWithRole('service_provider');
    $provider = $providerUser->serviceProvider()->create([
        'phone' => '910000108',
    ]);

    $task = Task::factory()->inProgress()->create([
        'service_provider_id' => $provider->id,
        'scheduled_start_at' => now()->subHour(),
    ]);

    $supervisor = userWithRole('supervisor');
    $reason = 'O prestador ficou sem acesso à aplicação.';
    $url = "/api/tasks/{$task->id}/complete";

    authenticateApiUser($supervisor);

    $this->postJson($url, ['reason' => $reason])->assertOk();
    $this->postJson($url, ['reason' => 'Motivo de um pedido repetido.'])->assertOk();

    $this->assertDatabaseHas('task_audit_events', [
        'task_id' => $task->id,
        'actor_user_id' => $supervisor->id,
        'represented_service_provider_id' => $provider->id,
        'action' => 'staff_completed',
        'reason' => $reason,
        'occurred_at' => now()->toDateTimeString(),
    ]);

    $this->assertDatabaseCount('task_audit_events', 1);
    expect($task->fresh()->completed_by_user_id)->toBe($supervisor->id);
});

it('rolls back staff completion and audit records if a later task in the batch fails', function () {
    $firstTask = Task::factory()->inProgress()->create([
        'scheduled_start_at' => now()->subHour(),
    ]);

    $futureTask = Task::factory()->inProgress()->create([
        'scheduled_start_at' => now()->addDay(),
    ]);

    authenticateApiUser(userWithRole('supervisor'));

    $this->postJson('/api/tasks/complete-many', [
        'task_ids' => [$firstTask->id, $futureTask->id],
        'reason' => 'Conclusão em lote para validação.',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('scheduled_start_at');

    expect($firstTask->fresh()->status)->toBe('in_progress')
        ->and($futureTask->fresh()->status)->toBe('in_progress');

    $this->assertDatabaseCount('task_audit_events', 0);
});

it('audits when a supervisor accepts missing evidence', function () {
    $this->freezeTime();

    $providerUser = userWithRole('service_provider');
    $provider = $providerUser->serviceProvider()->create([
        'phone' => '910000109',
    ]);

    $task = Task::factory()->inProgress()->create([
        'service_provider_id' => $provider->id,
        'status' => 'completed',
        'completed_at' => now()->subHour(),
        'completed_by_user_id' => $providerUser->id,
    ]);

    $supervisor = userWithRole('supervisor');
    $reason = 'A fotografia ficou indisponível após a vistoria.';
    authenticateApiUser($supervisor);

    $this->postJson('/api/tasks/complete-many', [
        'task_ids' => [$task->id],
        'accept_missing_evidence' => true,
        'reason' => $reason,
    ])->assertOk();

    $this->assertDatabaseHas('task_audit_events', [
        'task_id' => $task->id,
        'actor_user_id' => $supervisor->id,
        'represented_service_provider_id' => $provider->id,
        'action' => 'missing_evidence_accepted',
        'reason' => $reason,
        'occurred_at' => now()->toDateTimeString(),
    ]);

    $task->refresh();
    expect($task->completed_by_user_id)->toBe($providerUser->id)
        ->and($task->evidence_accepted_by_user_id)->toBe($supervisor->id);
});

it('requires a reason for staff completion', function (bool $batch) {
    $task = Task::factory()->inProgress()->create([
        'scheduled_start_at' => now()->subHour(),
    ]);

    authenticateApiUser(userWithRole('supervisor'));

    $url = $batch ? '/api/tasks/complete-many' : "/api/tasks/{$task->id}/complete";
    $body = $batch ? ['task_ids' => [$task->id]] : [];

    $this->postJson($url, $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');

    expect($task->fresh()->status)->toBe('in_progress');
    $this->assertDatabaseCount('task_audit_events', 0);
})->with([
    'individual' => [false],
    'batch' => [true],
]);
