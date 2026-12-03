<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Dotenv\Dotenv;
use PosAdmin\Core\Database;
use PosAdmin\Service\FiscalCupoExpirationService;

try {
    Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
    $options = getopt('', ['dry-run', 'apply', 'limit::']);
    $dryRun = array_key_exists('dry-run', $options);
    $apply = array_key_exists('apply', $options);
    if ($dryRun === $apply) throw new InvalidArgumentException('USAR_EXACTAMENTE_DRY_RUN_O_APPLY');
    $limit = isset($options['limit']) ? (int)$options['limit'] : 100;
    if ($limit < 1 || $limit > 500) throw new InvalidArgumentException('FISCAL_CUPO_LIMIT_INVALIDO');

    $service = new FiscalCupoExpirationService();
    $pdo = Database::getConnection();
    $candidates = $service->candidates($pdo, $limit);
    if ($dryRun) {
        fwrite(STDOUT, json_encode(['ok' => true, 'modo' => 'DRY_RUN', 'candidatas' => $candidates], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
        exit(0);
    }
    $items = [];
    $errors = 0;
    foreach ($candidates as $candidate) {
        try {
            $items[] = $service->expire($pdo, (int)$candidate['id_asignacion']);
        } catch (Throwable) {
            $errors++;
            $items[] = ['id_asignacion' => (int)$candidate['id_asignacion'], 'estado' => 'ERROR'];
        }
    }
    fwrite(STDOUT, json_encode(['ok' => $errors === 0, 'modo' => 'APPLY', 'items' => $items, 'errores' => $errors], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
    exit($errors === 0 ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, json_encode(['ok' => false, 'error' => 'FISCAL_CUPO_VENCIMIENTO_FATAL'], JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
}
