<?php

declare(strict_types=1);

namespace PosAdmin\Controller;

use PosAdmin\Core\Database;
use PosAdmin\Core\Response;
use PosAdmin\Service\FiscalCupoInternalAuth;
use PosAdmin\Service\FiscalCupoReservationService;

/** Canal servidor-a-servidor para POS; no acepta JWT ni cookies. */
final class InternalFiscalCupoController
{
    public function __construct(
        private readonly FiscalCupoInternalAuth $auth = new FiscalCupoInternalAuth(),
        private readonly FiscalCupoReservationService $reservations = new FiscalCupoReservationService(),
    ) {
    }

    /** @param array<string,mixed> $body */
    public function reserve(array $body): void
    {
        $this->write(fn (): array => ['reserva' => $this->reservations->reserve(Database::getConnection(), $body)]);
    }

    /** @param array<string,mixed> $body */
    public function consume(int $idReservation, array $body): void
    {
        $this->write(fn (): array => ['reserva' => $this->reservations->consume(Database::getConnection(), $idReservation, $body)]);
    }

    /** Alias semántico del consumo final; DIAN ya aceptó el documento. */
    public function dianAccepted(int $idReservation, array $body): void
    {
        $this->write(fn (): array => ['reserva' => $this->reservations->dianAccepted(Database::getConnection(), $idReservation, $body)]);
    }

    /** @param array<string,mixed> $body */
    public function release(int $idReservation, array $body): void
    {
        $this->write(fn (): array => ['reserva' => $this->reservations->release(Database::getConnection(), $idReservation, $body)]);
    }

    /** @param array<string,mixed> $body */
    public function remoteSendStarted(int $idReservation, array $body): void
    {
        $this->write(fn (): array => ['reserva' => $this->reservations->remoteSendStarted(Database::getConnection(), $idReservation, $body)]);
    }

    /** @param array<string,mixed> $body */
    public function remoteNotAccepted(int $idReservation, array $body): void
    {
        $this->write(fn (): array => ['reserva' => $this->reservations->remoteNotAccepted(Database::getConnection(), $idReservation, $body)]);
    }

    /** @param array<string,mixed> $body */
    public function remoteReservationAccepted(int $idReservation, array $body): void
    {
        $this->write(fn (): array => ['reserva' => $this->reservations->remoteReservationAccepted(Database::getConnection(), $idReservation, $body)]);
    }

    /** @param array<string,mixed> $body */
    public function remoteReleaseConfirmed(int $idReservation, array $body): void
    {
        $this->write(fn (): array => ['reserva' => $this->reservations->remoteReleaseConfirmed(Database::getConnection(), $idReservation, $body)]);
    }

    public function summary(int $idEmpresa): void
    {
        $this->write(fn (): array => ['resumen' => $this->reservations->companySummary(Database::getConnection(), $idEmpresa)]);
    }

    private function write(callable $callback): void
    {
        try {
            $this->auth->assertAuthorized();
            Response::json(array_merge(['ok' => true], $callback()));
        } catch (\InvalidArgumentException $e) {
            Response::json(['error' => 'VALIDATION', 'message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            $code = $e->getMessage();
            $status = match ($code) {
                'FISCAL_CUPOS_INTERNAL_UNAUTHORIZED' => 401,
                'FISCAL_CUPOS_INTERNAL_AUTH_MISCONFIGURED',
                'FISCAL_CUPOS_SCHEMA_MISSING',
                'FISCAL_CUPOS_RESERVAS_SCHEMA_MISSING',
                'FISCAL_CUPOS_CONCILIACION_SCHEMA_MISSING' => 503,
                'FISCAL_CUPO_RESERVA_NO_ENCONTRADA' => 404,
                'FISCAL_CUPO_SIN_ASIGNACION_VIGENTE',
                'FISCAL_CUPO_AGOTADO',
                'FISCAL_CUPO_ASIGNACION_VENCIDA',
                'FISCAL_CUPO_RESERVA_CONFLICTO',
                'FISCAL_CUPO_RESERVA_REMOTA_REQUERIDA',
                'FISCAL_CUPO_LIBERACION_REMOTA_REQUERIDA',
                'FISCAL_CUPO_EVENTO_REMOTO_CONFLICTO',
                'FISCAL_CUPO_ENVIO_REMOTO_YA_ACEPTADO',
                'FISCAL_CUPO_ENVIO_REMOTO_NO_ENCONTRADO',
                'FISCAL_CUPO_ENVIO_REMOTO_NO_ACEPTADO_CONFLICTO',
                'FISCAL_CUPOS_CONCILIACION_EN_CURSO',
                'FISCAL_CUPOS_ENVIO_REMOTO_INCIERTO',
                'FISCAL_CUPO_TRANSICION_INVALIDA' => 409,
                default => 400,
            };
            Response::json(['error' => $code], $status);
        } catch (\Throwable) {
            Response::json(['error' => 'SERVER_ERROR'], 500);
        }
    }
}
