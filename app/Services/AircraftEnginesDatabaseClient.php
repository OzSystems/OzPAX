<?php

namespace App\Services;

use App\Models\ActivityLog;
use GuzzleHttp\Client;

/**
 * Certified maximum seats per ICAO type, from The-CFR-Project's
 * AircraftEnginesDatabase CSV on GitHub, cached to disk.
 */
class AircraftEnginesDatabaseClient
{
    private const CSV_URL = 'https://raw.githubusercontent.com/The-CFR-Project/AircraftEnginesDatabase/main/aircraft_engines.csv';

    private const CACHE_MAX_AGE_DAYS = 7;

    // ICAO's "no type designator", used in the dataset for unrelated one-offs.
    private const UNASSIGNED_TYPE_PLACEHOLDER = 'ZZZZ';

    /** @var array<string, int>|null */
    private ?array $maxSeatsByType = null;

    /**
     * Certified maximum seats for a type such as 'B738', or null if unknown.
     */
    public function maxSeatsFor(string $icaoType): ?int
    {
        return $this->maxSeatsByType()[$icaoType] ?? null;
    }

    /**
     * @return array<string, int>
     */
    private function maxSeatsByType(): array
    {
        return $this->maxSeatsByType ??= $this->parse($this->raw());
    }

    private function raw(): string
    {
        $path = storage_path('app/aircraft-engines-database.csv');
        $isStale = ! is_file($path) || filemtime($path) < now()->subDays(self::CACHE_MAX_AGE_DAYS)->timestamp;

        if ($isStale) {
            try {
                file_put_contents($path, (string) (new Client)->get(self::CSV_URL)->getBody());
            } catch (\Throwable $e) {
                if (! is_file($path)) {
                    ActivityLog::record('AircraftEnginesDatabaseClient', 'Fetch failed and no cached copy exists - '.$e->getMessage(), [], 'error');

                    return '';
                }

                ActivityLog::record('AircraftEnginesDatabaseClient', 'Refresh failed, serving stale cached copy - '.$e->getMessage(), [], 'warning');
            }
        }

        return is_file($path) ? file_get_contents($path) : '';
    }

    /**
     * @return array<string, int>
     */
    private function parse(string $csv): array
    {
        if ($csv === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($csv));
        $header = str_getcsv(array_shift($lines));

        $typeCol = array_search('aircraft_type', $header, true);
        $seatsCol = array_search('max_seats', $header, true);

        if ($typeCol === false || $seatsCol === false) {
            ActivityLog::record('AircraftEnginesDatabaseClient', 'Expected columns not found in CSV header', [], 'error');

            return [];
        }

        $seats = [];

        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }

            $row = str_getcsv($line);
            $type = $row[$typeCol] ?? null;
            $count = (int) ($row[$seatsCol] ?? 0);

            if ($type === null || $type === '' || $type === self::UNASSIGNED_TYPE_PLACEHOLDER || $count <= 0) {
                continue;
            }

            // A type spans many rows (VIP conversions, typos), so the median
            // is taken later rather than the max.
            $seats[$type][] = $count;
        }

        return array_map([$this, 'median'], $seats);
    }

    /**
     * @param  int[]  $values
     */
    private function median(array $values): int
    {
        sort($values);
        $count = count($values);
        $mid = intdiv($count, 2);

        return $count % 2 === 0
            ? (int) round(($values[$mid - 1] + $values[$mid]) / 2)
            : $values[$mid];
    }
}
