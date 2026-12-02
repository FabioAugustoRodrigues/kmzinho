<?php

namespace app\domain\service;

use app\domain\geo\AddressNormalizer;
use app\domain\geo\CnefeCsvReader;
use app\domain\geo\CnefeDownloader;
use app\domain\geo\CnefeStreetTally;
use app\domain\repository\CnefeRepository;
use Throwable;

class CnefeImportService extends ServiceAbstract
{
    public const STATUS_IMPORTED = 'imported';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_FAILED = 'failed';

    public function __construct(
        private CnefeDownloader $downloader,
        private CnefeCsvReader $reader,
        private CnefeRepository $repository,
        private AddressNormalizer $normalizer
    ) {
    }

    /**
     * Downloads (if needed) and imports one municipality, replacing any
     * previous import of it.
     *
     * @return array{name: string, code: int, streets: int, addresses: int}
     */
    public function import(string $state, string $city): array
    {
        return $this->importMunicipality($state, $this->downloader->findMunicipality($state, $city));
    }

    /**
     * Imports every municipality of a state, one at a time. Cities already
     * imported are skipped unless $force, so an interrupted run resumes where
     * it stopped. A failing city is logged and the loop goes on: one bad file
     * must not cost the other few hundred.
     *
     * @param callable(array{status: string, position: int, total: int, code: int, name: string,
     *     streets: ?int, addresses: ?int, seconds: float, error: ?string}): void|null $onCity
     *     called after each city, for progress output
     *
     * @return array{imported: int, skipped: int, failed: array<int, array{code: int, name: string, error: string}>}
     */
    public function importState(string $state, bool $force = false, ?callable $onCity = null): array
    {
        $state = strtoupper($state);
        $municipalities = $this->downloader->listMunicipalities($state);
        $alreadyImported = $force ? [] : array_flip($this->repository->importedCityCodes());
        $summary = ['imported' => 0, 'skipped' => 0, 'failed' => []];
        $total = count($municipalities);

        foreach ($municipalities as $index => $municipality) {
            $start = microtime(true);
            $event = [
                'position' => $index + 1,
                'total' => $total,
                'code' => $municipality['code'],
                'name' => $municipality['name'],
                'streets' => null,
                'addresses' => null,
                'error' => null,
            ];

            if (isset($alreadyImported[$municipality['code']])) {
                $summary['skipped']++;
                $event['status'] = self::STATUS_SKIPPED;
            } else {
                try {
                    $result = $this->importMunicipality($state, $municipality);
                    $summary['imported']++;
                    $event['status'] = self::STATUS_IMPORTED;
                    $event['streets'] = $result['streets'];
                    $event['addresses'] = $result['addresses'];
                } catch (Throwable $e) {
                    error_log("[CNEFE IMPORT] {$state} {$municipality['code']} {$municipality['name']}: " . $e->getMessage());
                    $summary['failed'][] = ['code' => $municipality['code'], 'name' => $municipality['name'], 'error' => $e->getMessage()];
                    $event['status'] = self::STATUS_FAILED;
                    $event['error'] = $e->getMessage();
                }
            }

            if ($onCity !== null) {
                $onCity($event + ['seconds' => microtime(true) - $start]);
            }
        }

        return $summary;
    }

    /**
     * @param array{code: int, name: string} $municipality
     *
     * @return array{name: string, code: int, streets: int, addresses: int}
     */
    private function importMunicipality(string $state, array $municipality): array
    {
        $csvPath = $this->downloader->fetchCsv($state, $municipality['code']);

        try {
            return $this->importFile($state, $municipality, $csvPath);
        } finally {
            $this->downloader->discardCsv($csvPath);
        }
    }

    /**
     * Imports an already downloaded CNEFE CSV. Streets (a few thousand) are
     * counted in PHP; house-number rows (up to millions) stream into
     * cnefe_import_points and are merged there in SQL, so memory follows the
     * number of streets, never the size of the file.
     *
     * @param array{code: int, name: string} $municipality
     *
     * @return array{name: string, code: int, streets: int, addresses: int}
     */
    public function importFile(string $state, array $municipality, string $csvPath): array
    {
        $code = $municipality['code'];
        $streets = new CnefeStreetTally();

        $points = (function () use ($csvPath, $streets) {
            foreach ($this->reader->rows($csvPath) as $row) {
                $key = $streets->add($row);
                if ($row['number'] !== null) {
                    yield ['street_key' => $key] + $row;
                }
            }
        })();

        // A previous run that died halfway may have left rows behind.
        $this->repository->clearStaging($code);

        try {
            $this->repository->stage($code, $points);

            $counts = $this->repository->replaceCityFromStaging(
                [
                    'city_code' => $code,
                    'state' => $state,
                    'name' => $municipality['name'],
                    'name_normalized' => $this->normalizer->normalizeText($municipality['name']),
                ],
                $streets->streets()
            );
        } finally {
            $this->repository->clearStaging($code);
        }

        return [
            'name' => $municipality['name'],
            'code' => $code,
            'streets' => $counts['streets'],
            'addresses' => $counts['addresses'],
        ];
    }
}
