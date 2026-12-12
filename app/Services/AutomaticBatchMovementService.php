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

                    $age = max(1, $lockedBatch->arrival_date->copy()->startOfDay()->diffInDays($date) + 1);
                    $destination = Station::query()
                        ->where('id', '!=', $lockedBatch->station_id)
                        ->where('min_age_days', '<=', $age)
                        ->where('max_age_days', '>=', $age)
                        ->orderBy('min_age_days')
                        ->lockForUpdate()
                        ->first();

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
