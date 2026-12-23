<?php
// src/Http/ApiException.php
declare(strict_types=1);

namespace Franwil\Http;

use RuntimeException;

final class ApiException extends RuntimeException
{
    /** @param array<string,string> $details Errores por campo (validación). */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = []
    ) {
        parent::__construct($message, $status);
    }
}
