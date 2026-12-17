<?php

namespace App\Support;

use App\Models\Airport;
use App\Models\InternationalDestination;

/**
 * The standard list of international destinations: overseas airports with scheduled passenger flights to Australia
 * (nonstop, unless 'nonstop' is false - a long-standing hub reached with one stop, kept so far-off traffic has
 * somewhere sensible to snap to). An overseas airport filed on VATSIM is rerouted to the nearest of these
 * (InternationalDestinationRouter). Added from the console's international airports page, or by
 * InternationalDestinationSeeder; one already in VATPAC is never added.
 *
 * Coordinates are only used to create an airport we don't have yet - real VATSpy data is never overwritten.
 */
final class InternationalAirports
{
    public const REGIONS = [
        'nz' => 'New Zealand',
        'pacific' => 'Pacific',
        'sea' => 'South-East Asia',
        'east_asia' => 'East Asia',
        'south_asia' => 'South Asia',
        'middle_east' => 'Middle East',
        'europe' => 'Europe',
        'americas' => 'Americas',
        'africa' => 'Africa',
    ];

    /** @var list<array{icao: string, name: string, region: string, lat: float, lon: float, nonstop?: bool}> */
    public const LIST = [
        ['icao' => 'NZAA', 'name' => 'Auckland', 'region' => 'nz', 'lat' => -37.0082, 'lon' => 174.7850],
        ['icao' => 'NZCH', 'name' => 'Christchurch', 'region' => 'nz', 'lat' => -43.4894, 'lon' => 172.5322],
        ['icao' => 'NZWN', 'name' => 'Wellington', 'region' => 'nz', 'lat' => -41.3272, 'lon' => 174.8053],
        ['icao' => 'NZQN', 'name' => 'Queenstown', 'region' => 'nz', 'lat' => -45.0211, 'lon' => 168.7392],
        ['icao' => 'NZDN', 'name' => 'Dunedin', 'region' => 'nz', 'lat' => -45.9281, 'lon' => 170.1983],

        ['icao' => 'NFFN', 'name' => 'Nadi', 'region' => 'pacific', 'lat' => -17.7554, 'lon' => 177.4434],
        ['icao' => 'NFNA', 'name' => 'Suva Nausori', 'region' => 'pacific', 'lat' => -18.0433, 'lon' => 178.5592],
        ['icao' => 'NWWW', 'name' => 'Nouméa La Tontouta', 'region' => 'pacific', 'lat' => -22.0146, 'lon' => 166.2130],
        ['icao' => 'NVVV', 'name' => 'Port Vila Bauerfield', 'region' => 'pacific', 'lat' => -17.6993, 'lon' => 168.3198],
        ['icao' => 'NVSS', 'name' => 'Espiritu Santo Pekoa', 'region' => 'pacific', 'lat' => -15.5050, 'lon' => 167.2197],
        ['icao' => 'NSFA', 'name' => 'Apia Faleolo', 'region' => 'pacific', 'lat' => -13.8300, 'lon' => -172.0083],
        ['icao' => 'NFTF', 'name' => 'Nuku’alofa Fua’amotu', 'region' => 'pacific', 'lat' => -21.2412, 'lon' => -175.1497],
        ['icao' => 'NCRG', 'name' => 'Rarotonga', 'region' => 'pacific', 'lat' => -21.2027, 'lon' => -159.8057],
        ['icao' => 'AYPY', 'name' => 'Port Moresby Jacksons', 'region' => 'pacific', 'lat' => -9.4434, 'lon' => 147.2200],
        ['icao' => 'AGGH', 'name' => 'Honiara', 'region' => 'pacific', 'lat' => -9.4280, 'lon' => 160.0548],
        ['icao' => 'ANYN', 'name' => 'Nauru', 'region' => 'pacific', 'lat' => -0.5472, 'lon' => 166.9191],
        ['icao' => 'NGTA', 'name' => 'Tarawa Bonriki', 'region' => 'pacific', 'lat' => 1.3816, 'lon' => 173.1470],
        ['icao' => 'WPDL', 'name' => 'Dili', 'region' => 'pacific', 'lat' => -8.5465, 'lon' => 125.5247],

        ['icao' => 'WSSS', 'name' => 'Singapore Changi', 'region' => 'sea', 'lat' => 1.3644, 'lon' => 103.9915],
        ['icao' => 'WMKK', 'name' => 'Kuala Lumpur', 'region' => 'sea', 'lat' => 2.7456, 'lon' => 101.7099],
        ['icao' => 'WBSB', 'name' => 'Brunei', 'region' => 'sea', 'lat' => 4.9442, 'lon' => 114.9284],
        ['icao' => 'WIII', 'name' => 'Jakarta Soekarno-Hatta', 'region' => 'sea', 'lat' => -6.1256, 'lon' => 106.6559],
        ['icao' => 'WADD', 'name' => 'Bali Denpasar', 'region' => 'sea', 'lat' => -8.7482, 'lon' => 115.1670],
        ['icao' => 'VTBS', 'name' => 'Bangkok Suvarnabhumi', 'region' => 'sea', 'lat' => 13.6900, 'lon' => 100.7501],
        ['icao' => 'VTBD', 'name' => 'Bangkok Don Mueang', 'region' => 'sea', 'lat' => 13.9126, 'lon' => 100.6068],
        ['icao' => 'VTSP', 'name' => 'Phuket', 'region' => 'sea', 'lat' => 8.1132, 'lon' => 98.3169],
        ['icao' => 'VVTS', 'name' => 'Ho Chi Minh City Tan Son Nhat', 'region' => 'sea', 'lat' => 10.8188, 'lon' => 106.6520],
        ['icao' => 'VVNB', 'name' => 'Hanoi Noi Bai', 'region' => 'sea', 'lat' => 21.2212, 'lon' => 105.8072],
        ['icao' => 'RPLL', 'name' => 'Manila Ninoy Aquino', 'region' => 'sea', 'lat' => 14.5086, 'lon' => 121.0198],

        ['icao' => 'VHHH', 'name' => 'Hong Kong', 'region' => 'east_asia', 'lat' => 22.3080, 'lon' => 113.9185],
        ['icao' => 'RCTP', 'name' => 'Taipei Taoyuan', 'region' => 'east_asia', 'lat' => 25.0777, 'lon' => 121.2328],
        ['icao' => 'RJAA', 'name' => 'Tokyo Narita', 'region' => 'east_asia', 'lat' => 35.7647, 'lon' => 140.3864],
        ['icao' => 'RJTT', 'name' => 'Tokyo Haneda', 'region' => 'east_asia', 'lat' => 35.5494, 'lon' => 139.7798],
        ['icao' => 'RJBB', 'name' => 'Osaka Kansai', 'region' => 'east_asia', 'lat' => 34.4273, 'lon' => 135.2441],
        ['icao' => 'RKSI', 'name' => 'Seoul Incheon', 'region' => 'east_asia', 'lat' => 37.4602, 'lon' => 126.4407],
        ['icao' => 'ZSPD', 'name' => 'Shanghai Pudong', 'region' => 'east_asia', 'lat' => 31.1443, 'lon' => 121.8083],
        ['icao' => 'ZGGG', 'name' => 'Guangzhou Baiyun', 'region' => 'east_asia', 'lat' => 23.3924, 'lon' => 113.2988],
        ['icao' => 'ZGSZ', 'name' => 'Shenzhen Bao’an', 'region' => 'east_asia', 'lat' => 22.6393, 'lon' => 113.8107],
        ['icao' => 'ZUTF', 'name' => 'Chengdu Tianfu', 'region' => 'east_asia', 'lat' => 30.3192, 'lon' => 104.4450],
        ['icao' => 'ZSAM', 'name' => 'Xiamen Gaoqi', 'region' => 'east_asia', 'lat' => 24.5440, 'lon' => 118.1277],
        ['icao' => 'ZBAA', 'name' => 'Beijing Capital', 'region' => 'east_asia', 'lat' => 40.0801, 'lon' => 116.5846],

        ['icao' => 'VIDP', 'name' => 'Delhi Indira Gandhi', 'region' => 'south_asia', 'lat' => 28.5665, 'lon' => 77.1031],
        ['icao' => 'VOBL', 'name' => 'Bengaluru Kempegowda', 'region' => 'south_asia', 'lat' => 13.1986, 'lon' => 77.7066],
        ['icao' => 'VCBI', 'name' => 'Colombo Bandaranaike', 'region' => 'south_asia', 'lat' => 7.1808, 'lon' => 79.8841],

        ['icao' => 'OMDB', 'name' => 'Dubai', 'region' => 'middle_east', 'lat' => 25.2532, 'lon' => 55.3657],
        ['icao' => 'OMAA', 'name' => 'Abu Dhabi Zayed', 'region' => 'middle_east', 'lat' => 24.4330, 'lon' => 54.6511],
        ['icao' => 'OTHH', 'name' => 'Doha Hamad', 'region' => 'middle_east', 'lat' => 25.2731, 'lon' => 51.6081],

        ['icao' => 'EGLL', 'name' => 'London Heathrow', 'region' => 'europe', 'lat' => 51.4700, 'lon' => -0.4543],
        ['icao' => 'LFPG', 'name' => 'Paris Charles de Gaulle', 'region' => 'europe', 'lat' => 49.0097, 'lon' => 2.5479],
        ['icao' => 'LIRF', 'name' => 'Rome Fiumicino', 'region' => 'europe', 'lat' => 41.8003, 'lon' => 12.2389],
        ['icao' => 'EHAM', 'name' => 'Amsterdam Schiphol', 'region' => 'europe', 'lat' => 52.3105, 'lon' => 4.7683, 'nonstop' => false],
        ['icao' => 'EDDF', 'name' => 'Frankfurt am Main', 'region' => 'europe', 'lat' => 50.0379, 'lon' => 8.5622, 'nonstop' => false],

        ['icao' => 'KLAX', 'name' => 'Los Angeles', 'region' => 'americas', 'lat' => 33.9416, 'lon' => -118.4085],
        ['icao' => 'KSFO', 'name' => 'San Francisco', 'region' => 'americas', 'lat' => 37.6213, 'lon' => -122.3790],
        ['icao' => 'KDFW', 'name' => 'Dallas/Fort Worth', 'region' => 'americas', 'lat' => 32.8998, 'lon' => -97.0403],
        ['icao' => 'KIAH', 'name' => 'Houston George Bush', 'region' => 'americas', 'lat' => 29.9902, 'lon' => -95.3368],
        ['icao' => 'PHNL', 'name' => 'Honolulu Daniel K. Inouye', 'region' => 'americas', 'lat' => 21.3187, 'lon' => -157.9224],
        ['icao' => 'CYVR', 'name' => 'Vancouver', 'region' => 'americas', 'lat' => 49.1947, 'lon' => -123.1792],
        ['icao' => 'SCEL', 'name' => 'Santiago Arturo Merino Benítez', 'region' => 'americas', 'lat' => -33.3930, 'lon' => -70.7858],
        ['icao' => 'KJFK', 'name' => 'New York JFK', 'region' => 'americas', 'lat' => 40.6413, 'lon' => -73.7781, 'nonstop' => false],
        ['icao' => 'SBGR', 'name' => 'São Paulo Guarulhos', 'region' => 'americas', 'lat' => -23.4356, 'lon' => -46.4731, 'nonstop' => false],

        ['icao' => 'FAOR', 'name' => 'Johannesburg O. R. Tambo', 'region' => 'africa', 'lat' => -26.1392, 'lon' => 28.2460],
        ['icao' => 'FIMP', 'name' => 'Mauritius Sir Seewoosagur Ramgoolam', 'region' => 'africa', 'lat' => -20.4302, 'lon' => 57.6836],
    ];

    /**
     * Adds every airport on the list that isn't an international destination yet - skipping one in VATPAC, which
     * is never rerouted to - creating its airport row where we have none, or giving one stored at 0, 0 (nobody could
     * place it) its position. Returns the icaos added and those skipped as VATPAC.
     *
     * @return array{added: list<string>, skipped_vatpac: list<string>}
     */
    public static function addMissing(): array
    {
        $existing = InternationalDestination::pluck('icao')->flip();
        $airports = Airport::whereIn('icao', array_column(self::LIST, 'icao'))->get()->keyBy('icao');
        $added = [];
        $skipped = [];

        foreach (self::LIST as $entry) {
            if (isset($existing[$entry['icao']])) {
                continue;
            }

            $airport = $airports[$entry['icao']] ?? null;

            if ($airport?->is_vatpac) {
                $skipped[] = $entry['icao'];

                continue;
            }

            if ($airport === null) {
                Airport::create([
                    'icao' => $entry['icao'], 'name' => $entry['name'], 'lat' => $entry['lat'], 'lon' => $entry['lon'],
                    'is_vatpac' => false, 'is_pseudo' => false,
                ]);
            } elseif ((float) $airport->lat === 0.0 && (float) $airport->lon === 0.0) {
                $airport->update(['lat' => $entry['lat'], 'lon' => $entry['lon']]);
            }

            InternationalDestination::create(['icao' => $entry['icao']]);
            $added[] = $entry['icao'];
        }

        return ['added' => $added, 'skipped_vatpac' => $skipped];
    }

    /** @return array<string, array{icao: string, name: string, region: string, lat: float, lon: float, nonstop?: bool}> */
    public static function byIcao(): array
    {
        return array_column(self::LIST, null, 'icao');
    }
}
