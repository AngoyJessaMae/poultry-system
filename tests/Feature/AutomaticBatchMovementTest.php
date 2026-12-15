<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\BatchMovement;
use App\Models\Station;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AutomaticBatchMovementTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_batch_moves_to_the_station_matching_its_age(): void
    {
        $creator = \App\Models\User::factory()->create(['role' => 'worker']);
        $s1 = Station::create(['station_code' => 'S1', 'name' => 'Starter', 'capacity' => 500, 'min_age_days' => 1, 'max_age_days' => 10]);
        $s2 = Station::create(['station_code' => 'S2', 'name' => 'Grower', 'capacity' => 500, 'min_age_days' => 11, 'max_age_days' => 20]);
        $batch = Batch::create([
            'batch_code' => 'AUTO-MOVE-1', 'station_id' => $s1->id, 'created_by' => $creator->id,
            'arrival_date' => '2026-12-02', 'initial_quantity' => 100, 'current_quantity' => 100,
            'initial_weight_grams' => 45, 'feeding_method' => 'unlimited', 'status' => 'active',
        ]);

        $this->artisan('batches:auto-move', ['--date' => '2026-12-13'])->assertExitCode(0);

        $this->assertSame($s2->id, $batch->fresh()->station_id);
        $this->assertSame('four_times_daily', $batch->fresh()->feeding_method);
        $this->assertDatabaseHas('batch_movements', [
            'batch_id' => $batch->id, 'from_station_id' => $s1->id,
            'to_station_id' => $s2->id, 'quantity' => 100, 'user_id' => null,
        ]);
        $this->assertSame(0, $s1->fresh()->occupied_capacity);
        $this->assertSame(100, $s2->fresh()->occupied_capacity);
    }

    public function test_batch_stays_put_when_the_next_station_is_full(): void
    {
        $creator = \App\Models\User::factory()->create(['role' => 'worker']);
        $s1 = Station::create(['station_code' => 'S1', 'name' => 'Starter', 'capacity' => 500, 'min_age_days' => 1, 'max_age_days' => 10]);
        $s2 = Station::create(['station_code' => 'S2', 'name' => 'Grower', 'capacity' => 100, 'min_age_days' => 11, 'max_age_days' => 20]);
        Batch::create([
            'batch_code' => 'S2-FULL', 'station_id' => $s2->id, 'created_by' => $creator->id,
            'arrival_date' => '2026-12-02', 'initial_quantity' => 100, 'current_quantity' => 100,
            'initial_weight_grams' => 45, 'feeding_method' => 'four_times_daily', 'status' => 'active',
        ]);
        $batch = Batch::create([
            'batch_code' => 'AUTO-MOVE-2', 'station_id' => $s1->id, 'created_by' => $creator->id,
            'arrival_date' => '2026-12-02', 'initial_quantity' => 50, 'current_quantity' => 50,
            'initial_weight_grams' => 45, 'feeding_method' => 'unlimited', 'status' => 'active',
        ]);

        $this->artisan('batches:auto-move', ['--date' => '2026-12-13'])->assertExitCode(0);

        $this->assertSame($s1->id, $batch->fresh()->station_id);
        $this->assertDatabaseMissing('batch_movements', ['batch_id' => $batch->id]);
    }

    public function test_s1_batch_moves_after_the_seven_day_feeding_window(): void
    {
        $creator = \App\Models\User::factory()->create(['role' => 'worker']);
        $s1 = Station::create(['station_code' => 'S1', 'name' => 'Starter', 'capacity' => 500, 'min_age_days' => 1, 'max_age_days' => 10]);
        $s2 = Station::create(['station_code' => 'S2', 'name' => 'Grower', 'capacity' => 500, 'min_age_days' => 11, 'max_age_days' => 20]);
        $batch = Batch::create([
            'batch_code' => 'S1-WINDOW-MOVE', 'station_id' => $s1->id, 'created_by' => $creator->id,
            'arrival_date' => '2026-12-15', 'initial_quantity' => 100, 'current_quantity' => 100,
            'initial_weight_grams' => 45, 'feeding_method' => 'unlimited', 'status' => 'active',
        ]);

        $this->artisan('batches:auto-move', ['--date' => '2026-12-22'])->assertExitCode(0);
        $this->assertSame($s1->id, $batch->fresh()->station_id);

        $this->artisan('batches:auto-move', ['--date' => '2026-12-23'])->assertExitCode(0);
        $this->assertSame($s2->id, $batch->fresh()->station_id);
    }
}
