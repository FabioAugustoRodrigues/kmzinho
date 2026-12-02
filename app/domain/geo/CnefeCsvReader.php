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

        try {
            $columns = $this->readHeader($handle);

            while (($row = fgetcsv($handle, 0, ';')) !== false) {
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
        }
    }

    /**
     * @return array<string, int> column name => index
     */
    private function readHeader($handle): array
    {
        $header = fgetcsv($handle, 0, ';');
        $columns = is_array($header) ? array_flip(array_map('trim', $header)) : [];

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
        $rawName = preg_replace('/\s+/', ' ', trim($row['NOM_TITULO_SEGLOGR'] . ' ' . $row['NOM_SEGLOGR']));
        $nameNormalized = $this->normalizer->normalizeStreet($rawName);

        if ($nameNormalized === '' || str_contains($nameNormalized, self::UNNAMED)) {
            return null;
        }

        $cleaned = [
            'street_type' => $this->normalizer->normalizeText($row['NOM_TIPO_SEGLOGR']),
            'name_normalized' => $nameNormalized,
            'name' => $this->displayName(trim($row['NOM_TIPO_SEGLOGR'] . ' ' . $rawName)),
            'neighborhood' => $this->displayName($row['DSC_LOCALIDADE']),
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
