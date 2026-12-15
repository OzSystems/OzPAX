<?php

// OzSystems holds every account: sign in and roles. OzPAX only ever has a temporary copy (see
// App\Services\OzSystems\Members), the same way OzBays does.
return [
    'url' => rtrim((string) env('OZSYSTEMS_URL'), '/'),

    // From Sites in OzSystems. The secret must never be committed.
    'client_id' => env('OZSYSTEMS_CLIENT_ID'),
    'client_secret' => env('OZSYSTEMS_CLIENT_SECRET'),

    // Has to match a callback address in OzSystems exactly
    'redirect' => env('OZSYSTEMS_REDIRECT_URI', rtrim((string) env('APP_URL'), '/').'/auth/ozsystems/callback'),

    // With no sync for this long, the copy of the accounts is stale (Members::isStale)
    'stale_after_minutes' => 30,

    // Stop a sync that would remove more people than this - OzSystems is probably missing some
    'max_removed' => env('OZSYSTEMS_MAX_REMOVED', 10),
];
