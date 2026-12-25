<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * The version shown in the footers and on the maps. It comes from the title of the last pull request merged into main
 * with the discord-notify label (.github/workflows/discord-notify.yml), and is kept in storage/app/private.
 */
class SiteVersion
{
    private const FILE = 'version.txt';

    /** Null until the first one is sent. */
    public static function current(): ?string
    {
        return Storage::disk('local')->get(self::FILE) ?: null;
    }

    /** Takes the version from a title: "OzPax Updates - V0.2.0" is 0.2.0. A title without one changes nothing. */
    public static function setFromTitle(string $title): ?string
    {
        if (! preg_match('/\bv(\d+(?:\.\d+){1,2})\b/i', $title, $match)) {
            return null;
        }
        abort_unless(Storage::disk('local')->put(self::FILE, $match[1]), 500, 'The version could not be saved.');

        return $match[1];
    }
}
