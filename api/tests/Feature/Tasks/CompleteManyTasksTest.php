<?php

use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeTaskForCompleteManyTest(int $serviceProviderId, array $overrides = []): Task
{
    return Task::factory()->create(array_merge([
        'service_provider_id' => $serviceProviderId,
        'scheduled_start_at' => now()->subMinute(),
    ], $overrides));
}

function makeProviderForCompleteManyTest(): array
{
    $user = userWithRole('service_provider');

    $provider = $user->serviceProvider()->create([
        'phone' => '910000801',
    ]);

    return [$user, $provider];
}

it('completes all valid tasks in a batch for staff', function () {
    [$providerUser, $provider] = makeProviderForCompleteManyTest();
    $staffUser = userWithRole('admin');

    $pendingTask = makeTaskForCompleteManyTest($provider->id);
    $inProgressTask = makeTaskForCompleteManyTest($provider->id, [
        'status' => 'in_progress',
        'started_at' => now()->subMinutes(10),
    ]);

    authenticateApiUser($staffUser);

    $this->postJson('/api/tasks/complete-many', [
        'task_ids' => [$pendingTask->id, $inProgressTask->id],
    ])
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.status', 'completed')
        ->assertJsonPath('data.1.status', 'completed');

    $this->assertDatabaseHas('tasks', [
        'id' => $pendingTask->id,
        'status' => 'completed',
        'completed_by_user_id' => $staffUser->id,
    ]);

    $this->assertDatabaseHas('tasks', [
        'id' => $inProgressTask->id,
        'status' => 'completed',
        'completed_by_user_id' => $staffUser->id,
    ]);
});

it('rolls back the whole batch when one task cannot be completed', function () {
    [, $provider] = makeProviderForCompleteManyTest();
    $staffUser = userWithRole('admin');

    $validTask = makeTaskForCompleteManyTest($provider->id);
    $cancelledTask = makeTaskForCompleteManyTest($provider->id, [
        'status' => 'cancelled',
    ]);

    authenticateApiUser($staffUser);

    $this->postJson('/api/tasks/complete-many', [
        'task_ids' => [$validTask->id, $cancelledTask->id],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    $this->assertDatabaseHas('tasks', [
        'id' => $validTask->id,
        'status' => 'pending',
        'completed_at' => null,
    ]);

    $this->assertDatabaseHas('tasks', [
        'id' => $cancelledTask->id,
        'status' => 'cancelled',
        'completed_at' => null,
    ]);
});

it('requires evidence acceptance before processing a completed provider task without evidence', function () {
    [$providerUser, $provider] = makeProviderForCompleteManyTest();
    $staffUser = userWithRole('supervisor');

    $task = makeTaskForCompleteManyTest($provider->id, [
        'status' => 'completed',
        'completed_at' => now()->subMinutes(5),
        'completed_by_user_id' => $providerUser->id,
    ]);

    authenticateApiUser($staffUser);

    $this->postJson('/api/tasks/complete-many', [
        'task_ids' => [$task->id],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('accept_missing_evidence');

    $this->assertDatabaseHas('tasks', [
        'id' => $task->id,
        'evidence_accepted_at' => null,
        'evidence_accepted_by_user_id' => null,
    ]);
});

it('records the evidence acceptance and keeps it unchanged when repeated', function () {
    [$providerUser, $provider] = makeProviderForCompleteManyTest();
    $staffUser = userWithRole('supervisor');

    $task = makeTaskForCompleteManyTest($provider->id, [
        'status' => 'completed',
        'completed_at' => now()->subMinutes(5),
        'completed_by_user_id' => $providerUser->id,
    ]);

    authenticateApiUser($staffUser);

    $firstResponse = $this->postJson('/api/tasks/complete-many', [
        'task_ids' => [$task->id],
        'accept_missing_evidence' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.0.id', $task->id);

    $acceptedAt = $firstResponse->json('data.0.evidence_accepted_at');

    expect($acceptedAt)->not->toBeNull();

    $this->assertDatabaseHas('tasks', [
        'id' => $task->id,
        'evidence_accepted_by_user_id' => $staffUser->id,
    ]);

    $this->travel(1)->minutes();

    $secondResponse = $this->postJson('/api/tasks/complete-many', [
        'task_ids' => [$task->id],
        'accept_missing_evidence' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.0.id', $task->id);

    expect($secondResponse->json('data.0.evidence_accepted_at'))->toBe($acceptedAt);

    $this->assertDatabaseHas('tasks', [
        'id' => $task->id,
        'evidence_accepted_by_user_id' => $staffUser->id,
    ]);

    $this->travelBack();
});

it('forbids a service provider from completing tasks through the staff batch endpoint', function () {
    [, $provider] = makeProviderForCompleteManyTest();
    $task = makeTaskForCompleteManyTest($provider->id);
    $providerUser = $provider->user;

    authenticateApiUser($providerUser);

    $this->postJson('/api/tasks/complete-many', [
        'task_ids' => [$task->id],
    ])->assertForbidden();

    $this->assertDatabaseHas('tasks', [
        'id' => $task->id,
        'status' => 'pending',
        'completed_at' => null,
    ]);
});