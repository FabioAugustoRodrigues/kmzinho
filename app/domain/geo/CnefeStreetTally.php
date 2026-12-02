<?php

namespace app\domain\geo;

/**
 * Collects the streets of one CNEFE import while its rows stream by, and
 * counts how often each spelling of the name and each neighborhood shows up.
 *
 * This lives in PHP, not in SQL, because it grows with the number of streets
 * (a few thousand per city), never with the number of rows: grouping these
 * text columns in MySQL was the slowest part of an import. Each street gets
 * a small integer key, so the per-row data left for MySQL is all numbers.
 */
final class CnefeStreetTally
{
    /** @var array<string, int> "type|normalized name" => key */
    private array $keys = [];

    /** @var array<int, array{street_type: string, name_normalized: string, names: array<string, int>, neighborhoods: array<string, int>}> */
    private array $streets = [];

    /**
     * @param array{street_type: string, name_normalized: string, name: string, neighborhood: string} $row
     *
     * @return int the street's key, in order of first appearance from 0
     */
    public function add(array $row): int
    {
        $id = $row['street_type'] . '|' . $row['name_normalized'];
        $key = $this->keys[$id] ??= count($this->keys);

        $street = &$this->streets[$key];
        $street['street_type'] ??= $row['street_type'];
        $street['name_normalized'] ??= $row['name_normalized'];
        $street['names'][$row['name']] = ($street['names'][$row['name']] ?? 0) + 1;
        $street['neighborhoods'] ??= [];
        if ($row['neighborhood'] !== '') {
            $street['neighborhoods'][$row['neighborhood']] = ($street['neighborhoods'][$row['neighborhood']] ?? 0) + 1;
        }

        return $key;
    }

    /**
     * Each street with its most frequent name and neighborhood; ties go to
     * the value seen first.
     *
     * @return array<int, array{key: int, street_type: string, name_normalized: string, name: string, neighborhood: string}>
     */
    public function streets(): array
    {
        $result = [];

        foreach ($this->streets as $key => $street) {
            $result[] = [
                'key' => $key,
                'street_type' => $street['street_type'],
                'name_normalized' => $street['name_normalized'],
                'name' => $this->mostFrequent($street['names']),
                'neighborhood' => $this->mostFrequent($street['neighborhoods']),
            ];
        }

        return $result;
    }

    /**
     * @param array<string, int> $counts in order of first appearance
     */
    private function mostFrequent(array $counts): string
    {
        $best = '';
        $bestCount = 0;

        // Strictly greater: on a tie the earlier value stays.
        foreach ($counts as $value => $count) {
            if ($count > $bestCount) {
                $best = (string) $value;
                $bestCount = $count;
            }
        }

        return $best;
    }
}
