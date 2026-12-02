<?php

namespace app\domain\geo;

use Generator;
use RuntimeException;

/**
 * Reads one municipality's CNEFE CSV and yields one cleaned row at a time,
 * ready for CnefeRepository::stage().
 *
 * CNEFE has one row per dwelling or establishment (each apartment of a
 * building repeats the street and number), in uppercase ASCII, ';'-separated.
 * Merging those repeated rows happens later, in SQL: holding them here would
 * make memory grow with the size of the city.
 */
class CnefeCsvReader
{
    private const COLUMNS = [
        'NOM_TIPO_SEGLOGR', 'NOM_TITULO_SEGLOGR', 'NOM_SEGLOGR', 'NUM_ENDERECO',
        'LATITUDE', 'LONGITUDE', 'NV_GEO_COORD', 'CEP', 'DSC_LOCALIDADE',
    ];

    /**
     * NV_GEO_COORD 1-3 locate the address itself; 4 (block face), 5 (locality)
     * and 6 (census tract) are too coarse to stand for a house number.
     */
    private const MAX_GEO_LEVEL = 3;

    /** Placeholder name for unnamed streets: useless for searching by name. */
    private const UNNAMED = 'sem denominacao';

    private const LOWERCASE_WORDS = ['de', 'da', 'do', 'dos', 'das', 'e'];

    /**
     * Normalizing a street costs several regexes, and a city repeats each
     * street on hundreds of rows: results are cached per raw spelling. The
     * caches grow with the number of distinct streets, not of rows.
     *
     * @var array<string, array{0: string, 1: string, 2: string}|false> raw => [type, normalized, display] or false (unnamed)
     */
    private array $streetCache = [];

    /** @var array<string, string> raw neighborhood => display name */
    private array $neighborhoodCache = [];

    public function __construct(private AddressNormalizer $normalizer)
    {
    }

    /**
     * Rows without a usable house number still count: they vote for the
     * street's display name and neighborhood. Their number fields are null.
     *
     * @return Generator<int, array{street_type: string, name_normalized: string, name: string,
     *     neighborhood: string, number: ?int, lat: ?string, lng: ?string, geo_level: ?int,
     *     postal_code: ?string}>
     */
    public function rows(string $csvPath): Generator
    {
        $handle = @fopen($csvPath, 'r');
        if ($handle === false) {
            throw new RuntimeException("Cannot open {$csvPath}.");
        }

        $this->streetCache = [];
        $this->neighborhoodCache = [];

        try {
            $columns = $this->readHeader($handle);

            while (($line = fgets($handle)) !== false) {
                $row = $this->split($line);
                if (count($row) < count($columns)) {
                    continue;
                }

                $cleaned = $this->clean($this->pick($row, $columns));
                if ($cleaned !== null) {
                    yield $cleaned;
                }
            }
        } finally {
            fclose($handle);
            // A big city's caches hold tens of thousands of entries: freed
            // here, they are not kept through the SQL merge that follows.
            $this->streetCache = [];
            $this->neighborhoodCache = [];
        }
    }

    /**
     * CNEFE files have no quoted fields, and explode() is about 15x faster
     * than fgetcsv() on them; a line with a quote still gets a real parse.
     *
     * @return string[]
     */
    private function split(string $line): array
    {
        $line = rtrim($line, "\r\n");

        return str_contains($line, '"') ? str_getcsv($line, ';') : explode(';', $line);
    }

    /**
     * @return array<string, int> column name => index
     */
    private function readHeader($handle): array
    {
        $header = fgets($handle);
        $columns = is_string($header) ? array_flip(array_map('trim', $this->split($header))) : [];

        $missing = array_diff(self::COLUMNS, array_keys($columns));
        if (!empty($missing)) {
            throw new RuntimeException('Not a CNEFE CSV; missing columns: ' . implode(', ', $missing));
        }

        return $columns;
    }

    private function pick(array $row, array $columns): array
    {
        $picked = [];
        foreach (self::COLUMNS as $column) {
            $picked[$column] = trim((string) $row[$columns[$column]]);
        }

        return $picked;
    }

    private function clean(array $row): ?array
    {
        $street = $this->street($row['NOM_TIPO_SEGLOGR'], $row['NOM_TITULO_SEGLOGR'], $row['NOM_SEGLOGR']);
        if ($street === false) {
            return null;
        }

        $cleaned = [
            'street_type' => $street[0],
            'name_normalized' => $street[1],
            'name' => $street[2],
            'neighborhood' => $this->neighborhoodCache[$row['DSC_LOCALIDADE']] ??= $this->displayName($row['DSC_LOCALIDADE']),
            'number' => null,
            'lat' => null,
            'lng' => null,
            'geo_level' => null,
            'postal_code' => null,
        ];

        $number = $this->normalizer->houseNumber($row['NUM_ENDERECO']);
        $level = (int) $row['NV_GEO_COORD'];

        if ($number === null || $level < 1 || $level > self::MAX_GEO_LEVEL
            || !is_numeric($row['LATITUDE']) || !is_numeric($row['LONGITUDE'])) {
            return $cleaned;
        }

        // Coordinates stay strings: MySQL stores them as DECIMAL and averages
        // them exactly, with no float rounding on the way.
        return [
            'number' => $number,
            'lat' => $row['LATITUDE'],
            'lng' => $row['LONGITUDE'],
            'geo_level' => $level,
            'postal_code' => preg_match('/^\d{8}$/', $row['CEP']) === 1 ? $row['CEP'] : null,
        ] + $cleaned;
    }

    /**
     * @return array{0: string, 1: string, 2: string}|false [type, normalized name, display name], false if unnamed
     */
    private function street(string $type, string $title, string $name): array|false
    {
        $key = "{$type}\0{$title}\0{$name}";
        if (isset($this->streetCache[$key])) {
            return $this->streetCache[$key];
        }

        $rawName = preg_replace('/\s+/', ' ', trim($title . ' ' . $name));
        $nameNormalized = $this->normalizer->normalizeStreet($rawName);

        if ($nameNormalized === '' || str_contains($nameNormalized, self::UNNAMED)) {
            return $this->streetCache[$key] = false;
        }

        return $this->streetCache[$key] = [
            $this->normalizer->normalizeText($type),
            $nameNormalized,
            $this->displayName(trim($type . ' ' . $rawName)),
        ];
    }

    /**
     * "RUA BARAO DE JAGUARA" -> "Rua Barao de Jaguara". CNEFE has no accents,
     * so neither do these names.
     */
    private function displayName(string $upper): string
    {
        $words = explode(' ', mb_strtolower($upper, 'UTF-8'));

        foreach ($words as $i => $word) {
            if ($i === 0 || !in_array($word, self::LOWERCASE_WORDS, true)) {
                $words[$i] = ucfirst($word);
            }
        }

        return implode(' ', $words);
    }
}
