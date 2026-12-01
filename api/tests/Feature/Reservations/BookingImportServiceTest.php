<?php

declare(strict_types=1);

use App\Modules\Reservations\DTO\ImportResult;
use App\Modules\Reservations\DTO\ParseResult;
use App\Modules\Reservations\DTO\ReservationEvent;
use App\Modules\Reservations\Enums\ReservationStatus;
use App\Modules\Reservations\Events\BookingImported;
use App\Modules\Reservations\Ical\Channels\AirbnbAdapter;
use App\Modules\Reservations\Models\Booking;
use App\Modules\Reservations\Models\BookingSource;
use App\Models\Task;
use App\Modules\Reservations\Services\BookingImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([BookingImported::class]);

    $this->propertyId = icalProperty()->id;
});

function importIcalFixture(string $fixture, int $propertyId): ImportResult
{
    $adapter = new AirbnbAdapter();
    $result = $adapter->parseFeed(icalFixture($fixture), $propertyId);

    return app(BookingImportService::class)->import($propertyId, $adapter->channel(), $result);
}

it('creates one booking per reserved event', function () {
    $result = importIcalFixture('airbnb-valid.ics', $this->propertyId);

    expect($result->created)->toHaveCount(3)
        ->and($result->existing)->toBeEmpty()
        ->and($result->skipped)->toHaveCount(1);

    $this->assertDatabaseCount('bookings', 3);

    $booking = Booking::where('external_uid', 'fict-0001@cleancheck.test')->first();

    expect($booking->source_check_in_at->format('Y-m-d'))->toBe('2026-10-10')
        ->and($booking->source_check_out_at->format('Y-m-d'))->toBe('2026-10-14');
});

it('dispatches one booking imported event per imported booking', function () {
    importIcalFixture('airbnb-valid.ics', $this->propertyId);

    Event::assertDispatchedTimes(BookingImported::class, 3);

    $booking = Booking::where('external_uid', 'fict-0001@cleancheck.test')->first();

    Event::assertDispatched(
        BookingImported::class,
        fn (BookingImported $event) => $event->bookingId === $booking->id,
    );
});

it('does not duplicate bookings and announces existing ones again on reimport', function () {
    importIcalFixture('airbnb-valid.ics', $this->propertyId);
    $second = importIcalFixture('airbnb-valid.ics', $this->propertyId);

    expect($second->created)->toBeEmpty()
        ->and($second->existing)->toHaveCount(3);

    $this->assertDatabaseCount('bookings', 3);
    $this->assertDatabaseCount('booking_sources', 1);

    Event::assertDispatchedTimes(BookingImported::class, 6);
});

it('rejects a UID already owned by another property without changing its booking or task', function () {
    $originalProperty = icalProperty(['name' => 'Imóvel original fictício']);
    $destinationProperty = icalProperty(['name' => 'Imóvel de destino fictício']);

    importIcalFixture('airbnb-valid.ics', $originalProperty->id);
    $original = Booking::where('external_uid', 'fict-0001@cleancheck.test')->firstOrFail();
    $originalTask = Task::factory()->create([
        'property_id' => $originalProperty->id,
        'booking_id' => $original->id,
    ]);
    $bookingSnapshot = $original->fresh()->getRawOriginal();
    $taskSnapshot = $originalTask->fresh()->getRawOriginal();

    $result = importIcalFixture('airbnb-valid.ics', $destinationProperty->id);

    expect($result->created)->toBeEmpty()
        ->and($result->existing)->toBeEmpty()
        ->and($result->conflicts)->toHaveCount(3)
        ->and($result->conflicts[0]->properties)->toContain([
            'propertyId' => $originalProperty->id,
            'propertyName' => 'Imóvel original fictício',
        ]);

    $this->assertDatabaseCount('bookings', 3);
    $this->assertDatabaseHas('bookings', [
        'id' => $original->id,
        'booking_source_id' => $original->booking_source_id,
        'external_uid' => $original->external_uid,
    ]);
    expect($original->fresh()->getRawOriginal())->toEqual($bookingSnapshot)
        ->and($originalTask->fresh()->getRawOriginal())->toEqual($taskSnapshot);
    Event::assertDispatchedTimes(BookingImported::class, 3);
    $this->assertDatabaseHas('tasks', ['id' => $originalTask->id, 'property_id' => $originalProperty->id]);
    $this->assertDatabaseMissing('bookings', [
        'external_uid' => 'fict-0001@cleancheck.test',
        'booking_source_id' => BookingSource::where('property_id', $destinationProperty->id)->value('id'),
    ]);
    $this->assertDatabaseMissing('tasks', ['property_id' => $destinationProperty->id]);
});

it('keeps importing unrelated events and marks legacy cross-property UIDs as ambiguous', function () {
    $originalProperty = icalProperty(['name' => 'Propriedade legada A']);
    $legacyProperty = icalProperty(['name' => 'Propriedade legada B']);
    $destinationProperty = icalProperty(['name' => 'Propriedade de destino C']);

    importIcalFixture('airbnb-valid.ics', $originalProperty->id);
    $legacyOriginal = Booking::where('external_uid', 'fict-0001@cleancheck.test')->firstOrFail();
    $legacySource = BookingSource::create([
        'property_id' => $legacyProperty->id,
        'channel' => 'legacy',
        'type' => 'file',
        'is_active' => true,
    ]);
    Booking::create([
        'booking_source_id' => $legacySource->id,
        'external_uid' => $legacyOriginal->external_uid,
        'source_check_in_at' => $legacyOriginal->source_check_in_at,
        'source_check_out_at' => $legacyOriginal->source_check_out_at,
        'status' => ReservationStatus::Reserved,
    ]);

    $adapter = new AirbnbAdapter();
    $parsed = $adapter->parseFeed(icalFixture('airbnb-valid.ics'), $destinationProperty->id);
    $newEvent = new ReservationEvent(
        'new-event-for-destination@cleancheck.test',
        $destinationProperty->id,
        'airbnb',
        new DateTimeImmutable('2026-12-10'),
        new DateTimeImmutable('2026-12-12'),
        ReservationStatus::Reserved,
    );
    $mixed = new ParseResult([$parsed->events[0], $newEvent]);

    $result = app(BookingImportService::class)->import($destinationProperty->id, 'airbnb', $mixed);

    expect($result->conflicts)->toHaveCount(1)
        ->and($result->conflicts[0]->properties)->toContain(
            ['propertyId' => $originalProperty->id, 'propertyName' => 'Propriedade legada A'],
            ['propertyId' => $legacyProperty->id, 'propertyName' => 'Propriedade legada B'],
        )
        ->and($result->created)->toHaveCount(1)
        ->and($result->created[0]->external_uid)->toBe('new-event-for-destination@cleancheck.test');

    $this->assertDatabaseHas('bookings', ['id' => $legacyOriginal->id, 'booking_source_id' => $legacyOriginal->booking_source_id]);
    $this->assertDatabaseHas('bookings', ['booking_source_id' => $legacySource->id, 'external_uid' => $legacyOriginal->external_uid]);
    $this->assertDatabaseHas('bookings', ['external_uid' => 'new-event-for-destination@cleancheck.test']);
    $this->assertDatabaseCount('bookings', 5);
});

it('keeps unknown events out of the database', function () {
    $result = importIcalFixture('airbnb-invalid.ics', $this->propertyId);

    expect($result->created)->toHaveCount(1)
        ->and($result->ambiguous)->toHaveCount(1)
        ->and($result->warnings)->toHaveCount(6);

    $this->assertDatabaseCount('bookings', 1);

    Event::assertDispatchedTimes(BookingImported::class, 1);
});

it('records a successful sync run', function () {
    importIcalFixture('airbnb-valid.ics', $this->propertyId);

    $source = BookingSource::first();

    $this->assertDatabaseHas('sync_runs', [
        'booking_source_id' => $source->id,
        'status' => 'success',
        'created_count' => 3,
    ]);
});

it('rolls back a failed import, keeps previous data and dispatches no events for it', function () {
    importIcalFixture('airbnb-valid.ics', $this->propertyId);

    Booking::creating(fn () => throw new RuntimeException('Falha simulada.'));

    expect(fn () => importIcalFixture('airbnb-invalid.ics', $this->propertyId))
        ->toThrow(RuntimeException::class);

    $this->assertDatabaseCount('bookings', 3);
    $this->assertDatabaseMissing('bookings', ['external_uid' => 'fict-inv-0005@cleancheck.test']);
    $this->assertDatabaseHas('sync_runs', ['status' => 'failed']);

    Event::assertDispatchedTimes(BookingImported::class, 3);
});
