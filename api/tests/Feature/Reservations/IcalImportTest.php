<?php

declare(strict_types=1);

use App\Modules\Reservations\Events\BookingImported;
use App\Models\Task;
use App\Modules\Reservations\Models\Booking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

const ICAL_IMPORT_URL = '/api/reservations/ical/import';

beforeEach(function () {
    Event::fake([BookingImported::class]);

    $this->propertyId = icalProperty()->id;
});

it('imports a valid file and lists the created bookings', function () {
    authenticateApiUser(userWithRole('supervisor'));
    $this->post(ICAL_IMPORT_URL, [
            'file' => icalUpload('airbnb-valid.ics'),
            'property_id' => $this->propertyId,
        ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('propertyId', $this->propertyId)
        ->assertJsonCount(3, 'created')
        ->assertJsonCount(0, 'existing')
        ->assertJsonCount(1, 'skipped')
        ->assertJsonPath('created.0.externalUid', 'fict-0001@cleancheck.test')
        ->assertJsonPath('created.0.checkIn', '2026-10-10')
        ->assertJsonPath('created.0.nights', 4);

    $this->assertDatabaseCount('bookings', 3);

    Event::assertDispatchedTimes(BookingImported::class, 3);
});

it('reports existing bookings when the same file is imported again', function () {
    $user = userWithRole('supervisor');
    $payload = fn () => ['file' => icalUpload('airbnb-valid.ics'), 'property_id' => $this->propertyId];

    authenticateApiUser($user);
    $this->post(ICAL_IMPORT_URL, $payload(), ['Accept' => 'application/json'])
        ->assertOk();

    authenticateApiUser($user);
    $this->post(ICAL_IMPORT_URL, $payload(), ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonCount(0, 'created')
        ->assertJsonCount(3, 'existing');

    $this->assertDatabaseCount('bookings', 3);
});

it('keeps existing and conflicting bookings unchanged while importing a new UID from a mixed calendar', function () {
    $user = userWithRole('supervisor');
    $originalProperty = icalProperty(['name' => 'Imóvel original do calendário misto']);
    $otherProperty = icalProperty(['name' => 'Outro imóvel do calendário misto']);

    $event = static fn (string $uid, string $checkIn, string $checkOut): string => implode("\r\n", [
        'BEGIN:VEVENT',
        "UID:$uid",
        'DTSTAMP:20261201T120000Z',
        "DTSTART;VALUE=DATE:$checkIn",
        "DTEND;VALUE=DATE:$checkOut",
        'SUMMARY:Reserved',
        'END:VEVENT',
    ]);
    $calendar = static fn (string ...$events): string => implode("\r\n", [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//CleanCheck//Mixed Import Test//EN',
        ...$events,
        'END:VCALENDAR',
        '',
    ]);
    $import = function (int $propertyId, string $contents) use ($user) {
        authenticateApiUser($user);

        return $this->post(ICAL_IMPORT_URL, [
            'file' => UploadedFile::fake()->createWithContent('mixed-calendar.ics', $contents),
            'property_id' => $propertyId,
        ], ['Accept' => 'application/json'])->assertOk();
    };

    $originalUid = 'mixed-existing-original@cleancheck.test';
    $conflictingUid = 'mixed-conflicting-other-property@cleancheck.test';
    $newUid = 'mixed-new-valid@cleancheck.test';

    $import($originalProperty->id, $calendar($event($originalUid, '20261210', '20261212')))
        ->assertJsonCount(1, 'created');
    $originalBooking = Booking::where('external_uid', $originalUid)->firstOrFail();
    $originalTask = Task::factory()->create([
        'booking_id' => $originalBooking->id,
        'property_id' => $originalProperty->id,
        'type' => 'checkout_cleaning',
    ]);

    $import($otherProperty->id, $calendar($event($conflictingUid, '20261215', '20261217')))
        ->assertJsonCount(1, 'created');
    $foreignBooking = Booking::where('external_uid', $conflictingUid)->firstOrFail();
    $foreignTask = Task::factory()->create([
        'booking_id' => $foreignBooking->id,
        'property_id' => $otherProperty->id,
        'type' => 'checkout_cleaning',
    ]);

    $originalBookingSnapshot = $originalBooking->fresh()->getRawOriginal();
    $foreignBookingSnapshot = $foreignBooking->fresh()->getRawOriginal();
    $originalTaskSnapshot = $originalTask->fresh()->getRawOriginal();
    $foreignTaskSnapshot = $foreignTask->fresh()->getRawOriginal();
    $bookingCountBeforeReimport = Booking::count();
    $cleaningCountBeforeReimport = Task::where('type', 'checkout_cleaning')->count();

    $import($originalProperty->id, $calendar($event($originalUid, '20261211', '20261213')))
        ->assertJsonCount(0, 'created')
        ->assertJsonCount(1, 'existing');

    expect(Booking::count())->toBe($bookingCountBeforeReimport)
        ->and(Task::where('type', 'checkout_cleaning')->count())->toBe($cleaningCountBeforeReimport);

    $mixedResponse = $import(
        $originalProperty->id,
        $calendar(
            $event($originalUid, '20261212', '20261214'),
            $event($conflictingUid, '20261218', '20261220'),
            $event($newUid, '20261223', '20261225'),
        ),
    )
        ->assertJsonCount(1, 'existing')
        ->assertJsonPath('existing.0.externalUid', $originalUid)
        ->assertJsonCount(1, 'conflicts')
        ->assertJsonPath('conflicts.0.externalUid', $conflictingUid)
        ->assertJsonPath('conflicts.0.code', 'UID_ALREADY_ASSOCIATED_WITH_ANOTHER_PROPERTY')
        ->assertJsonPath('conflicts.0.message', 'Esta reserva já está associada a outro imóvel e não foi importada.')
        ->assertJsonPath('conflicts.0.properties.0.propertyId', $otherProperty->id)
        ->assertJsonPath('conflicts.0.properties.0.propertyName', 'Outro imóvel do calendário misto')
        ->assertJsonCount(1, 'created')
        ->assertJsonPath('created.0.externalUid', $newUid)
        ->assertJsonCount(0, 'updated')
        ->assertJsonCount(0, 'cancelled');

    expect(array_keys($mixedResponse->json('conflicts.0')))->toBe([
        'externalUid',
        'code',
        'message',
        'properties',
    ])->and(array_keys($mixedResponse->json('conflicts.0.properties.0')))->toBe([
        'propertyId',
        'propertyName',
    ]);

    $this->assertDatabaseCount('bookings', 3);
    $this->assertDatabaseCount('tasks', 2);
    $this->assertDatabaseMissing('bookings', [
        'booking_source_id' => $originalBooking->booking_source_id,
        'external_uid' => $conflictingUid,
    ]);
    expect(Booking::where('external_uid', $originalUid)->count())->toBe(1)
        ->and(Booking::where('external_uid', $conflictingUid)->count())->toBe(1)
        ->and(Booking::where('external_uid', $newUid)->count())->toBe(1)
        ->and($originalBooking->fresh()->getRawOriginal())->toEqual($originalBookingSnapshot)
        ->and($foreignBooking->fresh()->getRawOriginal())->toEqual($foreignBookingSnapshot)
        ->and($originalTask->fresh()->getRawOriginal())->toEqual($originalTaskSnapshot)
        ->and($foreignTask->fresh()->getRawOriginal())->toEqual($foreignTaskSnapshot);
});

it('reports when a UID belongs to another property and does not create destination bookings or tasks', function () {
    $user = userWithRole('supervisor');
    $originalProperty = icalProperty(['name' => 'Imóvel de origem fictício']);
    $destinationProperty = icalProperty(['name' => 'Imóvel pedido fictício']);

    authenticateApiUser($user);
    $this->post(ICAL_IMPORT_URL, [
        'file' => icalUpload('airbnb-valid.ics'),
        'property_id' => $originalProperty->id,
    ], ['Accept' => 'application/json'])->assertOk();

    authenticateApiUser($user);
    $this->post(ICAL_IMPORT_URL, [
        'file' => icalUpload('airbnb-valid.ics'),
        'property_id' => $destinationProperty->id,
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonCount(3, 'conflicts')
        ->assertJsonPath('conflicts.0.code', 'UID_ALREADY_ASSOCIATED_WITH_ANOTHER_PROPERTY')
        ->assertJsonPath('conflicts.0.message', 'Esta reserva já está associada a outro imóvel e não foi importada.')
        ->assertJsonPath('conflicts.0.properties.0.propertyId', $originalProperty->id)
        ->assertJsonPath('conflicts.0.properties.0.propertyName', 'Imóvel de origem fictício')
        ->assertJsonCount(0, 'created');

    $this->assertDatabaseCount('bookings', 3);
    $this->assertDatabaseCount('tasks', 0);
    Event::assertDispatchedTimes(BookingImported::class, 3);

    authenticateApiUser($user);
    $this->post(ICAL_IMPORT_URL, [
        'file' => icalUpload('airbnb-valid.ics'),
        'property_id' => $originalProperty->id,
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonCount(3, 'existing')
        ->assertJsonCount(0, 'created')
        ->assertJsonCount(0, 'conflicts');

    $this->assertDatabaseCount('bookings', 3);
    Event::assertDispatchedTimes(BookingImported::class, 6);
});

it('lists ambiguous events and warnings without saving them', function () {
    authenticateApiUser(userWithRole('supervisor'));
    $this->post(ICAL_IMPORT_URL, [
            'file' => icalUpload('airbnb-invalid.ics'),
            'property_id' => $this->propertyId,
        ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonCount(1, 'created')
        ->assertJsonCount(1, 'ambiguous')
        ->assertJsonCount(6, 'warnings')
        ->assertJsonPath('ambiguous.0.rawSummary', 'Manutencao');

    $this->assertDatabaseCount('bookings', 1);
});

it('returns 422, saves nothing and dispatches no events for an invalid file', function () {
    authenticateApiUser(userWithRole('supervisor'));
    $this->post(ICAL_IMPORT_URL, [
            'file' => icalUpload('airbnb-not-vcalendar.ics'),
            'property_id' => $this->propertyId,
        ], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'INVALID_ICAL');

    $this->assertDatabaseCount('bookings', 0);

    Event::assertNotDispatched(BookingImported::class);
});

it('returns 401 without authentication', function () {
    $this->post(ICAL_IMPORT_URL, [
        'file' => icalUpload('airbnb-valid.ics'),
        'property_id' => $this->propertyId,
    ], ['Accept' => 'application/json'])
        ->assertUnauthorized();
});

it('returns 403, saves nothing and dispatches no events for a service provider', function () {
    authenticateApiUser(userWithRole('service_provider'));
    $this->post(ICAL_IMPORT_URL, [
            'file' => icalUpload('airbnb-valid.ics'),
            'property_id' => $this->propertyId,
        ], ['Accept' => 'application/json'])
        ->assertForbidden();

    $this->assertDatabaseCount('bookings', 0);

    Event::assertNotDispatched(BookingImported::class);
});
