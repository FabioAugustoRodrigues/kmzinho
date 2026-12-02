<?php

namespace app\domain\repository;

use app\database\Connection;
use PDO;
use Throwable;

/**
 * Local address base built from IBGE's CNEFE (see database/schema.sql).
 */
class CnefeRepository extends RepositoryAbstract
{
    /**
     * Rows per multi-row INSERT into cnefe_staging: 10 placeholders each, far
     * below MySQL's 65,535 and max_allowed_packet.
     */
    private const STAGE_BATCH = 1000;

    /**
     * @return array{city_code: int, name: string}|null
     */
    public function findCity(string $state, string $nameNormalized): ?array
    {
        $statement = Connection::getConnection()->prepare(
            "SELECT city_code, name FROM cnefe_cities WHERE state = :state AND name_normalized = :name"
        );
        $statement->execute([':state' => strtoupper($state), ':name' => $nameNormalized]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : ['city_code' => (int) $row['city_code'], 'name' => $row['name']];
    }

    /**
     * @return int[] IBGE codes of every imported city
     */
    public function importedCityCodes(): array
    {
        return array_map(
            'intval',
            Connection::getConnection()->query("SELECT city_code FROM cnefe_cities")->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    /**
     * Every imported city, by state then name.
     *
     * @return array<int, array{city_code: int, state: string, name: string, street_count: int,
     *     address_count: int, imported_at: string, bounds: array{south: float, west: float,
     *     north: float, east: float}|null}>
     */
    public function listCities(): array
    {
        $rows = Connection::getConnection()->query(
            "SELECT c.city_code, c.state, c.name, c.street_count, c.address_count, c.imported_at,
                    b.south, b.west, b.north, b.east
             FROM cnefe_cities c LEFT JOIN cnefe_city_bounds b ON b.city_code = c.city_code
             ORDER BY c.state, c.name"
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn ($row) => [
            'city_code' => (int) $row['city_code'],
            'state' => $row['state'],
            'name' => $row['name'],
            'street_count' => (int) $row['street_count'],
            'address_count' => (int) $row['address_count'],
            'imported_at' => $row['imported_at'],
            'bounds' => $row['south'] === null ? null : [
                'south' => (float) $row['south'],
                'west' => (float) $row['west'],
                'north' => (float) $row['north'],
                'east' => (float) $row['east'],
            ],
        ], $rows);
    }

    /**
     * Streets whose normalized name is exactly this (one per street type).
     *
     * @return array<int, array{id: int, street_type: string, name: string}>
     */
    public function findStreets(int $cityCode, string $nameNormalized): array
    {
        $statement = Connection::getConnection()->prepare(
            "SELECT id, street_type, name FROM cnefe_streets
             WHERE city_code = :city AND name_normalized = :name
             ORDER BY address_count DESC"
        );
        $statement->execute([':city' => $cityCode, ':name' => $nameNormalized]);

        return array_map(fn ($row) => ['id' => (int) $row['id']] + $row, $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @return array<int, array{id: int, street_type: string, name: string, name_normalized: string}>
     */
    public function listStreets(int $cityCode): array
    {
        $statement = Connection::getConnection()->prepare(
            "SELECT id, street_type, name, name_normalized FROM cnefe_streets WHERE city_code = :city"
        );
        $statement->execute([':city' => $cityCode]);

        return array_map(fn ($row) => ['id' => (int) $row['id']] + $row, $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findAddress(int $streetId, int $number): ?array
    {
        return $this->fetchAddress(
            "SELECT number, lat, lng, geo_level FROM cnefe_addresses WHERE street_id = :street AND number = :number",
            [':street' => $streetId, ':number' => $number]
        );
    }

    /**
     * Nearest known number strictly below (or above) $number on the street.
     *
     * @param bool $sameParity Brazilian streets put odd numbers on one side and
     *                         even on the other, so same-side neighbors
     *                         interpolate along the right curb
     */
    public function findNeighbor(int $streetId, int $number, bool $above, bool $sameParity): ?array
    {
        $comparison = $above ? '>' : '<';
        $order = $above ? 'ASC' : 'DESC';
        $parity = $sameParity ? 'AND MOD(number, 2) = MOD(:parity_of, 2)' : '';

        $params = [':street' => $streetId, ':number' => $number];
        if ($sameParity) {
            $params[':parity_of'] = $number;
        }

        return $this->fetchAddress(
            "SELECT number, lat, lng, geo_level FROM cnefe_addresses
             WHERE street_id = :street AND number {$comparison} :number {$parity}
             ORDER BY number {$order} LIMIT 1",
            $params
        );
    }

    /**
     * The known number in the middle of the street's numbering: a sensible
     * single point for "somewhere on this street".
     */
    public function findMedianAddress(int $streetId): ?array
    {
        $pdo = Connection::getConnection();

        $count = $pdo->prepare("SELECT COUNT(*) FROM cnefe_addresses WHERE street_id = :street");
        $count->execute([':street' => $streetId]);
        $total = (int) $count->fetchColumn();

        if ($total === 0) {
            return null;
        }

        $statement = $pdo->prepare(
            "SELECT number, lat, lng, geo_level FROM cnefe_addresses
             WHERE street_id = :street ORDER BY number LIMIT 1 OFFSET :offset"
        );
        $statement->bindValue(':street', $streetId, PDO::PARAM_INT);
        $statement->bindValue(':offset', intdiv($total, 2), PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->castAddress($row);
    }

    /**
     * Random house numbers of a city, reproducible for a given seed.
     *
     * @return array<int, array{street: string, number: int, lat: float, lng: float}>
     */
    public function sampleAddresses(int $cityCode, int $count, int $seed): array
    {
        $statement = Connection::getConnection()->prepare(
            "SELECT s.name AS street, a.number, a.lat, a.lng
             FROM cnefe_addresses a JOIN cnefe_streets s ON s.id = a.street_id
             WHERE s.city_code = :city
             ORDER BY RAND(:seed) LIMIT :count"
        );
        $statement->bindValue(':city', $cityCode, PDO::PARAM_INT);
        $statement->bindValue(':seed', $seed, PDO::PARAM_INT);
        $statement->bindValue(':count', $count, PDO::PARAM_INT);
        $statement->execute();

        return array_map(fn ($row) => [
            'street' => $row['street'],
            'number' => (int) $row['number'],
            'lat' => (float) $row['lat'],
            'lng' => (float) $row['lng'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Writes cleaned CSV rows of a city into cnefe_staging, in batches, as
     * they arrive: nothing is held in memory beyond one batch.
     *
     * @param iterable<array{street_type: string, name_normalized: string, name: string,
     *     neighborhood: string, number: ?int, lat: ?string, lng: ?string, geo_level: ?int,
     *     postal_code: ?string}> $rows
     *
     * @return int rows staged
     */
    public function stage(int $cityCode, iterable $rows): int
    {
        $pdo = Connection::getConnection();
        $batch = [];
        $total = 0;

        foreach ($rows as $row) {
            $batch[] = [
                $cityCode, $row['street_type'], $row['name_normalized'], $row['name'], $row['neighborhood'],
                $row['number'], $row['lat'], $row['lng'], $row['geo_level'], $row['postal_code'],
            ];
            $total++;

            if (count($batch) === self::STAGE_BATCH) {
                $this->insertStaged($pdo, $batch);
                $batch = [];
            }
        }

        $this->insertStaged($pdo, $batch);

        return $total;
    }

    public function clearStaging(int $cityCode): void
    {
        Connection::getConnection()
            ->prepare("DELETE FROM cnefe_staging WHERE city_code = :city")
            ->execute([':city' => $cityCode]);
    }

    /**
     * Replaces everything known about a city with its staged rows, merged in
     * SQL, in one transaction: a failed import never leaves it half-loaded.
     *
     * The merge rules: a street's name and neighborhood are the most frequent
     * among its rows; a house number keeps only the rows of its most precise
     * geo_level, averages their coordinates and takes the most frequent
     * postal code. Ties go to the value seen first in the CSV.
     *
     * @param array{city_code: int, state: string, name: string, name_normalized: string} $city
     *
     * @return array{streets: int, addresses: int}
     */
    public function replaceCityFromStaging(array $city): array
    {
        $pdo = Connection::getConnection();
        $code = $city['city_code'];
        $pdo->beginTransaction();

        try {
            $this->deleteCity($pdo, $code);
            $this->insertStreetsFromStaging($pdo, $code);
            $this->insertAddressesFromStaging($pdo, $code);

            $pdo->prepare(
                "UPDATE cnefe_streets s
                 JOIN (SELECT a.street_id, COUNT(*) AS total
                       FROM cnefe_addresses a JOIN cnefe_streets x ON x.id = a.street_id
                       WHERE x.city_code = :city1
                       GROUP BY a.street_id) c ON c.street_id = s.id
                 SET s.address_count = c.total
                 WHERE s.city_code = :city2"
            )->execute([':city1' => $code, ':city2' => $code]);

            $counts = $pdo->prepare(
                "SELECT COUNT(*) AS streets, COALESCE(SUM(address_count), 0) AS addresses
                 FROM cnefe_streets WHERE city_code = :city"
            );
            $counts->execute([':city' => $code]);
            $totals = $counts->fetch(PDO::FETCH_ASSOC);

            $pdo->prepare(
                "INSERT INTO cnefe_cities (city_code, state, name, name_normalized, street_count, address_count, imported_at)
                 VALUES (:city, :state, :name, :normalized, :streets, :addresses, NOW())"
            )->execute([
                ':city' => $code,
                ':state' => strtoupper($city['state']),
                ':name' => $city['name'],
                ':normalized' => $city['name_normalized'],
                ':streets' => (int) $totals['streets'],
                ':addresses' => (int) $totals['addresses'],
            ]);

            // HAVING skips the row when the city has no house numbers at all.
            $pdo->prepare(
                "INSERT INTO cnefe_city_bounds (city_code, south, west, north, east)
                 SELECT :city1, MIN(a.lat), MIN(a.lng), MAX(a.lat), MAX(a.lng)
                 FROM cnefe_addresses a JOIN cnefe_streets s ON s.id = a.street_id
                 WHERE s.city_code = :city2
                 HAVING COUNT(*) > 0"
            )->execute([':city1' => $code, ':city2' => $code]);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return ['streets' => (int) $totals['streets'], 'addresses' => (int) $totals['addresses']];
    }

    private function insertStreetsFromStaging(PDO $pdo, int $cityCode): void
    {
        // Streets go in CSV order (first_id), as the old in-memory import did.
        $pdo->prepare(
            "INSERT INTO cnefe_streets (city_code, street_type, name, name_normalized, neighborhood, address_count)
             WITH streets AS (
                 SELECT street_type, name_normalized, MIN(id) AS first_id
                 FROM cnefe_staging WHERE city_code = :city1
                 GROUP BY street_type, name_normalized
             ),
             names AS (
                 SELECT street_type, name_normalized, name,
                        ROW_NUMBER() OVER (PARTITION BY street_type, name_normalized
                                           ORDER BY COUNT(*) DESC, MIN(id)) AS pick
                 FROM cnefe_staging WHERE city_code = :city2
                 GROUP BY street_type, name_normalized, name
             ),
             neighborhoods AS (
                 SELECT street_type, name_normalized, neighborhood,
                        ROW_NUMBER() OVER (PARTITION BY street_type, name_normalized
                                           ORDER BY COUNT(*) DESC, MIN(id)) AS pick
                 FROM cnefe_staging WHERE city_code = :city3 AND neighborhood <> ''
                 GROUP BY street_type, name_normalized, neighborhood
             )
             SELECT :city4, s.street_type, n.name, s.name_normalized, COALESCE(h.neighborhood, ''), 0
             FROM streets s
             JOIN names n ON n.street_type = s.street_type AND n.name_normalized = s.name_normalized AND n.pick = 1
             LEFT JOIN neighborhoods h
                    ON h.street_type = s.street_type AND h.name_normalized = s.name_normalized AND h.pick = 1
             ORDER BY s.first_id"
        )->execute([':city1' => $cityCode, ':city2' => $cityCode, ':city3' => $cityCode, ':city4' => $cityCode]);
    }

    private function insertAddressesFromStaging(PDO $pdo, int $cityCode): void
    {
        // best: the most precise level of each number; points: only the rows
        // at that level; postal: the most frequent postal code among them.
        $pdo->prepare(
            "INSERT INTO cnefe_addresses (street_id, number, lat, lng, geo_level, postal_code)
             WITH best AS (
                 SELECT street_type, name_normalized, number, MIN(geo_level) AS geo_level
                 FROM cnefe_staging WHERE city_code = :city1 AND number IS NOT NULL
                 GROUP BY street_type, name_normalized, number
             ),
             points AS (
                 SELECT t.id, t.street_type, t.name_normalized, t.number, t.lat, t.lng, t.geo_level, t.postal_code
                 FROM cnefe_staging t
                 JOIN best b ON b.street_type = t.street_type AND b.name_normalized = t.name_normalized
                            AND b.number = t.number AND b.geo_level = t.geo_level
                 WHERE t.city_code = :city2
             ),
             postal AS (
                 SELECT street_type, name_normalized, number, postal_code,
                        ROW_NUMBER() OVER (PARTITION BY street_type, name_normalized, number
                                           ORDER BY COUNT(*) DESC, MIN(id)) AS pick
                 FROM points WHERE postal_code IS NOT NULL
                 GROUP BY street_type, name_normalized, number, postal_code
             )
             SELECT s.id, p.number, ROUND(AVG(p.lat), 7), ROUND(AVG(p.lng), 7), MIN(p.geo_level), MIN(c.postal_code)
             FROM points p
             JOIN cnefe_streets s
               ON s.city_code = :city3 AND s.street_type = p.street_type AND s.name_normalized = p.name_normalized
             LEFT JOIN postal c ON c.street_type = p.street_type AND c.name_normalized = p.name_normalized
                               AND c.number = p.number AND c.pick = 1
             GROUP BY s.id, p.number
             ORDER BY s.id, p.number"
        )->execute([':city1' => $cityCode, ':city2' => $cityCode, ':city3' => $cityCode]);
    }

    private function deleteCity(PDO $pdo, int $cityCode): void
    {
        $statement = $pdo->prepare(
            "DELETE a FROM cnefe_addresses a JOIN cnefe_streets s ON s.id = a.street_id WHERE s.city_code = :city"
        );
        $statement->execute([':city' => $cityCode]);

        $pdo->prepare("DELETE FROM cnefe_streets WHERE city_code = :city")->execute([':city' => $cityCode]);
        $pdo->prepare("DELETE FROM cnefe_city_bounds WHERE city_code = :city")->execute([':city' => $cityCode]);
        $pdo->prepare("DELETE FROM cnefe_cities WHERE city_code = :city")->execute([':city' => $cityCode]);
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     */
    private function insertStaged(PDO $pdo, array $rows): void
    {
        if (empty($rows)) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
        $pdo->prepare(
            "INSERT INTO cnefe_staging
                 (city_code, street_type, name_normalized, name, neighborhood, number, lat, lng, geo_level, postal_code)
             VALUES {$placeholders}"
        )->execute(array_merge(...$rows));
    }

    private function fetchAddress(string $sql, array $params): ?array
    {
        $statement = Connection::getConnection()->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->castAddress($row);
    }

    /**
     * @return array{number: int, lat: float, lng: float, geo_level: int}
     */
    private function castAddress(array $row): array
    {
        return [
            'number' => (int) $row['number'],
            'lat' => (float) $row['lat'],
            'lng' => (float) $row['lng'],
            'geo_level' => (int) $row['geo_level'],
        ];
    }
}
