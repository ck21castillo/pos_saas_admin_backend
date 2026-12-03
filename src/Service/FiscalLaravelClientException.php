<?php

declare(strict_types=1);

namespace PosAdmin\Service;

final class FiscalLaravelClientException extends \RuntimeException
{
    public function __construct(private readonly string $safeCode)
    {
        parent::__construct($safeCode);
    }

    public function safeCode(): string
    {
        return $this->safeCode;
    }
}
