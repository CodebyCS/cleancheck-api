<?php

declare(strict_types=1);

namespace App\Modules\Reservations\Services;

use App\Modules\Reservations\DTO\ImportResult;
use App\Modules\Reservations\DTO\BookingImportConflict;
use App\Modules\Reservations\DTO\ParseResult;
use App\Modules\Reservations\DTO\ParseWarning;
use App\Modules\Reservations\DTO\ReservationEvent;
use App\Modules\Reservations\Enums\IcalWarningCode;
use App\Modules\Reservations\Enums\ReservationStatus;
use App\Modules\Reservations\Events\BookingCancelled;
use App\Modules\Reservations\Events\BookingUpdated;
use App\Modules\Reservations\Events\BookingImported;
use App\Modules\Reservations\Exceptions\IcalFetchException;
use App\Modules\Reservations\Exceptions\InvalidIcalException;
use Illuminate\Support\Facades\Log;
use App\Modules\Reservations\Models\Booking;
use App\Modules\Reservations\Models\BookingSource;
use App\Modules\Reservations\Models\SyncRun;
use Illuminate\Support\Facades\DB;
use Throwable;

final class BookingImportService
{
    public function import(int $propertyId, string $channel, ParseResult $result): ImportResult
    {
        $source = BookingSource::firstOrCreate(
            ['property_id' => $propertyId, 'channel' => $channel, 'type' => 'file'],
            ['is_active' => true],
        );

        return $this->importInto($source, $this->startRun($source), $result);
    }

    public function startRun(BookingSource $source): SyncRun
    {
        return SyncRun::create([
            'booking_source_id' => $source->id,
            'started_at' => now(),
            'status' => 'running',
        ]);
    }

    public function failRun(SyncRun $syncRun, Throwable $e): void
    {
        // Download and calendar errors already carry a message meant for the team.
        $expected = $e instanceof IcalFetchException || $e instanceof InvalidIcalException;

        if (! $expected) {
            // The technical details stay in the log, linked to the run, never in the API response.
            Log::error('iCal sync run failed unexpectedly', [
                'sync_run_id' => $syncRun->id,
                'booking_source_id' => $syncRun->booking_source_id,
                'exception' => $e,
            ]);
        }

        $syncRun->update([
            'status' => 'failed',
            'finished_at' => now(),
            'error_message' => $expected
                ? $e->getMessage()
                : "Erro interno ao importar as reservas. Tente novamente; se repetir, indique à equipa técnica a tentativa #{$syncRun->id}.",
        ]);
    }

    /**
     * Closes runs left as "running" by a process that died (killed, timed out, server restart).
     * Only call it while holding the sync lock of the source: then no other run can be in progress.
     */
    public function closeInterruptedRuns(BookingSource $source): int
    {
        return SyncRun::where('booking_source_id', $source->id)
            ->where('status', 'running')
            ->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_message' => 'Sincronização interrompida antes de terminar.',
            ]);
    }

    public function importInto(
        BookingSource $source,
        SyncRun $syncRun,
        ParseResult $result,
        bool $liveFeed = false,
    ): ImportResult {
        try {
            $importResult = DB::transaction(fn () => $this->persist($source, $result, $liveFeed));
        } catch (Throwable $e) {
            $this->failRun($syncRun, $e);

            throw $e;
        }

        $syncRun->update([
            'status' => 'success',
            'finished_at' => now(),
            'created_count' => count($importResult->created),
            'updated_count' => count($importResult->updated),
            'cancelled_count' => count($importResult->cancelled),
        ]);

        // Existing bookings are announced too, so a reimport recovers any task that failed before.
        foreach (array_merge($importResult->created, $importResult->existing) as $booking) {
            BookingImported::dispatch($booking->id);
        }

        foreach ($importResult->updated as $booking) {
            BookingUpdated::dispatch($booking->id);
        }

        foreach ($importResult->cancelled as $booking) {
            BookingCancelled::dispatch($booking->id);
        }

        return $importResult;
    }

     private function persist(BookingSource $source, ParseResult $result, bool $liveFeed): ImportResult
    {
        $created = [];
        $existing = [];
        $updated = [];
        $ambiguous = [];
        $skipped = [];
        $conflicts = [];

        foreach ($result->events as $event) {
            if ($event->status === ReservationStatus::Unknown) {
                $ambiguous[] = $event;

                continue;
            }

            if ($event->status !== ReservationStatus::Reserved) {
                $skipped[] = $event;

                continue;
            }

            $claim = $this->claimUidForProperty($event->externalUid, (int) $source->property_id);
            if ($claim['conflict']) {
                $conflicts[] = new BookingImportConflict($event->externalUid, $claim['properties']);

                continue;
            }

            $booking = Booking::firstOrCreate(
                [
                    'booking_source_id' => $source->id,
                    'external_uid' => $event->externalUid,
                ],
                [
                    'source_check_in_at' => $event->checkIn,
                    'source_check_out_at' => $event->checkOut,
                    'status' => $event->status,
                ],
            );

            if ($booking->wasRecentlyCreated) {
                $created[] = $booking;
            } elseif ($liveFeed && $this->sourceDatesChanged($booking, $event)) {
                // Only the received dates change; a local adjustment (overridden_*) is kept.
                $booking->update([
                    'source_check_in_at' => $event->checkIn,
                    'source_check_out_at' => $event->checkOut,
                ]);
                $updated[] = $booking;
            } else {
                $existing[] = $booking;
            }
        }

        $cancelled = $liveFeed ? $this->cancelMissing($source, $result) : [];

        return new ImportResult($created, $existing, $ambiguous, $skipped, $result->warnings, $cancelled, $updated, $conflicts);
    }

    /**
     * Reserve a UID globally for the property. The unique UID claim serializes concurrent
     * imports from different sources; legacy multi-property associations are kept ambiguous.
     *
     * @return array{conflict: bool, properties: array<int, array{propertyId: int, propertyName: string|null}>}
     */
    private function claimUidForProperty(string $externalUid, int $propertyId): array
    {
        $associatedProperties = $this->propertiesAlreadyUsingUid($externalUid);
        $claimPropertyId = count($associatedProperties) === 1
            ? $associatedProperties[0]['propertyId']
            : (count($associatedProperties) > 1 ? null : $propertyId);

        DB::table('booking_uid_property_claims')->insertOrIgnore([
            'external_uid' => $externalUid,
            'property_id' => $claimPropertyId,
            'has_conflicting_properties' => count($associatedProperties) > 1,
        ]);

        $claim = DB::table('booking_uid_property_claims')
            ->where('external_uid', $externalUid)
            ->lockForUpdate()
            ->first();

        // Also detect legacy or out-of-band rows added after the claim table was populated.
        $knownPropertyIds = array_column($associatedProperties, 'propertyId');
        if ($claim->property_id !== null) {
            $knownPropertyIds[] = (int) $claim->property_id;
        }
        $knownPropertyIds = array_values(array_unique($knownPropertyIds));
        $conflict = (bool) $claim->has_conflicting_properties
            || $claim->property_id === null
            || (int) $claim->property_id !== $propertyId
            || count($knownPropertyIds) > 1;

        if (count($knownPropertyIds) > 1 && ! $claim->has_conflicting_properties) {
            DB::table('booking_uid_property_claims')
                ->where('external_uid', $externalUid)
                ->update(['property_id' => null, 'has_conflicting_properties' => true]);
        }

        if (! $conflict) {
            return ['conflict' => false, 'properties' => []];
        }

        $propertyIds = $knownPropertyIds;
        if ($propertyIds === []) {
            $propertyIds = array_column($this->propertiesAlreadyUsingUid($externalUid), 'propertyId');
        }

        $propertyNames = DB::table('properties')
            ->whereIn('id', $propertyIds)
            ->get(['id', 'name'])
            ->mapWithKeys(fn ($property) => [(int) $property->id => $property->name])
            ->all();
        sort($propertyIds);
        $properties = array_map(fn (int $id) => [
            'propertyId' => $id,
            'propertyName' => $propertyNames[$id] ?? null,
        ], $propertyIds);

        return ['conflict' => true, 'properties' => $properties];
    }

    /** @return array<int, array{propertyId: int, propertyName: string|null}> */
    private function propertiesAlreadyUsingUid(string $externalUid): array
    {
        return DB::table('bookings')
            ->join('booking_sources', 'booking_sources.id', '=', 'bookings.booking_source_id')
            ->leftJoin('properties', 'properties.id', '=', 'booking_sources.property_id')
            ->where('bookings.external_uid', $externalUid)
            ->select('booking_sources.property_id', 'properties.name')
            ->distinct()
            ->orderBy('booking_sources.property_id')
            ->get()
            ->map(fn ($property) => [
                'propertyId' => (int) $property->property_id,
                'propertyName' => $property->name,
            ])
            ->all();
    }

    private function sourceDatesChanged(Booking $booking, ReservationEvent $event): bool
    {
        return $booking->status === ReservationStatus::Reserved
            && ($booking->source_check_in_at->format('Y-m-d') !== $event->checkIn->format('Y-m-d')
                || $booking->source_check_out_at->format('Y-m-d') !== $event->checkOut->format('Y-m-d'));
    }

    /** @return Booking[] */
    private function cancelMissing(BookingSource $source, ParseResult $result): array
    {
        // An empty feed or an event without UID may be an incomplete read: cancel nothing.
        if ($result->events === [] || $this->hasEventWithoutUid($result)) {
            return [];
        }

        // A UID counts as present even when its event was ignored with a warning.
        $presentUids = array_merge(
            array_map(fn (ReservationEvent $event) => $event->externalUid, $result->events),
            array_filter(array_map(fn (ParseWarning $warning) => $warning->uid, $result->warnings)),
        );

        // Past stays leave the Airbnb feed on their own, so only future check-outs are cancelled.
        $bookings = Booking::where('booking_source_id', $source->id)
            ->where('status', ReservationStatus::Reserved)
            ->whereNotIn('external_uid', $presentUids)
            ->whereDate('source_check_out_at', '>', today())
            ->get();

        foreach ($bookings as $booking) {
            $booking->update(['status' => ReservationStatus::Cancelled]);
        }

        return $bookings->all();
    }

    private function hasEventWithoutUid(ParseResult $result): bool
    {
        foreach ($result->warnings as $warning) {
            if ($warning->code === IcalWarningCode::MissingUid) {
                return true;
            }
        }

        return false;
    }
}
