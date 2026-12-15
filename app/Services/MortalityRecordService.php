<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\MortalityRecord;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MortalityRecordService
{
    public function createApprovedRecord(array $data, int $userId): MortalityRecord
    {
        return DB::transaction(function () use ($data, $userId): MortalityRecord {
            $batch = Batch::query()->lockForUpdate()->findOrFail($data['batch_id']);
            if ($batch->status !== 'active') {
                throw new RuntimeException('Mortality can only be recorded for an active batch.');
            }
            if ($batch->current_quantity < $data['count']) {
                throw new RuntimeException('Mortality count cannot be greater than the current batch quantity.');
            }

            $record = MortalityRecord::create(array_merge($data, [
                'user_id' => $userId,
                'station_id' => $batch->station_id,
            ]));

            $totalMortalities = $batch->mortalityRecords()->sum('count');
            $mortalityRate = ($totalMortalities / max(1, $batch->initial_quantity)) * 100;
            if ($mortalityRate > 10) {
                $batch->update([
                    'is_below_expected' => true,
                    'below_expected_reason' => 'High Mortality Rate',
                ]);
            }

            return $record;
        });
    }
}
