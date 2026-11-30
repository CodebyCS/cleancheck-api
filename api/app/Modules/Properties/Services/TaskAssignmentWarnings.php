<?php

namespace App\Modules\Properties\Services;

use App\Models\Task;
use App\Modules\Properties\Models\Property;
use App\Modules\Properties\Models\ServiceProvider;

/**
 * Open tasks (pending or in progress) that need attention from management.
 * Warnings are computed on each request, so they disappear as soon as the cause is fixed.
 */
class TaskAssignmentWarnings
{
    public const NO_DEFAULT_PROVIDER = 'no_default_provider';

    public const DEFAULT_PROVIDER_INACTIVE = 'default_provider_inactive';

    public const UNASSIGNED = 'unassigned';

    public const PROVIDER_INACTIVE = 'provider_inactive';

    private const OPEN_STATUSES = ['pending', 'in_progress'];

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?int $propertyId = null): array
    {
        $tasks = Task::query()
            ->whereIn('status', self::OPEN_STATUSES)
            ->when($propertyId !== null, fn ($query) => $query->where('property_id', $propertyId))
            ->orderBy('scheduled_start_at')
            ->orderBy('id')
            ->get(['id', 'property_id', 'service_provider_id', 'type', 'status', 'scheduled_start_at', 'scheduled_end_at']);

        $properties = Property::query()
            ->whereIn('id', $tasks->pluck('property_id')->unique())
            ->get(['id', 'name', 'responsible_service_provider_id'])
            ->keyBy('id');

        $activeProviderIds = ServiceProvider::query()
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->pluck('id')
            ->flip();

        return $tasks
            ->map(function (Task $task) use ($properties, $activeProviderIds) {
                $property = $properties->get($task->property_id);
                $defaultProviderId = $property?->responsible_service_provider_id;
                $warnings = [];

                if ($task->service_provider_id === null) {
                    $warnings[] = ['code' => match (true) {
                        $defaultProviderId === null => self::NO_DEFAULT_PROVIDER,
                        ! $activeProviderIds->has($defaultProviderId) => self::DEFAULT_PROVIDER_INACTIVE,
                        default => self::UNASSIGNED,
                    }];
                } elseif (! $activeProviderIds->has($task->service_provider_id)) {
                    $warnings[] = ['code' => self::PROVIDER_INACTIVE];
                }

                if ($warnings === []) {
                    return null;
                }

                return [
                    'task_id' => $task->id,
                    'type' => $task->type,
                    'status' => $task->status,
                    'scheduled_start_at' => $task->scheduled_start_at?->toIso8601String(),
                    'scheduled_end_at' => $task->scheduled_end_at?->toIso8601String(),
                    'property_id' => $task->property_id,
                    'property_name' => $property?->name,
                    'service_provider_id' => $task->service_provider_id,
                    'default_service_provider_id' => $defaultProviderId,
                    'warnings' => $warnings,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
