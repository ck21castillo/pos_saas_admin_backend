<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use PosAdmin\Core\Database;
use PosAdmin\Service\FiscalCupoSyncService;
use PosAdmin\Service\FiscalCupoReconciliationCoordinator;
use PosAdmin\Service\FiscalLaravelClientException;
use PosAdmin\Service\FiscalLaravelTiendaClient;

function fiscalSyncOutput(array $payload): void
{
    fwrite(STDOUT, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
}

try {
    Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
    $options = getopt('', ['dry-run', 'apply']);
    $dryRun = array_key_exists('dry-run', $options);
    $apply = array_key_exists('apply', $options);
    if ($dryRun === $apply) throw new InvalidArgumentException('USAR_EXACTAMENTE_DRY_RUN_O_APPLY');

    $client = new FiscalLaravelTiendaClient();
    $pdo = Database::getConnection();
    $sync = new FiscalCupoSyncService();
    if ($dryRun) {
        // A dry-run never writes a lease or creates a reconciliation anchor.
        $snapshot = $client->fetchPurchases();
        fiscalSyncOutput(['ok' => true, 'modo' => 'DRY_RUN', 'sincronizacion' => $sync->preview($pdo, $snapshot)]);
        exit(0);
    }
    $result = (new FiscalCupoReconciliationCoordinator(sync: $sync))->synchronize($pdo, $client);
    fiscalSyncOutput(['ok' => true, 'modo' => 'APPLY', 'sincronizacion' => $result]);
    exit(0);
} catch (FiscalLaravelClientException $e) {
    try {
        $pdo = Database::getConnection();
        (new FiscalCupoSyncService())->recordFailure($pdo, $e);
    } catch (Throwable) {
        // Never replace the original safe external code with a technical error.
    }
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $e->safeCode()], JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, json_encode(['ok' => false, 'error' => 'FISCAL_CUPO_SYNC_FATAL'], JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
}
