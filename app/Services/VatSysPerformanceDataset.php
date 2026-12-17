<?php

namespace App\Services;

use GuzzleHttp\Client;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Which aircraft types pilots file that vatSys's Australian Performance.xml
 * has no profile for. Run on demand from the console
 * (ConsoleToolsController::checkAircraftTypes); the last result is kept on disk.
 */
class VatSysPerformanceDataset
{
    private const URL = 'https://raw.githubusercontent.com/vatSys/australia-dataset/master/Performance.xml';

    /**
     * Every ICAO type designator the dataset defines a profile for.
     *
     * <Types> lists "ICAO/Wake" entries ("B738/M,B38M/M"), sometimes without
     * the wake suffix.
     *
     * @return array<string, true>
     */
    public function definedTypes(): array
    {
        $body = (string) (new Client)->get(self::URL, ['timeout' => 30])->getBody();

        $xml = simplexml_load_string($body);

        if ($xml === false) {
            throw new RuntimeException('Performance.xml could not be parsed as XML.');
        }

        $types = [];

        foreach ($xml->PerformanceData as $performanceData) {
            foreach (explode(',', (string) $performanceData->Types) as $entry) {
                $entry = trim($entry);

                if ($entry === '') {
                    continue;
                }

                $types[strtok($entry, '/')] = true;
            }
        }

        // No types at all means the format changed: fail rather than report full coverage.
        if ($types === []) {
            throw new RuntimeException('Performance.xml defined no aircraft types - the dataset format has probably changed.');
        }

        return $types;
    }

    /**
     * Diffs the observed types against the live dataset, then persists and
     * returns the result.
     *
     * @param  array<string, int>  $flightCounts  [icao => flights recorded]
     * @return array{checked_at: string, dataset_types: int, observed_types: int, missing: array<int, array{icao: string, flights: int}>}
     */
    public function check(array $flightCounts): array
    {
        $defined = $this->definedTypes();

        $missing = [];

        foreach ($flightCounts as $icao => $flights) {
            if (! isset($defined[$icao])) {
                $missing[] = ['icao' => (string) $icao, 'flights' => $flights];
            }
        }

        $result = [
            'checked_at' => Carbon::now()->toIso8601String(),
            'dataset_types' => count($defined),
            'observed_types' => count($flightCounts),
            'missing' => $missing,
        ];

        file_put_contents($this->resultPath(), json_encode($result, JSON_PRETTY_PRINT));

        return $result;
    }

    /**
     * The last run's persisted result, or null if the check has never run.
     *
     * @return array{checked_at: string, dataset_types: int, observed_types: int, missing: array<int, array{icao: string, flights: int}>}|null
     */
    public function lastCheck(): ?array
    {
        $path = $this->resultPath();

        return is_file($path) ? json_decode(file_get_contents($path), true) : null;
    }

    private function resultPath(): string
    {
        return storage_path('app/vatsys-performance-check.json');
    }
}
