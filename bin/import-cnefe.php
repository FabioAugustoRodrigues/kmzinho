#!/usr/bin/env php
<?php

/*
| Imports CNEFE (IBGE 2022 Census addresses) into the local address base.
| Re-importing a city replaces its previous import.
|
|   php bin/import-cnefe.php SP Limeira                one municipality
|   php bin/import-cnefe.php --state SP [--jobs 8]     every municipality of a state
|   php bin/import-cnefe.php --all [--jobs 8]          every municipality of Brazil
|
| --state and --all import several cities at once (--jobs, default 4), each
| in its own PHP process. They skip cities already imported, so a stopped
| run resumes where it left off; add --force to import them again. They go
| on past a failing city and list the failures at the end (exit code 1).
|
|   docker compose exec api php bin/import-cnefe.php --all --jobs 8
*/

use app\domain\geo\BrazilianState;
use app\domain\service\CnefeImportService;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../app/config/config.php';

const USAGE = <<<TXT
Usage:
  php bin/import-cnefe.php <UF> <municipality>
  php bin/import-cnefe.php --state <UF> [--jobs N] [--force]
  php bin/import-cnefe.php --all [--jobs N] [--force]

TXT;

const DEFAULT_JOBS = 4;

/**
 * Memory grows with a city's number of streets, never its rows: São Paulo,
 * the largest (50k streets, 5.6M rows), peaks near 115 MB. php.ini's usual
 * 128M is too close, so the limit is raised to this (never lowered).
 */
const MIN_MEMORY = '512M';

/** Internal: what each parallel worker process runs (see runBatch()). */
const WORKER_FLAG = '--worker';

raiseMemoryLimit(MIN_MEMORY);

$args = array_slice($argv, 1);

if (($args[0] ?? null) === WORKER_FLAG && count($args) === 4) {
    runWorker($args[1], (int) $args[2], $args[3]);
}

$force = in_array('--force', $args, true);
$args = array_values(array_filter($args, fn ($arg) => $arg !== '--force'));

$jobs = DEFAULT_JOBS;
$jobsAt = array_search('--jobs', $args, true);
if ($jobsAt !== false) {
    $jobs = (int) ($args[$jobsAt + 1] ?? 0);
    array_splice($args, $jobsAt, 2);
    if ($jobs < 1) {
        fwrite(STDERR, "--jobs needs a number from 1 up.\n" . USAGE);
        exit(1);
    }
}

if (($args[0] ?? null) === '--all' && count($args) === 1) {
    $states = BrazilianState::codes();
} elseif (($args[0] ?? null) === '--state' && count($args) === 2) {
    $states = [strtoupper($args[1])];
} elseif (count($args) === 2 && !str_starts_with($args[0], '--') && !$force && $jobsAt === false) {
    $states = null;
} else {
    fwrite(STDERR, USAGE);
    exit(1);
}

foreach ($states ?? [$args[0]] as $state) {
    if (!BrazilianState::isValid($state)) {
        fwrite(STDERR, "Unknown state '{$state}'.\n" . USAGE);
        exit(1);
    }
}

if ($states === null) {
    importOne(service(), $args[0], $args[1]);
} else {
    runBatch(service(), $states, $force, $jobs);
}

function raiseMemoryLimit(string $minimum): void
{
    $bytes = fn (string $value) => (int) $value * (['K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3][strtoupper(substr($value, -1))] ?? 1);
    $current = (string) ini_get('memory_limit');

    if ($current !== '-1' && $bytes($current) < $bytes($minimum)) {
        ini_set('memory_limit', $minimum);
    }
}

function service(): CnefeImportService
{
    return (require __DIR__ . '/../app/config/container.php')->get(CnefeImportService::class);
}

function importOne(CnefeImportService $service, string $state, string $city): void
{
    try {
        $start = microtime(true);
        $result = $service->import($state, $city);

        printf(
            "Imported %s (%d): %d streets, %d house numbers in %.1fs.\n",
            $result['name'],
            $result['code'],
            $result['streets'],
            $result['addresses'],
            microtime(true) - $start
        );
    } catch (Throwable $e) {
        error_log('[CNEFE IMPORT] ' . $e->getMessage());
        fwrite(STDERR, 'Import failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

/**
 * Imports one city and prints the outcome as a single JSON line for the
 * parent process. A separate process per city keeps memory per city and
 * lets a crash cost one city, not a whole worker's share.
 */
function runWorker(string $state, int $code, string $name): never
{
    try {
        $result = service()->importMunicipality($state, ['code' => $code, 'name' => $name]);
        echo json_encode(['ok' => true, 'streets' => $result['streets'], 'addresses' => $result['addresses']]), "\n";
        exit(0);
    } catch (Throwable $e) {
        error_log("[CNEFE IMPORT] {$state} {$code} {$name}: " . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]), "\n";
        exit(1);
    }
}

/**
 * Runs up to $jobs worker processes at a time, handing out the next city
 * whenever one finishes, so one big city never holds back a fixed share of
 * the list.
 *
 * @param string[] $states
 */
function runBatch(CnefeImportService $service, array $states, bool $force, int $jobs): void
{
    $start = microtime(true);
    $queue = [];
    $skipped = 0;
    $failures = [];

    foreach ($states as $state) {
        try {
            $list = $service->pendingMunicipalities($state, $force);
        } catch (Throwable $e) {
            error_log("[CNEFE IMPORT] {$state}: " . $e->getMessage());
            $failures[] = "{$state} (whole state): " . $e->getMessage();
            echo "[{$state}] FAILED to list municipalities - " . $e->getMessage() . "\n";
            continue;
        }

        $skipped += $list['skipped'];
        foreach ($list['pending'] as $municipality) {
            $queue[] = ['state' => $state, 'code' => $municipality['code'], 'name' => $municipality['name'], 'size' => $municipality['size']];
        }
    }

    // Biggest first across all states, so the longest cities overlap with
    // the many small ones instead of running alone at the end.
    usort($queue, fn ($a, $b) => $b['size'] <=> $a['size']);

    $total = count($queue);
    printf("%d cities to import (%d already imported), %d at a time.\n", $total, $skipped, $jobs);

    $running = [];
    $done = 0;
    $imported = 0;

    while (!empty($queue) || !empty($running)) {
        while (count($running) < $jobs && !empty($queue)) {
            $city = array_shift($queue);
            $running[] = startWorker($city);
        }

        foreach (waitForAny($running) as $index) {
            $worker = $running[$index];
            unset($running[$index]);
            $result = finishWorker($worker);
            $city = $worker['city'];
            $done++;

            $prefix = sprintf('[%d/%d] %s %s', $done, $total, $city['state'], $city['name']);
            if ($result['ok']) {
                $imported++;
                printf(
                    "%s: %d streets, %d house numbers in %.1fs\n",
                    $prefix,
                    $result['streets'],
                    $result['addresses'],
                    microtime(true) - $worker['started']
                );
            } else {
                $failures[] = "{$city['state']} {$city['name']} ({$city['code']}): {$result['error']}";
                echo "{$prefix}: FAILED - {$result['error']}\n";
            }
        }
        $running = array_values($running);
    }

    printf(
        "\nDone in %.1f min: %d imported, %d already imported, %d failed.\n",
        (microtime(true) - $start) / 60,
        $imported,
        $skipped,
        count($failures)
    );

    if (!empty($failures)) {
        echo "Failed (run the command again, without --force, to retry only these):\n  " . implode("\n  ", $failures) . "\n";
        exit(1);
    }
}

/**
 * @param array{state: string, code: int, name: string} $city
 *
 * @return array{city: array, process: resource, stdout: resource, output: string, started: float}
 */
function startWorker(array $city): array
{
    // The parent's memory_limit (e.g. -d memory_limit=...) is passed on:
    // a child process would otherwise start from php.ini's.
    $command = [
        PHP_BINARY, '-d', 'memory_limit=' . ini_get('memory_limit'),
        __FILE__, WORKER_FLAG, $city['state'], (string) $city['code'], $city['name'],
    ];

    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException("Cannot start a worker for {$city['name']}.");
    }
    stream_set_blocking($pipes[1], false);

    return ['city' => $city, 'process' => $process, 'stdout' => $pipes[1], 'output' => '', 'started' => microtime(true)];
}

/**
 * Blocks until at least one worker has closed its output (i.e. finished).
 *
 * @param array<int, array{stdout: resource, output: string}> $running passed by reference to collect output
 *
 * @return int[] indexes of the finished workers
 */
function waitForAny(array &$running): array
{
    while (true) {
        $read = array_map(fn ($worker) => $worker['stdout'], $running);
        $write = null;
        $except = null;

        if (stream_select($read, $write, $except, 1) === false) {
            continue;
        }

        $finished = [];
        foreach ($running as $index => $worker) {
            $running[$index]['output'] .= (string) stream_get_contents($worker['stdout']);
            if (feof($worker['stdout'])) {
                $finished[] = $index;
            }
        }

        if (!empty($finished)) {
            return $finished;
        }
    }
}

/**
 * @return array{ok: bool, streets?: int, addresses?: int, error?: string}
 */
function finishWorker(array $worker): array
{
    fclose($worker['stdout']);
    $exitCode = proc_close($worker['process']);

    $lines = array_filter(explode("\n", trim($worker['output'])));
    $result = json_decode((string) end($lines), true);

    if (!is_array($result) || !isset($result['ok'])) {
        return ['ok' => false, 'error' => "worker exited with code {$exitCode} without a result (see the error log)"];
    }

    return $result;
}
