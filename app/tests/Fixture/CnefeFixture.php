<?php

namespace app\tests\Fixture;

use app\database\Connection;
use app\domain\repository\CnefeRepository;

/**
 * A tiny fictional municipality loaded into the CNEFE tables. Coordinates
 * are chosen so interpolation results are easy to check by hand.
 */
final class CnefeFixture
{
    public const CITY_CODE = 3599999;
    public const CITY = 'Testópolis';
    public const STATE = 'SP';

    public static function load(): void
    {
        $streets = [
            ['rua', 'Rua Senador Vergueiro', 'senador vergueiro', [
                100 => [-22.5600, -47.4000],
                120 => [-22.5602, -47.4002],
                121 => [-22.5700, -47.4100],
                300 => [-22.5620, -47.4020],
            ]],
            ['rua', 'Rua Antonio Conselheiro', 'antonio conselheiro', [10 => [-22.5800, -47.4200]]],
            ['avenida', 'Avenida Antonio Conselheiro', 'antonio conselheiro', [10 => [-22.5900, -47.4300]]],
            ['rua', 'Rua Barao de Campinas', 'barao campinas', [50 => [-22.5500, -47.3900]]],
        ];

        $streetRows = [];
        $points = [];
        foreach ($streets as $key => [$type, $name, $normalized, $numbers]) {
            $streetRows[] = [
                'key' => $key,
                'street_type' => $type,
                'name_normalized' => $normalized,
                'name' => $name,
                'neighborhood' => 'Centro',
            ];
            foreach ($numbers as $number => [$lat, $lng]) {
                $points[] = [
                    'street_key' => $key,
                    'number' => $number,
                    'lat' => (string) $lat,
                    'lng' => (string) $lng,
                    'geo_level' => 1,
                    'postal_code' => '13480001',
                ];
            }
        }

        $repository = new CnefeRepository();
        $repository->clearStaging(self::CITY_CODE);
        $repository->stage(self::CITY_CODE, $points);
        $repository->replaceCityFromStaging(
            ['city_code' => self::CITY_CODE, 'state' => self::STATE, 'name' => self::CITY, 'name_normalized' => 'testopolis'],
            $streetRows
        );
        $repository->clearStaging(self::CITY_CODE);
    }

    public static function clear(): void
    {
        $pdo = Connection::getConnection();
        $pdo->exec('DELETE FROM cnefe_addresses');
        $pdo->exec('DELETE FROM cnefe_streets');
        $pdo->exec('DELETE FROM cnefe_city_bounds');
        $pdo->exec('DELETE FROM cnefe_cities');
        $pdo->exec('DELETE FROM cnefe_import_points');
    }
}
