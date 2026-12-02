<?php

namespace app\domain\geo;

use RuntimeException;
use ZipArchive;

/**
 * Finds a municipality's IBGE code and fetches its CNEFE CSV from IBGE's FTP
 * (served over HTTPS), keeping the zip as a local cache.
 */
class CnefeDownloader
{
    private const DOWNLOAD_TIMEOUT_SECONDS = 600;

    public function __construct(
        private HttpClient $httpClient,
        private AddressNormalizer $normalizer,
        private string $localitiesApiUrl,
        private string $cnefeBaseUrl,
        private string $dataDir,
        private array $retryDelaysMs = [1000, 4000]
    ) {
    }

    /**
     * @return array{code: int, name: string} IBGE code and official name (with accents)
     */
    public function findMunicipality(string $state, string $city): array
    {
        $wanted = $this->normalizer->normalizeText($city);

        foreach ($this->listMunicipalities($state) as $municipality) {
            if ($this->normalizer->normalizeText($municipality['name']) === $wanted) {
                return $municipality;
            }
        }

        throw new RuntimeException("Municipality '{$city}' not found in " . strtoupper($state) . '.');
    }

    /**
     * Every municipality of a state, from IBGE's localities API.
     *
     * @return array<int, array{code: int, name: string}>
     */
    public function listMunicipalities(string $state): array
    {
        $state = strtoupper($state);
        $municipalities = $this->withRetries(
            fn () => $this->httpClient->getJson("{$this->localitiesApiUrl}/estados/{$state}/municipios")
        );

        if ($municipalities === null) {
            throw new RuntimeException("Could not list the municipalities of {$state} from IBGE.");
        }

        return array_values(array_map(
            fn (array $municipality) => ['code' => (int) $municipality['id'], 'name' => (string) $municipality['nome']],
            array_filter($municipalities, fn ($municipality) => isset($municipality['id'], $municipality['nome']))
        ));
    }

    /**
     * @return string path of the extracted CSV
     */
    public function fetchCsv(string $state, int $code): string
    {
        $dir = "{$this->dataDir}/{$code}";
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            throw new RuntimeException("Cannot create {$dir}.");
        }

        $zipPath = "{$dir}/cnefe.zip";
        if (!is_file($zipPath)) {
            // Downloaded under another name and renamed only when complete: an
            // interrupted run (Ctrl+C in a long --all) never leaves a cut zip
            // in the cache.
            $url = $this->findZipUrl($state, $code);
            $partPath = "{$zipPath}.part";
            if (!$this->withRetries(fn () => $this->httpClient->download($url, $partPath, self::DOWNLOAD_TIMEOUT_SECONDS) ?: null)) {
                throw new RuntimeException("Download failed: {$url}");
            }
            rename($partPath, $zipPath);
        }

        return $this->extractCsv($zipPath, $dir);
    }

    /**
     * The extracted CSV is about 7x its zip and can be extracted again from
     * the cached zip: dropping it keeps a whole-country import within disk.
     */
    public function discardCsv(string $csvPath): void
    {
        @unlink($csvPath);
    }

    /**
     * Files are named "<code>_<NAME>.zip" inside "<state code>_<UF>/"; the
     * name part is not reliably derivable (spaces, apostrophes), so the
     * directory listing is searched for the code instead.
     *
     * The listing is kept on disk: a state's batch would otherwise fetch the
     * same page once per city (645 times for SP). It is fetched again only
     * when it lacks the city being looked up.
     */
    private function findZipUrl(string $state, int $code): string
    {
        $folder = $this->stateFolderUrl($state);
        $file = $this->zipName($this->listing($state), $code)
            ?? $this->zipName($this->listing($state, refresh: true), $code);

        if ($file === null) {
            throw new RuntimeException("CNEFE file for municipality {$code} not found in {$folder}");
        }

        return $folder . $file;
    }

    /**
     * Approximate size of each municipality's zip, as IBGE's listing shows it
     * ("3.3M"). Lets a batch start with the biggest cities, so the slowest
     * one (São Paulo: 177 MB, minutes) does not start last.
     *
     * @return array<int, int> IBGE code => bytes
     */
    public function zipSizes(string $state): array
    {
        $pattern = '/href="(\d+)_[^"]*\.zip".*?<td align="right">[^<]*<\/td><td align="right">\s*([\d.]+)([KMG]?)\s*<\/td>/';
        preg_match_all($pattern, $this->listing($state), $matches, PREG_SET_ORDER);

        $sizes = [];
        foreach ($matches as [, $code, $value, $unit]) {
            $sizes[(int) $code] = (int) ((float) $value * (['K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3][$unit] ?? 1));
        }

        return $sizes;
    }

    private function stateFolderUrl(string $state): string
    {
        $code = BrazilianState::ibgeCode($state);

        return sprintf('%s/%d_%s/', $this->cnefeBaseUrl, $code, strtoupper($state));
    }

    /**
     * The state's directory listing. Kept on disk: a state's batch would
     * otherwise fetch the same page once per city (645 times for SP).
     * $refresh fetches it again, for a city the cached copy lacks.
     */
    private function listing(string $state, bool $refresh = false): string
    {
        $cachePath = sprintf('%s/listing-%s.html', $this->dataDir, strtoupper($state));
        if (!$refresh && is_file($cachePath)) {
            return (string) file_get_contents($cachePath);
        }

        $folder = $this->stateFolderUrl($state);
        $listing = $this->withRetries(fn () => $this->httpClient->getText($folder));
        if ($listing === null) {
            throw new RuntimeException("Could not read {$folder} (see the error log for the network error).");
        }

        // Written whole under another name, then renamed: parallel workers
        // never read a half-written listing.
        if (!is_dir($this->dataDir)) {
            @mkdir($this->dataDir, 0775, true);
        }
        $partPath = $cachePath . '.' . getmypid();
        file_put_contents($partPath, $listing);
        rename($partPath, $cachePath);

        return $listing;
    }

    private function zipName(string $listing, int $code): ?string
    {
        return preg_match('/href="(' . $code . '_[^"]+\.zip)"/', $listing, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * Runs a network call until it gives a non-null answer, waiting a little
     * longer before each new try: a batch of thousands of downloads meets
     * passing DNS and connection hiccups that a second try gets through.
     *
     * @template T
     * @param callable(): (T|null) $call
     * @return T|null
     */
    private function withRetries(callable $call): mixed
    {
        $result = $call();

        foreach ($this->retryDelaysMs as $delayMs) {
            if ($result !== null) {
                break;
            }
            usleep($delayMs * 1000);
            $result = $call();
        }

        return $result;
    }

    private function extractCsv(string $zipPath, string $dir): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is required to import CNEFE files.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            // Removed so the next run downloads it again instead of failing
            // on the same file forever.
            @unlink($zipPath);
            throw new RuntimeException("Invalid zip file: {$zipPath} (removed; run again to download it).");
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (str_ends_with(strtolower($name), '.csv')) {
                    // basename(): never trust paths inside an archive. Always
                    // extracted afresh: a copy cut short by a killed run must
                    // not be reused.
                    $target = $dir . '/' . basename($name);
                    if (!copy("zip://{$zipPath}#{$name}", $target)) {
                        throw new RuntimeException("Cannot extract {$name} from {$zipPath}.");
                    }

                    return $target;
                }
            }
        } finally {
            $zip->close();
        }

        throw new RuntimeException("No CSV inside {$zipPath}.");
    }
}
