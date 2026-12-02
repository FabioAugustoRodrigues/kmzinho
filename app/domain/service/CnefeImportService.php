<?php

namespace app\domain\service;

use app\domain\geo\AddressNormalizer;
use app\domain\geo\CnefeCsvReader;
use app\domain\geo\CnefeDownloader;
use app\domain\repository\CnefeRepository;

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
     * previous import of it. The CSV streams into cnefe_staging and is merged
     * there in SQL, so memory stays flat whatever the size of the city.
     *
     * @return array{name: string, code: int, streets: int, addresses: int}
     */
    public function import(string $state, string $city): array
    {
        $municipality = $this->downloader->findMunicipality($state, $city);
        $csvPath = $this->downloader->fetchCsv($state, $municipality['code']);

        $code = $municipality['code'];

        // A previous run that died halfway may have left rows behind.
        $this->repository->clearStaging($code);

        try {
            $this->repository->stage($code, $this->reader->rows($csvPath));

            $counts = $this->repository->replaceCityFromStaging([
                'city_code' => $code,
                'state' => $state,
                'name' => $municipality['name'],
                'name_normalized' => $this->normalizer->normalizeText($municipality['name']),
            ]);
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
