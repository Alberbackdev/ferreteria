<?php
// src/Services/QrTokenService.php
declare(strict_types=1);

namespace Franwil\Services;

final class QrTokenService
{
    public function __construct(private readonly string $appKey)
    {
        // Una APP_KEY corta debilita todas las firmas; mejor fallar al construir.
        if (strlen($appKey) < 32) {
            throw new \InvalidArgumentException('APP_KEY debe tener al menos 32 caracteres.');
        }
    }

    /** Formato: base64url(json).base64url(hmac) */
    public function generatePayload(int $subscriptionId, string $qrSecret, string $window): string
    {
        $body = self::base64UrlEncode(json_encode(
            ['sid' => $subscriptionId, 'w' => $window],
            JSON_THROW_ON_ERROR
        ));

        return $body . '.' . self::base64UrlEncode($this->sign($body, $qrSecret));
    }

    /**
     * Devuelve el id de suscripción solo si firma y ventana son válidas.
     *
     * @param list<string> $allowedWindows
     */
    public function verifyPayload(string $payload, string $qrSecret, array $allowedWindows): ?int
    {
        $parts = explode('.', $payload);
        if (count($parts) !== 2) {
            return null;
        }
        [$body, $signature] = $parts;

        $givenSignature = self::base64UrlDecode($signature);
        if ($givenSignature === null) {
            return null;
        }

        // hash_equals evita filtrar por timing cuántos bytes de la firma coinciden.
        if (!hash_equals($this->sign($body, $qrSecret), $givenSignature)) {
            return null;
        }

        $data = $this->decodeBody($body);
        if ($data === null || !in_array($data['w'], $allowedWindows, true)) {
            return null;
        }

        return $data['sid'];
    }

    /**
     * Lee el id SIN verificar firma. Solo sirve para buscar el qr_secret en BD;
     * nunca debe usarse para autorizar nada sin pasar luego por verifyPayload().
     */
    public function peekSubscriptionId(string $payload): ?int
    {
        $body = explode('.', $payload)[0];

        return $this->decodeBody($body)['sid'] ?? null;
    }

    private function sign(string $body, string $qrSecret): string
    {
        // El secreto por suscripción se ata a APP_KEY: filtrar uno solo no permite falsificar tokens.
        $derivedKey = hash_hmac('sha256', $qrSecret, $this->appKey, true);

        return hash_hmac('sha256', $body, $derivedKey, true);
    }

    /** @return array{sid:int,w:string}|null */
    private function decodeBody(string $body): ?array
    {
        $json = self::base64UrlDecode($body);
        if ($json === null) {
            return null;
        }

        $data = json_decode($json, true);
        if (!is_array($data) || !is_int($data['sid'] ?? null) || !is_string($data['w'] ?? null)) {
            return null;
        }

        return ['sid' => $data['sid'], 'w' => $data['w']];
    }

    private static function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): ?string
    {
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
