<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Station extends Model
{
    use HasFactory;

    public const ALLOWED_CODES = ['S1', 'S2', 'S3'];

    public const FEED_TYPES = [
        'S1' => 'Starter',
        'S2' => 'Booster',
        'S3' => 'Finisher',
    ];

    /**
     * Feeding windows are expressed as elapsed days from the batch arrival date.
     * The first window intentionally includes arrival day through day 7 so a
     * batch created on Dec 15 remains visible through Dec 22.
     */
    public const FEEDING_WINDOWS = [
        'S1' => [0, 7],
        'S2' => [8, 28],
        'S3' => [29, 58],
    ];

    public const FEEDING_MAX_OFFSETS = [
        'S1' => 7,
        'S2' => 20,
        'S3' => 29,
    ];

    public static function feedingMaxOffsetForCode(?string $stationCode): ?int
    {
        return self::FEEDING_MAX_OFFSETS[strtoupper((string) $stationCode)] ?? null;
    }

    public static function feedingWindowForCode(?string $stationCode): ?array
    {
        return self::FEEDING_WINDOWS[strtoupper((string) $stationCode)] ?? null;
    }

    public static function feedingStationCodeForElapsedDays(int $elapsedDays): ?string
    {
        foreach (self::FEEDING_WINDOWS as $code => [$start, $end]) {
            if ($elapsedDays >= $start && $elapsedDays <= $end) {
                return $code;
            }
        }

        return null;
    }

    protected $fillable = [
        'station_code',
        'name',
        'capacity',
        'min_age_days',
        'max_age_days',
        'description',
    ];

    public function batches(): HasMany
    {
        return $this->hasMany(Batch::class);
    }

    public function feedingConfig(): HasOne
    {
        return $this->hasOne(StationFeedingConfig::class);
    }

    public function getRequiredFeedTypeAttribute(): ?string
    {
        return self::FEED_TYPES[strtoupper((string) $this->station_code)] ?? null;
    }

    public function getOccupiedCapacityAttribute(): int
    {
        $batches = $this->relationLoaded('batches')
            ? $this->batches
            : $this->batches()->get();

        return (int) $batches
            ->where('status', 'active')
            ->sum('current_quantity');
    }

    public function getAvailableCapacityAttribute(): int
    {
        return max(0, (int) $this->capacity - $this->occupied_capacity);
    }
}
