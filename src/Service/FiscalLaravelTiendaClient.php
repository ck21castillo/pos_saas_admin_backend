<?php

declare(strict_types=1);

namespace PosAdmin\Service;

/**
 * Cliente de solo lectura para la bolsa fiscal de Laravel.
 * La respuesta se reduce a campos comerciales seguros antes de persistirla.
 */
final class FiscalLaravelTiendaClient
{
    private const ENDPOINT = '/api/v1/tienda/compras';
    private const MAX_PAGES = 1000;

    /** @var callable(string,array<int,string>,int):array{status:int,body:string}|null */
    private $transport;

    /** @param array<string,mixed>|null $config */
    public function __construct(?array $config = null, ?callable $transport = null)
    {
        $config ??= $_ENV;
        $baseUrl = rtrim(trim((string)($config['FISCAL_LARAVEL_BASE_URL'] ?? '')), '/');
        $token = trim((string)($config['FISCAL_LARAVEL_API_TOKEN'] ?? ''));
        $timeout = (int)($config['FISCAL_LARAVEL_TIMEOUT_SECONDS'] ?? 20);

        if ($baseUrl === '' || !preg_match('#^https?://[^/]+(?:/.*)?$#i', $baseUrl) || $token === '') {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_CONFIG_MISSING');
        }

        $this->baseUrl = $baseUrl;
        $this->token = $token;
        $this->timeoutSeconds = max(1, min(60, $timeout));
        $this->transport = $transport;
    }

    private string $baseUrl;
    private string $token;
    private int $timeoutSeconds;

    /**
     * @return array{cupos_disponibles:int,compras:list<array<string,mixed>>,pages:int,response_hash:string,observado_en:string}
     */
    public function fetchPurchases(): array
    {
        $page = 1;
        $lastPage = 1;
        $externalBalance = null;
        $purchases = [];

        do {
            $payload = $this->requestPage($page);
            $data = $payload['data'] ?? null;
            if (!is_array($data)) {
                throw new FiscalLaravelClientException('FISCAL_LARAVEL_RESPONSE_INVALID');
            }
            if ($page === 1) {
                $externalBalance = $this->nonNegativeInteger($data['cupos_disponibles'] ?? null);
                if ($externalBalance === null) {
                    throw new FiscalLaravelClientException('FISCAL_LARAVEL_RESPONSE_INVALID');
                }
            }

            [$items, $detectedPage, $detectedLastPage] = $this->purchasePage($data);
            foreach ($items as $item) {
                $purchases[] = $this->normalizePurchase($item);
            }
            $lastPage = max($lastPage, $detectedLastPage);
            if ($detectedPage !== $page || $page > self::MAX_PAGES || $page > $lastPage) {
                throw new FiscalLaravelClientException('FISCAL_LARAVEL_RESPONSE_INVALID');
            }
            $page++;
        } while ($page <= $lastPage);

        usort($purchases, static fn (array $a, array $b): int => strcmp((string)$a['id_compra_laravel'], (string)$b['id_compra_laravel']));
        $deduplicated = [];
        foreach ($purchases as $purchase) {
            $deduplicated[(string)$purchase['id_compra_laravel']] = $purchase;
        }
        $purchases = array_values($deduplicated);
        $hashInput = json_encode(['cupos_disponibles' => $externalBalance, 'compras' => $purchases], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        // The coordinator lease, not this timestamp, excludes remote sends.
        // This marks when the full multi-page response was safely observed.
        $observedAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.uP');

        return [
            'cupos_disponibles' => $externalBalance,
            'compras' => $purchases,
            'pages' => $lastPage,
            'response_hash' => hash('sha256', $hashInput),
            'observado_en' => $observedAt,
        ];
    }

    /** @return array<string,mixed> */
    private function requestPage(int $page): array
    {
        $url = $this->endpointUrl($page);
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $this->token,
        ];

        try {
            $response = $this->transport !== null
                ? ($this->transport)($url, $headers, $this->timeoutSeconds)
                : $this->curlGet($url, $headers);
        } catch (FiscalLaravelClientException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_NETWORK_ERROR');
        }

        $status = (int)($response['status'] ?? 0);
        if ($status === 401) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_UNAUTHORIZED');
        }
        if ($status === 403) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_FORBIDDEN');
        }
        if ($status < 200 || $status >= 300) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_REQUEST_FAILED');
        }

        try {
            $decoded = json_decode((string)($response['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_RESPONSE_INVALID');
        }
        if (!is_array($decoded)) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_RESPONSE_INVALID');
        }
        return $decoded;
    }

    /** @param array<int,string> $headers @return array{status:int,body:string} */
    private function curlGet(string $url, array $headers): array
    {
        if (!function_exists('curl_init')) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_HTTP_UNAVAILABLE');
        }
        $curl = curl_init($url);
        if ($curl === false) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_HTTP_UNAVAILABLE');
        }
        curl_setopt_array($curl, [
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($curl);
        $errno = curl_errno($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($body === false || $errno !== 0) {
            throw new FiscalLaravelClientException($errno === CURLE_OPERATION_TIMEDOUT ? 'FISCAL_LARAVEL_TIMEOUT' : 'FISCAL_LARAVEL_NETWORK_ERROR');
        }
        return ['status' => $status, 'body' => (string)$body];
    }

    private function endpointUrl(int $page): string
    {
        return $this->baseUrl . self::ENDPOINT . '?page=' . max(1, $page);
    }

    /** @param array<string,mixed> $data @return array{0:list<array<string,mixed>>,1:int,2:int} */
    private function purchasePage(array $data): array
    {
        $purchases = $data['compras'] ?? [];
        if (!is_array($purchases)) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_RESPONSE_INVALID');
        }
        if (array_is_list($purchases)) {
            return [$purchases, 1, 1];
        }
        $items = $purchases['data'] ?? null;
        if (!is_array($items) || !array_is_list($items)) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_RESPONSE_INVALID');
        }
        $current = $this->nonNegativeInteger($purchases['current_page'] ?? 1);
        $last = $this->nonNegativeInteger($purchases['last_page'] ?? 1);
        if ($current === null || $last === null || $current < 1 || $last < $current) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_RESPONSE_INVALID');
        }
        return [$items, $current, $last];
    }

    /** @param array<string,mixed> $purchase @return array<string,mixed> */
    private function normalizePurchase(array $purchase): array
    {
        $id = trim((string)($purchase['id'] ?? $purchase['id_compra'] ?? ''));
        $total = $this->nonNegativeInteger($purchase['cantidad_total'] ?? null);
        $used = $this->nonNegativeInteger($purchase['cantidad_usada'] ?? null);
        $available = $this->nonNegativeInteger($purchase['cantidad_disponible'] ?? null);
        if ($id === '' || $total === null || $used === null || $available === null) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_RESPONSE_INVALID');
        }
        return [
            'id_compra_laravel' => $id,
            'codigo_paquete' => $this->nullableString($purchase['codigo_paquete'] ?? null, 120),
            'nombre_paquete' => $this->nullableString($purchase['nombre_paquete'] ?? null, 255),
            'estado' => strtoupper($this->nullableString($purchase['estado'] ?? null, 60) ?? 'DESCONOCIDO'),
            'cantidad_total' => $total,
            'cantidad_usada' => $used,
            'cantidad_disponible' => $available,
            'fecha_compra' => $this->nullableDate($purchase['fecha_compra'] ?? null),
            'fecha_activacion' => $this->nullableDate($purchase['fecha_activacion'] ?? null),
            'fecha_vencimiento' => $this->nullableDate($purchase['fecha_vencimiento'] ?? null),
        ];
    }

    private function nonNegativeInteger(mixed $value): ?int
    {
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int)$value < 0) {
            return null;
        }
        return (int)$value;
    }

    private function nullableString(mixed $value, int $maxLength): ?string
    {
        if ($value === null) return null;
        $value = trim((string)$value);
        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }

    private function nullableDate(mixed $value): ?string
    {
        if ($value === null || trim((string)$value) === '') return null;
        try {
            return (new \DateTimeImmutable((string)$value))->format('Y-m-d');
        } catch (\Throwable) {
            throw new FiscalLaravelClientException('FISCAL_LARAVEL_RESPONSE_INVALID');
        }
    }
}
