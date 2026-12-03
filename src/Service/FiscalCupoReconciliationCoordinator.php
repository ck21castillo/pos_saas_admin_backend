<?php

declare(strict_types=1);

namespace PosAdmin\Service;

use PDO;

/** Claims the durable lease before the external read and always releases it. */
final class FiscalCupoReconciliationCoordinator
{
    public function __construct(
        private readonly FiscalCupoConciliationLeaseService $lease = new FiscalCupoConciliationLeaseService(),
        private readonly FiscalCupoSyncService $sync = new FiscalCupoSyncService(),
    ) {
    }

    /** @return array<string,mixed> */
    public function synchronize(PDO $pdo, FiscalLaravelTiendaClient $client, int $actorId = 0, string $actorEmail = ''): array
    {
        $token = $this->lease->claim($pdo);
        try {
            // There is deliberately no database transaction while this call runs.
            $snapshot = $client->fetchPurchases();
            return $this->sync->apply($pdo, $snapshot, $token, $actorId, $actorEmail);
        } finally {
            $this->lease->release($pdo, $token);
        }
    }
}
