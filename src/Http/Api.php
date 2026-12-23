<?php
// src/Http/Api.php
declare(strict_types=1);

namespace Franwil\Http;

use RuntimeException;
use Throwable;

final class Api
{
    /**
     * Ejecuta un handler que devuelve [status, body] y traduce cualquier excepción a JSON limpio.
     *
     * @param callable():array{0:int,1:array<string,mixed>} $handler
     */
    public static function run(string $allowedMethod, callable $handler): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        // Las respuestas contienen datos personales y de canje: nunca deben cachearse.
        header('Cache-Control: no-store');

        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== $allowedMethod) {
                header('Allow: ' . $allowedMethod);
                throw new ApiException(405, 'METHOD_NOT_ALLOWED', "Use el método {$allowedMethod}.");
            }
            [$status, $body] = $handler();
        } catch (Throwable $e) {
            [$status, $body] = self::errorResponse($e);
        }

        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string,mixed> Cuerpo JSON si Content-Type lo indica; si no, $_POST (multipart/form). */
    public static function input(): array
    {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') === false) {
            return $_POST;
        }

        $decoded = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($decoded)) {
            throw new ApiException(400, 'INVALID_JSON', 'El cuerpo de la petición no es JSON válido.');
        }

        return $decoded;
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private static function errorResponse(Throwable $e): array
    {
        if ($e instanceof ApiException) {
            return self::error($e->status, $e->errorCode, $e->getMessage(), $e->details);
        }

        // AuthService::requireRole lanza RuntimeException con 401/403.
        if ($e instanceof RuntimeException && $e->getCode() === 401) {
            return self::error(401, 'UNAUTHENTICATED', $e->getMessage());
        }
        if ($e instanceof RuntimeException && $e->getCode() === 403) {
            return self::error(403, 'FORBIDDEN', $e->getMessage());
        }

        // El detalle interno va al log, nunca al cliente.
        error_log((string) $e);

        return self::error(500, 'INTERNAL_ERROR', 'Error interno. Intente de nuevo más tarde.');
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private static function error(int $status, string $code, string $message, array $details = []): array
    {
        $error = ['code' => $code, 'message' => $message] + ($details === [] ? [] : ['details' => $details]);

        return [$status, ['ok' => false, 'error' => $error]];
    }
}
