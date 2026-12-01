<?php

declare(strict_types=1);

use App\Modules\Reservations\Events\BookingImported;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;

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
