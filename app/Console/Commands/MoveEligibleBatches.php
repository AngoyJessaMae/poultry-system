<?php

namespace App\Console\Commands;

use App\Services\AutomaticBatchMovementService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class MoveEligibleBatches extends Command
{
    protected $signature = 'batches:auto-move {--date= : Date to evaluate in YYYY-MM-DD format}';

    protected $description = 'Automatically move active batches to stations matching their age range';

    public function handle(AutomaticBatchMovementService $movementService): int
    {
        $date = $this->option('date')
            ? Carbon::parse($this->option('date'))
            : now();
        $movements = $movementService->moveEligibleBatches($date);

        $this->info("Automatically moved {$movements->count()} batch(es).");

        return self::SUCCESS;
    }
}
