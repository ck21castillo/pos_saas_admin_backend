<?php

declare(strict_types=1);

namespace PosAdmin\Controller;

use PosAdmin\Core\Database;
use PosAdmin\Core\Response;
use PosAdmin\Service\FiscalCupoAssignmentService;
use PosAdmin\Service\FiscalCupoCapacityService;
use PosAdmin\Service\FiscalCupoReconciliationCoordinator;
use PosAdmin\Service\FiscalCupoSyncService;
use PosAdmin\Service\FiscalLaravelClientException;
use PosAdmin\Service\FiscalLaravelTiendaClient;

/** API interna: la bolsa Laravel no se expone a tenant ni al frontend publico. */
final class AdminFiscalCupoController
{
    private FiscalCupoCapacityService $capacity;
    private FiscalCupoSyncService $sync;
    private FiscalCupoAssignmentService $assignments;
    private FiscalCupoReconciliationCoordinator $reconciliation;

    public function __construct(
        ?FiscalCupoCapacityService $capacity = null,
        ?FiscalCupoSyncService $sync = null,
        ?FiscalCupoAssignmentService $assignments = null,
        ?FiscalCupoReconciliationCoordinator $reconciliation = null,
    ) {
        $this->capacity = $capacity ?? new FiscalCupoCapacityService();
        $this->sync = $sync ?? new FiscalCupoSyncService($this->capacity);
        $this->assignments = $assignments ?? new FiscalCupoAssignmentService($this->capacity);
        $this->reconciliation = $reconciliation ?? new FiscalCupoReconciliationCoordinator(sync: $this->sync);
    }

    public function summary(): void
    {
        $this->read(fn () => ['resumen' => $this->capacity->summary(Database::getConnection())]);
    }

    public function packages(): void
    {
        $this->read(fn () => ['items' => $this->sync->packages(Database::getConnection(), $this->queryInt('limit', 100), $this->queryInt('offset', 0))]);
    }

    public function sync(): void
    {
        try {
            $client = new FiscalLaravelTiendaClient();
            $result = $this->reconciliation->synchronize(Database::getConnection(), $client, $this->actorId(), $this->actorEmail());
            Response::json([
                'ok' => true,
                'sincronizacion' => $result,
                'resumen' => $this->capacity->summary(Database::getConnection()),
            ]);
        } catch (FiscalLaravelClientException $e) {
            try {
                $this->sync->recordFailure(Database::getConnection(), $e, $this->actorId(), $this->actorEmail());
            } catch (\Throwable) {
                // The original external failure remains safe even when persistence is unavailable.
            }
            Response::json(['error' => $e->safeCode()], 503);
        } catch (\RuntimeException $e) {
            $this->knownError($e);
        } catch (\Throwable $e) {
            $this->serverError($e);
        }
    }

    public function companyAssignments(int $idEmpresa): void
    {
        $this->read(fn () => [
            'id_empresa' => $idEmpresa,
            'items' => $this->assignments->companyAssignments(Database::getConnection(), $idEmpresa, $this->queryInt('limit', 100), $this->queryInt('offset', 0)),
        ]);
    }

    /** @param array<string,mixed> $body */
    public function createAssignment(int $idEmpresa, array $body): void
    {
        try {
            $item = $this->assignments->create(Database::getConnection(), $idEmpresa, $body, $this->actorId(), $this->actorEmail());
            Response::json(['ok' => true, 'item' => $item, 'resumen' => $this->capacity->summary(Database::getConnection())], 201);
        } catch (\InvalidArgumentException $e) {
            Response::json(['error' => 'VALIDATION', 'message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            $this->knownError($e);
        } catch (\Throwable $e) {
            $this->serverError($e);
        }
    }

    public function movements(int $idAssignment): void
    {
        $this->read(fn () => ['id_asignacion' => $idAssignment, 'items' => $this->assignments->movements(Database::getConnection(), $idAssignment)]);
    }

    private function read(callable $callback): void
    {
        try {
            Response::json(array_merge(['ok' => true], $callback()));
        } catch (\RuntimeException $e) {
            $this->knownError($e);
        } catch (\Throwable $e) {
            $this->serverError($e);
        }
    }

    private function knownError(\RuntimeException $e): void
    {
        $code = $e->getMessage();
        $status = match ($code) {
            'FISCAL_CUPOS_SCHEMA_MISSING',
            'FISCAL_CUPOS_CONCILIACION_SCHEMA_MISSING' => 503,
            'FISCAL_CUPO_ASIGNACION_NO_ENCONTRADA', 'FISCAL_CUPO_EMPRESA_NO_ACTIVA' => 404,
            'FISCAL_CUPO_CAPACIDAD_INSUFICIENTE',
            'FISCAL_CUPO_SALDO_NO_VERIFICADO',
            'FISCAL_CUPO_SALDO_DESACTUALIZADO',
            'FISCAL_CUPO_PERIODO_SOLAPADO',
            'FISCAL_CUPO_VIGENCIA_EXTERNA_INSUFICIENTE',
            'FISCAL_CUPO_SUSCRIPCION_NO_ACTIVA',
            'FISCAL_CUPOS_CONCILIACION_EN_CURSO',
            'FISCAL_CUPOS_ENVIO_REMOTO_INCIERTO' => 409,
            default => 400,
        };
        Response::json(['error' => $code], $status);
    }

    private function serverError(\Throwable $e): void
    {
        $payload = ['error' => 'SERVER_ERROR'];
        if (($_ENV['APP_DEBUG'] ?? '0') === '1') $payload['message'] = $e->getMessage();
        Response::json($payload, 500);
    }

    private function actorId(): int
    {
        return (int)($_REQUEST['adminId'] ?? 0);
    }

    private function actorEmail(): string
    {
        return (string)($_REQUEST['adminEmail'] ?? '');
    }

    private function queryInt(string $key, int $default): int
    {
        return isset($_GET[$key]) && filter_var($_GET[$key], FILTER_VALIDATE_INT) !== false
            ? (int)$_GET[$key]
            : $default;
    }
}
