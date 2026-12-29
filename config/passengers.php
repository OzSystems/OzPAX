<?php

return [

    // The first day passengers were carried. My stats says there is no data before it.
    'recorded_since' => '2026-08-24',

    // Most flights a trip may take, in routing and in boarding (a passenger
    // who has flown max_hops - 1 times only boards a flight to their
    // destination). Must match the largest key in hop_distribution.
    'max_hops' => 3,

    // Airports quieter than this tier are never used as a stop, only as an
    // origin or destination.
    'hop_min_tier' => 4,

    // Every leg of a connecting route needs at least this many flights in the
    // trailing window; a leg seen once or twice isn't one a passenger could catch.
    'min_connection_flights' => 10,

    // Flights (that way only) a route needs for direct trips to be generated.
    // Lower than min_connection_flights because a direct trip needs one flight
    // to turn up before expiry, a connecting one two.
    'min_direct_flights' => 5,

    // With this many direct flights on record, passengers wait for a direct
    // flight rather than connect. Tier 1 to Tier 1 always waits.
    'direct_flight_threshold' => 40,

    // Most passengers waiting at any one airport, by its tier.
    'tier_caps' => [
        1 => 9000,
        2 => 2000,
        3 => 1250,
        4 => 100,
        5 => 50,
    ],

    // Most active passengers network-wide.
    'global_cap' => 60000,

    // Origin weight multiplier by tier, applied per draw. Only the ratios
    // matter. Tier 5 is most airports, so it's kept low.
    'origin_tier_chance' => [
        1 => 0.40,
        2 => 0.30,
        3 => 0.25,
        4 => 0.04,
        5 => 0.01,
    ],

    // Share of new trips needing 1, 2 or 3 flights. Keys run 1..max_hops; a
    // bucket an origin has nothing in is skipped.
    'hop_distribution' => [
        1 => 0.85,
        2 => 0.10,
        3 => 0.05,
    ],

    // Destination weight multiplier by tier. Lower a tier taking too large a share.
    'destination_tier_weight' => [
        1 => 0.5,
        2 => 0.25,
        3 => 0.20,
        4 => 0.04,
        5 => 0.01,
    ],

    // Exponent (0-1) on a destination's traffic score: lower spreads trips
    // more evenly, 1 follows traffic exactly. At 0.35 a 600-flight route is
    // about 1.3x as likely as a 300-flight one.
    'destination_score_exponent' => 0.35,

    // Draws per generation run (the job runs hourly, despite the name). A draw
    // on a full airport is used up, not redrawn.
    'daily_generation_target' => 1000,

    // Shortest trip, origin to destination, in nm.
    'min_itinerary_distance_nm' => 110,

    // Shortest flight added to the traffic graph, in nm.
    'min_flight_distance_nm' => 110,

    // Airport name fragments that exclude it from trips. "hospital" catches helipads.
    'excluded_aerodrome_name_patterns' => ['heliport', 'helipad', 'helistop', 'hospital'],

    // Days without moving before a waiting passenger is stranded.
    'expiry_days' => 7,

    // Days after their trip ends that passengers who never flew are deleted
    // (never sooner than stranding_dampening_window_days).
    'purge_unflown_after_days' => 14,

    // Window for cutting an airport's share of new passengers by the share of
    // its waits that ended stranded (floor 10%).
    'stranding_dampening_window_days' => 14,

    // Good outcomes added to every airport's count above, so a few strandings
    // at a quiet field aren't read as everyone stuck.
    'stranding_dampening_prior' => 20,

    // Hours a connecting passenger waits before being seated alongside direct ones.
    'connection_priority_after_hours' => 72,

    // Minutes before filed departure that boarding locks, if it hasn't already.
    'boarding_lock_minutes_before_deptime' => 10,

    // Groundspeed (kt) above which a parked aircraft is pushing back or
    // taxiing, which locks boarding. Just above a parked aircraft's jitter.
    'taxi_groundspeed_kt' => 3,

    // Minutes a landed aircraft must be stationary before its passengers get off.
    'deboard_after_stationary_minutes' => 3,

    // Minutes a pilot can be off the network and carry on the same flight.
    // After that, anyone on board goes back to where they boarded, or gets off if it had landed.
    'reconnect_grace_minutes' => 8,

    // Cache store the live map's answers are shared in for a few seconds. File, as the flights answer can be large.
    'live_map_cache_store' => env('LIVE_MAP_CACHE_STORE', 'file'),

    // Days the decision console keeps its records.
    'decision_log_days' => 3,

    // Days the console's activity page keeps what jobs and admin buttons reported.
    'activity_log_days' => 30,

    // Passengers for VATSIM events in the division (GenerateEventPassengers, hourly at :23).
    'events' => [
        'division' => 'PAC',
        // Passengers start appearing this long before the start, building up every 15 minutes until boarding opens.
        'generate_hours_before' => 6,
        // They can board from this long before the start...
        'board_minutes_before' => 30,
        // ...until this long after the end, when any still on the ground are cancelled.
        'cancel_hours_after' => 6,
        // Passengers per direct trip (one direction) for a 3-hour event, by the quieter airport's tier. Scaled
        // by the event's length (half to double).
        'trip_target_by_tier' => [1 => 2000, 2 => 1000, 3 => 500, 4 => 100, 5 => 50],
        // An event with no routes listed and more airports than this only gets trips to and from its busiest
        // airport, not every pair (8 airports would be 56 trips).
        'max_all_pairs_airports' => 6,
        // A one-airport event: trips out to, and in from, at most this many of its busiest routes each way.
        'single_airport_routes' => 6,
        // From boarding open until the end, this share of the passengers who have left each trip (boarded or flown)
        // are made again: 0 never tops up, 1 keeps every trip at its target. 0.5 replaces every second one.
        'replenish' => 0.5,
        // Most event passengers under way at once, across every event. Separate from global_cap and tier_caps.
        'cap' => 20000,
    ],

    'name_pool' => [
        // Names to keep in the shared pool, so two travellers rarely share one.
        'target' => 100000,
        // randomuser.me's maximum per request.
        'batch_size' => 5000,
    ],

];
