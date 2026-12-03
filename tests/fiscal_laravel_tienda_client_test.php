<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use PosAdmin\Service\FiscalLaravelClientException;
use PosAdmin\Service\FiscalLaravelTiendaClient;

function expectFiscalClient(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$requests = [];
$client = new FiscalLaravelTiendaClient([
    'FISCAL_LARAVEL_BASE_URL' => 'http://laravel.local',
    'FISCAL_LARAVEL_API_TOKEN' => 'token-super-secreto-no-exponer',
    'FISCAL_LARAVEL_TIMEOUT_SECONDS' => '20',
], static function (string $url, array $headers, int $timeout) use (&$requests): array {
    $requests[] = ['url' => $url, 'headers' => $headers, 'timeout' => $timeout];
    $page = (int)(parse_url($url, PHP_URL_QUERY) === 'page=2' ? 2 : 1);
    $purchases = $page === 1
        ? [[
            'id' => 10,
            'estado' => 'ACTIVA',
            'codigo_paquete' => 'BOLSA_1000',
            'nombre_paquete' => 'Bolsa mil',
            'cantidad_total' => 1000,
            'cantidad_usada' => 100,
            'cantidad_disponible' => 900,
            'fecha_compra' => '2026-11-01',
            'fecha_activacion' => '2026-11-01',
            'fecha_vencimiento' => '2027-11-01',
        ]]
        : [[
            'id' => 11,
            'estado' => 'ACTIVA',
            'codigo_paquete' => 'BOLSA_2000',
            'nombre_paquete' => 'Bolsa dos mil',
            'cantidad_total' => 2000,
            'cantidad_usada' => 500,
            'cantidad_disponible' => 1500,
            'fecha_compra' => '2026-11-02',
            'fecha_activacion' => '2026-11-02',
            'fecha_vencimiento' => null,
        ]];
    return ['status' => 200, 'body' => json_encode(['data' => [
        'cupos_disponibles' => $page === 1 ? 2000 : 999999,
        'compras' => ['data' => $purchases, 'current_page' => $page, 'last_page' => 2],
    ]], JSON_THROW_ON_ERROR)];
});

$snapshot = $client->fetchPurchases();
expectFiscalClient($snapshot['cupos_disponibles'] === 2000, 'DEBE_USAR_CUPOS_DISPONIBLES_Y_NO_SUMAR_PAGINAS');
expectFiscalClient($snapshot['pages'] === 2 && count($snapshot['compras']) === 2, 'PAGINACION_LARAVEL_NO_RECIBIDA_COMPLETA');
expectFiscalClient(
    isset($snapshot['observado_en']) && (new DateTimeImmutable((string)$snapshot['observado_en'])) instanceof DateTimeImmutable,
    'SNAPSHOT_DEBE_CONSERVAR_INSTANTE_DE_OBSERVACION_EXTERNA'
);
expectFiscalClient(count($requests) === 2 && str_ends_with($requests[1]['url'], '?page=2'), 'PAGINACION_LARAVEL_NO_CONSULTADA');
expectFiscalClient(in_array('Accept: application/json', $requests[0]['headers'], true), 'ACCEPT_JSON_REQUERIDO');
expectFiscalClient(in_array('Authorization: Bearer token-super-secreto-no-exponer', $requests[0]['headers'], true), 'BEARER_REQUERIDO');
expectFiscalClient($requests[0]['timeout'] === 20, 'TIMEOUT_CONFIGURABLE_REQUERIDO');

$errorClient = new FiscalLaravelTiendaClient([
    'FISCAL_LARAVEL_BASE_URL' => 'http://laravel.local',
    'FISCAL_LARAVEL_API_TOKEN' => 'token-super-secreto-no-exponer',
], static fn (): array => ['status' => 401, 'body' => '{}']);
try {
    $errorClient->fetchPurchases();
    throw new RuntimeException('ERROR_LARAVEL_DEBIA_LANZAR_EXCEPCION');
} catch (FiscalLaravelClientException $e) {
    expectFiscalClient($e->safeCode() === 'FISCAL_LARAVEL_UNAUTHORIZED', 'CODIGO_SEGURO_401_INVALIDO');
    expectFiscalClient(!str_contains($e->getMessage(), 'token-super-secreto-no-exponer'), 'TOKEN_FILTRADO_EN_ERROR');
}

echo "Cliente tienda fiscal Laravel: OK\n";
