<?php

namespace App\Services;

use RuntimeException;

class VatsimClient
{
    public function __construct(private VatsimFeed $feed) {}

    /** @throws RuntimeException if the feed can't be had, so it is never taken for a network with nobody on it */
    public function getData(): ?object
    {
        return $this->feed->get();
    }

    /**
     * @return object[] Pilots with a filed flight plan.
     */
    public function getPilots(): array
    {
        $data = $this->getData();

        if ($data === null || ! isset($data->pilots)) {
            return [];
        }

        return array_values(array_filter($data->pilots, fn ($pilot) => ! empty($pilot->flight_plan)));
    }

    public function searchCallsign(string $callsign, bool $precise): object|array|null
    {
        $data = $this->getData();

        if ($data === null || ! isset($data->controllers)) {
            return $precise ? null : [];
        }

        $controllers = [];

        foreach ($data->controllers as $controller) {
            if ($precise) {
                if ($controller->callsign === $callsign) {
                    return $controller;
                }
            } else {
                $controllerCallsignParts = explode('_', $controller->callsign);
                $callsignParts = explode('_', $callsign);
                if (($controllerCallsignParts[0] === $callsignParts[0]) && (end($controllerCallsignParts) === end($callsignParts))) {
                    $controllers[] = $controller;
                }
            }
        }

        return $precise ? null : $controllers;
    }
}
