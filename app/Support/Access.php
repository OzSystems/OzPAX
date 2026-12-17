<?php

namespace App\Support;

/**
 * The OzPAX attributes, given to roles in OzSystems (OzPAX group). Each name must match OzSystems exactly. A Lead
 * Developer holds every one of them, as in OzSystems (AppServiceProvider). Anything not listed here is open to
 * everyone (the maps, with counts, seat gauges and More stats) or to anyone signed in (My stats).
 */
final class Access
{
    /**
     * On the live map: the "Open a random passenger" links in airport popups, and "Visualise all options" in a
     * waiting passenger's panel (/flights/live/airports/{icao}/random-passenger, /flights/live/passengers/{id}/options).
     */
    public const EXPLORE_PASSENGERS = 'OzPAX Live Map: Explore Passengers';

    /**
     * In the console: the boarding-lock list on the console home, each passenger's page, each boarding decision's
     * page - and on the live map, the "Why they boarded what they did" link in a passenger's panel.
     */
    public const VIEW_DECISIONS = 'OzPAX Console: View Passenger Decisions';

    /**
     * The console's reports: Itinerary viability, Page visits, Airport changes, Aircraft types (and its
     * Performance.xml check, which only reads) and International airports. View only.
     */
    public const VIEW_REPORTS = 'OzPAX Console: View Reports';

    /**
     * Every console button that changes data for everyone: Generate itineraries, Clear all itineraries, Reclassify
     * VATPAC airports, Purge old stranded passengers, Preview / Recalculate all flights, Add international airports.
     */
    public const ADMIN = 'OzPAX Console: Admin';

    /** Not an attribute: holding any console attribute opens the console (its home and the Console link). */
    public const OPEN_CONSOLE = 'open console';

    public const CONSOLE_ATTRIBUTES = [self::VIEW_DECISIONS, self::VIEW_REPORTS, self::ADMIN];
}
