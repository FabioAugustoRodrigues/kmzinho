#!/usr/bin/env php
<?php

/*
| Imports CNEFE (IBGE 2022 Census addresses) into the local address base.
| Re-importing a city replaces its previous import.
|
|   php bin/import-cnefe.php SP Limeira          one municipality
|   php bin/import-cnefe.php --state SP          every municipality of a state
|   php bin/import-cnefe.php --all               every municipality of Brazil
|
| --state and --all skip cities already imported, so a stopped run resumes
| where it left off; add --force to import them again. They go on past a
| failing city and list the failures at the end (exit code 1).
|
|   docker compose exec api php bin/import-cnefe.php --all
*/

use app\domain\geo\BrazilianState;
use app\domain\service\CnefeImportService;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../app/config/config.php';

const USAGE = <<<TXT
Usage:
  php bin/import-cnefe.php <UF> <municipality>
  php bin/import-cnefe.php --state <UF> [--force]
  php bin/import-cnefe.php --all [--force]

TXT;

$args = array_slice($argv, 1);
$force = in_array('--force', $args, true);
$args = array_values(array_filter($args, fn ($arg) => $arg !== '--force'));

if (($args[0] ?? null) === '--all' && count($args) === 1) {
    $states = BrazilianState::codes();
} elseif (($args[0] ?? null) === '--state' && count($args) === 2) {
    $states = [strtoupper($args[1])];
} elseif (count($args) === 2 && !str_starts_with($args[0], '--') && !$force) {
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

$service = (require __DIR__ . '/../app/config/container.php')->get(CnefeImportService::class);

if ($states === null) {
    importOne($service, $args[0], $args[1]);
} else {
    importStates($service, $states, $force);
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
 * @param string[] $states
 */
function importStates(CnefeImportService $service, array $states, bool $force): void
{
    $start = microtime(true);
    $totals = ['imported' => 0, 'skipped' => 0];
    $failures = [];

    foreach ($states as $state) {
        $progress = function (array $city) use ($state): void {
            $prefix = sprintf('[%s %d/%d] %s', $state, $city['position'], $city['total'], $city['name']);

            echo match ($city['status']) {
                CnefeImportService::STATUS_IMPORTED => sprintf(
                    "%s: %d streets, %d house numbers in %.1fs\n",
                    $prefix,
                    $city['streets'],
                    $city['addresses'],
                    $city['seconds']
                ),
                CnefeImportService::STATUS_SKIPPED => "{$prefix}: already imported\n",
                default => "{$prefix}: FAILED - {$city['error']}\n",
            };
        };

        try {
            $summary = $service->importState($state, $force, $progress);
        } catch (Throwable $e) {
            // Only listing the state's municipalities can fail here: the
            // whole state is missed, the other states still run.
            error_log("[CNEFE IMPORT] {$state}: " . $e->getMessage());
            $failures[] = "{$state} (whole state): " . $e->getMessage();
            echo "[{$state}] FAILED - " . $e->getMessage() . "\n";
            continue;
        }

        $totals['imported'] += $summary['imported'];
        $totals['skipped'] += $summary['skipped'];
        foreach ($summary['failed'] as $failed) {
            $failures[] = "{$state} {$failed['name']} ({$failed['code']}): {$failed['error']}";
        }
    }

    printf(
        "\nDone in %.1f min: %d imported, %d already imported, %d failed.\n",
        (microtime(true) - $start) / 60,
        $totals['imported'],
        $totals['skipped'],
        count($failures)
    );

    if (!empty($failures)) {
        echo "Failed (run the command again, without --force, to retry only these):\n  " . implode("\n  ", $failures) . "\n";
        exit(1);
    }
}
