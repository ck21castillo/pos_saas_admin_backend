<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use PosAdmin\Service\FiscalCupoInternalAuth;

function expectInternalFiscalAuth(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$savedEnvironment = $_ENV['FISCAL_CUPOS_INTERNAL_SECRET'] ?? null;
$savedHeader = $_SERVER['HTTP_X_BERSANO_INTERNAL_KEY'] ?? null;
$auth = new FiscalCupoInternalAuth();

try {
    unset($_ENV['FISCAL_CUPOS_INTERNAL_SECRET'], $_SERVER['HTTP_X_BERSANO_INTERNAL_KEY']);
    try {
        $auth->assertAuthorized();
        throw new RuntimeException('DEBIA_RECHAZAR_SECRETO_NO_CONFIGURADO');
    } catch (RuntimeException $e) {
        expectInternalFiscalAuth($e->getMessage() === 'FISCAL_CUPOS_INTERNAL_AUTH_MISCONFIGURED', 'CODIGO_DE_CONFIGURACION_INTERNA_INVALIDO');
    }

    $_ENV['FISCAL_CUPOS_INTERNAL_SECRET'] = 'secreto-interno-de-prueba';
    $_SERVER['HTTP_X_BERSANO_INTERNAL_KEY'] = 'incorrecto';
    try {
        $auth->assertAuthorized();
        throw new RuntimeException('DEBIA_RECHAZAR_SECRETO_INTERNO_INVALIDO');
    } catch (RuntimeException $e) {
        expectInternalFiscalAuth($e->getMessage() === 'FISCAL_CUPOS_INTERNAL_UNAUTHORIZED', 'CODIGO_DE_AUTORIZACION_INTERNA_INVALIDO');
    }

    $_SERVER['HTTP_X_BERSANO_INTERNAL_KEY'] = 'secreto-interno-de-prueba';
    $auth->assertAuthorized();
} finally {
    if ($savedEnvironment === null) unset($_ENV['FISCAL_CUPOS_INTERNAL_SECRET']);
    else $_ENV['FISCAL_CUPOS_INTERNAL_SECRET'] = $savedEnvironment;
    if ($savedHeader === null) unset($_SERVER['HTTP_X_BERSANO_INTERNAL_KEY']);
    else $_SERVER['HTTP_X_BERSANO_INTERNAL_KEY'] = $savedHeader;
}

echo "Autorizacion interna de cupos fiscales: OK\n";
