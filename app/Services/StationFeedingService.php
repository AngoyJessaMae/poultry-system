<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\FeedingLog;
use App\Models\Station;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class StationFeedingService
{
    public function configFor(Station $station): array
    {
        $config = $station->feedingConfig;
        if ($config) {
            $method = $config->method;
            $times = array_values(array_filter($config->schedule_times ?? []));

            // Older station configuration rows may contain the method but no
            // saved times. Keep those stations usable by applying the normal
            // defaults instead of silently returning zero sessions.
            if ($method === 'unlimited') {
                $times = [];
            } elseif ($times === []) {
                $times = $this->defaultTimesFor($method);
            }

            return [
                'method' => $method,
                'times' => $times,
            ];
        }

        $method = match (strtoupper((string) $station->station_code)) {
            'S1' => 'unlimited',
            'S2' => 'four_times_daily',
            default => 'twice_daily',
        };

        return ['method' => $method, 'times' => $this->defaultTimesFor($method)];
    }

    public function schedulesFor(Batch $batch, Carbon $date): Collection
    {
        $station = $batch->station;
        $maxOffset = Station::feedingMaxOffsetForCode($station->station_code);
        if ($maxOffset !== null) {
            $latestMovement = $batch->movements()
                ->where('to_station_id', $station->id)
                ->latest('moved_at')
                ->first();
            $stationStart = $latestMovement?->moved_at?->copy()->startOfDay()
                ?? $batch->arrival_date->copy()->startOfDay();
            $elapsedDays = $stationStart->diffInDays($date->copy()->startOfDay());
            if ($date->copy()->startOfDay()->lt($stationStart) || $elapsedDays > $maxOffset) {
                return collect();
            }
        }

        $config = $this->configFor($station);

        if ($config['method'] === 'unlimited') {
            return collect([(object) [
                'batch_id' => $batch->id,
                'batch_code' => $batch->batch_code,
                'station_id' => $station->id,
                'date' => $date->toDateString(),
                'scheduled_at' => null,
                'schedule_time' => 'Any time',
                'status' => 'available',
            ]]);
        }

        return collect($config['times'])->map(function (string $time) use ($batch, $station, $date) {
            $scheduledAt = Carbon::parse($date->toDateString() . ' ' . $time);
            $completed = FeedingLog::where('batch_id', $batch->id)
                ->where('station_id', $station->id)
                ->where('scheduled_at', $scheduledAt)
                ->exists();

            return (object) [
                'batch_id' => $batch->id,
                'batch_code' => $batch->batch_code,
                'station_id' => $station->id,
                'date' => $date->toDateString(),
                'scheduled_at' => $scheduledAt,
                'schedule_time' => $scheduledAt->format('g:i A'),
                'status' => $completed ? 'completed' : 'pending',
            ];
        });
    }

    private function defaultTimesFor(string $method): array
    {
        return match ($method) {
            'four_times_daily' => ['07:00', '11:00', '15:00', '19:00'],
            'twice_daily' => ['07:00', '19:00'],
            default => [],
        };
    }
}
