<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\BatchMovement;
use App\Models\Station;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AutomaticBatchMovementService
{
    public function __construct(private readonly StationFeedingService $feedingService)
    {
    }

    /**
     * Move active batches to the station whose age range contains their age.
     * Batches remain in place when no matching station exists or the destination
     * does not have enough capacity.
     */
    public function moveEligibleBatches(?Carbon $date = null): Collection
    {
        $date = ($date ?? now())->copy()->startOfDay();
        $moved = collect();

        Batch::query()
            ->where('status', 'active')
            ->with('station')
            ->orderBy('id')
            ->each(function (Batch $batch) use ($date, $moved): void {
                $movement = DB::transaction(function () use ($batch, $date): ?BatchMovement {
                    $lockedBatch = Batch::query()->lockForUpdate()->with('station')->find($batch->id);
                    if (! $lockedBatch || $lockedBatch->status !== 'active' || ! $lockedBatch->station) {
                        return null;
                    }

                    $elapsedDays = $lockedBatch->arrival_date->copy()->startOfDay()->diffInDays($date);
                    $targetCode = Station::feedingStationCodeForElapsedDays($elapsedDays);
                    $currentCode = strtoupper((string) $lockedBatch->station->station_code);
                    $stationOrder = array_flip(Station::ALLOWED_CODES);
                    if (array_key_exists($currentCode, $stationOrder)) {
                        if ($targetCode === null || $stationOrder[$targetCode] <= $stationOrder[$currentCode]) {
                            return null;
                        }
                    }
                    $destinationQuery = Station::query()->where('id', '!=', $lockedBatch->station_id);

                    if ($targetCode) {
                        $destinationQuery->where('station_code', $targetCode);
                    } else {
                        // Preserve age-range behavior for legacy/custom stations.
                        $age = max(1, $elapsedDays + 1);
                        $destinationQuery
                            ->where('min_age_days', '<=', $age)
                            ->where('max_age_days', '>=', $age)
                            ->orderBy('min_age_days');
                    }

                    $destination = $destinationQuery->lockForUpdate()->first();

                    if (! $destination) {
                        return null;
                    }

                    $occupied = $destination->batches()
                        ->where('status', 'active')
                        ->sum('current_quantity');
                    if ($occupied + (int) $lockedBatch->current_quantity > (int) $destination->capacity) {
                        return null;
                    }

                    $lockedBatch->update([
                        'station_id' => $destination->id,
                        'feeding_method' => $this->feedingService->configFor($destination)['method'],
                    ]);

                    return BatchMovement::query()
                        ->where('batch_id', $lockedBatch->id)
                        ->where('to_station_id', $destination->id)
                        ->latest('id')
                        ->first();
                });

                if ($movement) {
                    $moved->push($movement);
                }
            });

        return $moved;
    }
}
