<?php

declare(strict_types=1);

namespace PosAdmin\Service;

final class FiscalCupoInternalAuth
{
    public function assertAuthorized(): void
    {
        $configured = trim((string)($_ENV['FISCAL_CUPOS_INTERNAL_SECRET'] ?? ''));
        if ($configured === '') {
            throw new \RuntimeException('FISCAL_CUPOS_INTERNAL_AUTH_MISCONFIGURED');
        }
        $provided = trim((string)($_SERVER['HTTP_X_BERSANO_INTERNAL_KEY'] ?? ''));
        if ($provided === '' || !hash_equals($configured, $provided)) {
            throw new \RuntimeException('FISCAL_CUPOS_INTERNAL_UNAUTHORIZED');
        }
    }
}
