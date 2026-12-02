<?php

namespace app\domain\repository;

use app\database\Connection;
use PDO;
use PDOException;
use Throwable;

/**
 * Local address base built from IBGE's CNEFE (see database/schema.sql).
 */
class CnefeRepository extends RepositoryAbstract
{
    /**
     * Rows per multi-row INSERT (8 and 5 placeholders each): far below
     * MySQL's 65,535 placeholders and max_allowed_packet.
     */
    private const STAGE_BATCH = 2000;
    private const STREET_BATCH = 1000;

    /** Tries of a city's merge transaction when it loses a deadlock. */
    private const MERGE_ATTEMPTS = 3;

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
     * Writes a city's house-number rows into cnefe_import_points, in batches,
     * as they arrive: nothing is held in memory beyond one batch.
     *
     * @param iterable<array{street_key: int, number: int, lat: string, lng: string, geo_level: int,
     *     postal_code: ?string}> $points in CSV order
     *
     * @return int rows staged
     */
    public function stage(int $cityCode, iterable $points): int
    {
        $pdo = Connection::getConnection();
        $batch = [];
        $seq = 0;

        foreach ($points as $point) {
            $batch[] = [
                $cityCode, $seq++, $point['street_key'], $point['number'],
                $point['lat'], $point['lng'], $point['geo_level'], $point['postal_code'],
            ];

            if (count($batch) === self::STAGE_BATCH) {
                $this->insertStaged($pdo, $batch);
                $batch = [];
            }
        }

        $this->insertStaged($pdo, $batch);

        return $seq;
    }

    public function clearStaging(int $cityCode): void
    {
        $pdo = Connection::getConnection();

        // No gap locks, so it never blocks another city staging next to it.
        $pdo->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $pdo->prepare("DELETE FROM cnefe_import_points WHERE city_code = :city")->execute([':city' => $cityCode]);
    }

    /**
     * Replaces everything known about a city with its streets and staged
     * points, merged in SQL, in one transaction: a failed import never
     * leaves it half-loaded.
     *
     * The merge rule: a house number keeps only the rows of its most precise
     * geo_level, averages their coordinates and takes the most frequent
     * postal code (ties go to the one seen first in the CSV).
     *
     * @param array{city_code: int, state: string, name: string, name_normalized: string} $city
     * @param array<int, array{key: int, street_type: string, name_normalized: string, name: string,
     *     neighborhood: string}> $streets every street of the import, see CnefeStreetTally
     *
     * @return array{streets: int, addresses: int}
     */
    public function replaceCityFromStaging(array $city, array $streets): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->replaceCityOnce($city, $streets);
            } catch (PDOException $e) {
                // Concurrent imports (--jobs) can still deadlock on shared
                // index pages; MySQL rolled the loser back, so it is safe to
                // run the whole transaction again.
                if ($attempt >= self::MERGE_ATTEMPTS || !in_array($e->errorInfo[1] ?? null, [1205, 1213], true)) {
                    throw $e;
                }
                error_log("[CNEFE IMPORT] city {$city['city_code']}: retrying after lock error ({$e->getMessage()})");
                usleep(random_int(100_000, 500_000) * $attempt);
            }
        }
    }

    /**
     * @return array{streets: int, addresses: int}
     */
    private function replaceCityOnce(array $city, array $streets): array
    {
        $pdo = Connection::getConnection();
        $code = $city['city_code'];

        // READ COMMITTED takes no gap locks: under the default REPEATABLE
        // READ, deleting one city's rows locks the index gaps where another
        // city being imported at the same time needs to insert.
        $pdo->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $pdo->beginTransaction();

        try {
            $this->deleteCity($pdo, $code);
            $streetIds = $this->insertStreets($pdo, $code, $streets);
            $this->insertAddressesFromStaging($pdo, $code, $streetIds);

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

    /**
     * @param array<int, array{key: int, street_type: string, name_normalized: string, name: string,
     *     neighborhood: string}> $streets
     *
     * @return array<int, int> street key => cnefe_streets.id
     */
    private function insertStreets(PDO $pdo, int $cityCode, array $streets): array
    {
        foreach (array_chunk($streets, self::STREET_BATCH) as $chunk) {
            $rows = [];
            foreach ($chunk as $street) {
                array_push($rows, $cityCode, $street['street_type'], $street['name'], $street['name_normalized'], $street['neighborhood']);
            }

            $placeholders = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, 0)'));
            $pdo->prepare(
                "INSERT INTO cnefe_streets (city_code, street_type, name, name_normalized, neighborhood, address_count)
                 VALUES {$placeholders}"
            )->execute($rows);
        }

        // Ids are read back rather than assumed consecutive: a multi-row
        // INSERT does not promise that under concurrent imports.
        $keys = [];
        foreach ($streets as $street) {
            $keys[$street['street_type'] . '|' . $street['name_normalized']] = $street['key'];
        }

        $statement = $pdo->prepare("SELECT id, street_type, name_normalized FROM cnefe_streets WHERE city_code = :city");
        $statement->execute([':city' => $cityCode]);

        $ids = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[$keys[$row['street_type'] . '|' . $row['name_normalized']]] = (int) $row['id'];
        }

        return $ids;
    }

    /**
     * @param array<int, int> $streetIds street key => cnefe_streets.id
     */
    private function insertAddressesFromStaging(PDO $pdo, int $cityCode, array $streetIds): void
    {
        if (empty($streetIds)) {
            return;
        }

        // ranked: each row next to its number's best level; points: only the
        // rows at that level; postal: the most frequent postal code among them.
        // The key -> id map travels as JSON, so no extra table is needed.
        $statement = $pdo->prepare(
            "INSERT INTO cnefe_addresses (street_id, number, lat, lng, geo_level, postal_code)
             WITH ranked AS (
                 SELECT street_key, number, lat, lng, geo_level, postal_code, seq,
                        MIN(geo_level) OVER (PARTITION BY street_key, number) AS best
                 FROM cnefe_import_points WHERE city_code = :city
             ),
             points AS (
                 SELECT street_key, number, lat, lng, geo_level, postal_code, seq FROM ranked WHERE geo_level = best
             ),
             postal AS (
                 SELECT street_key, number, postal_code,
                        ROW_NUMBER() OVER (PARTITION BY street_key, number ORDER BY COUNT(*) DESC, MIN(seq)) AS pick
                 FROM points WHERE postal_code IS NOT NULL
                 GROUP BY street_key, number, postal_code
             ),
             merged AS (
                 SELECT street_key, number, ROUND(AVG(lat), 7) AS lat, ROUND(AVG(lng), 7) AS lng,
                        MIN(geo_level) AS geo_level
                 FROM points GROUP BY street_key, number
             )
             SELECT m.street_id, p.number, p.lat, p.lng, p.geo_level, c.postal_code
             FROM merged p
             JOIN JSON_TABLE(:map, '$[*]' COLUMNS (street_key INT UNSIGNED PATH '$[0]', street_id BIGINT UNSIGNED PATH '$[1]')) m
               ON m.street_key = p.street_key
             LEFT JOIN postal c ON c.street_key = p.street_key AND c.number = p.number AND c.pick = 1
             ORDER BY m.street_id, p.number"
        );

        $map = [];
        foreach ($streetIds as $key => $id) {
            $map[] = [$key, $id];
        }

        $statement->execute([':city' => $cityCode, ':map' => json_encode($map)]);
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

        $placeholders = implode(',', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?, ?)'));
        $pdo->prepare(
            "INSERT INTO cnefe_import_points (city_code, seq, street_key, number, lat, lng, geo_level, postal_code)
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
