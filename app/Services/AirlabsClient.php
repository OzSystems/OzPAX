<?php

namespace App\Services;

use App\Models\ActivityLog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

class AirlabsClient
{
    protected Client $client;

    protected ?string $logon;

    public function __construct()
    {
        // Via config, not env() directly - env() returns null once
        // `php artisan config:cache` has run, silently disabling Airlabs.
        $this->logon = config('services.airlabs.key');

        $this->client = new Client([
            'base_uri' => 'https://airlabs.co/api/v9/',
            'timeout' => 15,
        ]);
    }

    public function hasApiKey(): bool
    {
        return ! empty($this->logon);
    }

    // Run the script to register RCLOPS as a connected station on Hoppie
    public function connectData($icao)
    {
        try {
            $response = $this->client->get('airports', [
                'query' => [
                    'icao_code' => $icao,
                    'api_key' => $this->logon,
                ],
            ]);

            $data = json_decode($response->getBody()->getContents(), true);

            return $data['response'][0] ?? null;

        } catch (GuzzleException $e) {
            ActivityLog::record('AirlabsClient', "Failed to fetch airport data for {$icao} - ".$e->getMessage(), [], 'error');

            return false;
        }
    }
}
