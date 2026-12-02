<?php

namespace app\domain\service;

use app\domain\geo\AddressNormalizer;
use app\domain\geo\CnefeCsvReader;
use app\domain\geo\CnefeDownloader;
use app\domain\geo\CnefeStreetTally;
use app\domain\repository\CnefeRepository;
use RuntimeException;

class CnefeImportService extends ServiceAbstract
{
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
     * The municipalities of a state still to import, biggest first (by the
     * size of their CNEFE file), so a parallel batch does not end waiting
     * on one big city that started last. Those already imported are left
     * out unless $force, so an interrupted batch resumes where it stopped.
     *
     * @return array{pending: array<int, array{code: int, name: string, size: int}>, skipped: int}
     */
    public function pendingMunicipalities(string $state, bool $force = false): array
    {
        $municipalities = $this->downloader->listMunicipalities($state);
        $imported = $force ? [] : array_flip($this->repository->importedCityCodes());

        try {
            $sizes = $this->downloader->zipSizes($state);
        } catch (RuntimeException $e) {
            // Only the order depends on sizes: without them, the batch still runs.
            error_log("[CNEFE IMPORT] {$state}: no file sizes, keeping IBGE order (" . $e->getMessage() . ')');
            $sizes = [];
        }

        $pending = [];
        foreach ($municipalities as $municipality) {
            if (!isset($imported[$municipality['code']])) {
                $pending[] = $municipality + ['size' => $sizes[$municipality['code']] ?? 0];
            }
        }
        // usort is stable: equal sizes keep IBGE's (alphabetical) order.
        usort($pending, fn ($a, $b) => $b['size'] <=> $a['size']);

        return ['pending' => $pending, 'skipped' => count($municipalities) - count($pending)];
    }

    /**
     * Downloads (if needed) and imports one municipality whose IBGE code is
     * already known, replacing any previous import of it.
     *
     * @param array{code: int, name: string} $municipality
     *
     * @return array{name: string, code: int, streets: int, addresses: int}
     */
    public function importMunicipality(string $state, array $municipality): array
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

            // Only the final street list is needed from here on; the counts
            // behind it (São Paulo: 50k streets) are released before the merge.
            $streetList = $streets->streets();
            unset($points, $streets);

            $counts = $this->repository->replaceCityFromStaging(
                [
                    'city_code' => $code,
                    'state' => $state,
                    'name' => $municipality['name'],
                    'name_normalized' => $this->normalizer->normalizeText($municipality['name']),
                ],
                $streetList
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
