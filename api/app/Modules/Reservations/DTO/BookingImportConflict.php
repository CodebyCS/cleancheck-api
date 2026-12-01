<?php

declare(strict_types=1);

namespace App\Modules\Reservations\DTO;

final readonly class BookingImportConflict
{
    /**
     * @param array<int, array{propertyId: int, propertyName: string|null}> $properties
     */
    public function __construct(
        public string $externalUid,
        public array $properties,
    ) {
    }
}
