<?php
// src/Services/WahaNotificationService.php
declare(strict_types=1);

namespace Franwil\Services;

final class WahaNotificationService
{
    private const TIMEOUT_SECONDS = 6;

    public function __construct(
        private readonly bool $enabled,
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $session = 'default',
    ) {
    }

    /** @param array{enabled?:bool,url?:string,api_key?:string,session?:string} $wahaConfig */
    public static function fromConfig(array $wahaConfig): self
    {
        return new self(
            enabled: (bool) ($wahaConfig['enabled'] ?? false),
            baseUrl: rtrim((string) ($wahaConfig['url'] ?? 'http://127.0.0.1:3000'), '/'),
            apiKey: (string) ($wahaConfig['api_key'] ?? ''),
            session: (string) ($wahaConfig['session'] ?? 'default'),
        );
    }

    /** @return array{sent:bool,reason:?string,message_id:?string} */
    public function sendText(string $phone, string $text): array
    {
        if (!$this->enabled) {
            return ['sent' => false, 'reason' => 'WAHA_DISABLED', 'message_id' => null];
        }
        if ($this->baseUrl === '' || $this->apiKey === '') {
            return ['sent' => false, 'reason' => 'WAHA_NOT_CONFIGURED', 'message_id' => null];
        }

        $chatId = self::toChatId($phone);
        if ($chatId === null) {
            return ['sent' => false, 'reason' => 'INVALID_PHONE', 'message_id' => null];
        }

        if (!function_exists('curl_init')) {
            return ['sent' => false, 'reason' => 'CURL_MISSING', 'message_id' => null];
        }

        $payload = json_encode([
            'session'     => $this->session,
            'chatId'      => $chatId,
            'text'        => $text,
            'linkPreview' => false,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ch = curl_init($this->baseUrl . '/api/sendText');
        if ($ch === false) {
            return ['sent' => false, 'reason' => 'CURL_INIT_FAILED', 'message_id' => null];
        }

        // Timeout corto: si Docker/WAHA está cerrado, la verificación de pago en admin no debe colgarse.
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
            CURLOPT_HTTPHEADER     => [
                'X-Api-Key: ' . $this->apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS     => $payload,
        ]);

        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            error_log('WAHA sendText error: ' . $curlError);
            return ['sent' => false, 'reason' => 'WAHA_UNREACHABLE', 'message_id' => null];
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            error_log("WAHA sendText HTTP {$httpCode}: " . substr((string) $raw, 0, 200));
            return ['sent' => false, 'reason' => 'WAHA_HTTP_' . $httpCode, 'message_id' => null];
        }

        $decoded = json_decode((string) $raw, true);
        $messageId = is_array($decoded)
            ? (string) ($decoded['id'] ?? $decoded['key']['id'] ?? '')
            : '';

        return [
            'sent'       => true,
            'reason'     => null,
            'message_id' => $messageId === '' ? null : $messageId,
        ];
    }

    /** @return array{sent:bool,reason:?string,message_id:?string} */
    public function notifyPaymentApproved(
        string $phone,
        string $customerName,
        string $planName,
        string $periodEndFormatted,
        string $passUrl,
    ): array {
        $lines = [
            "Hola {$customerName}, tu *{$planName}* en Franwil Ferretería y + ya está *ACTIVO*.",
            "• Vigente hasta: {$periodEndFormatted}",
            '• Abre tu pase digital y código QR aquí:',
            $passUrl,
            '',
            '¡Trae tu botellón cuando quieras! (¡Tapa gratis en tu primera activación!).',
        ];

        return $this->sendText($phone, implode("\n", $lines));
    }

    /** @return array{sent:bool,reason:?string,message_id:?string} */
    public function notifyPaymentRejected(
        string $phone,
        string $customerName,
        string $planName,
        ?string $note = null,
    ): array {
        $lines = [
            "Hola {$customerName}, revisamos tu solicitud de pago para *{$planName}* en Franwil Ferretería y + y no pudimos confirmarla.",
            ($note !== null && trim($note) !== '') ? '• Motivo: ' . trim($note) : null,
            '',
            'Escríbenos por aquí o envía nuevamente el comprobante correcto desde nuestra página para ayudarte a activarlo.',
        ];

        return $this->sendText($phone, implode("\n", array_filter($lines, static fn (?string $l): bool => $l !== null)));
    }

    /** Normaliza teléfonos locales venezolanos (0414...) al formato JID de WAHA (58414...@c.us). */
    public static function toChatId(string $rawPhone): ?string
    {
        $digits = preg_replace('/\D+/', '', $rawPhone) ?? '';
        if (strlen($digits) < 10 || strlen($digits) > 15) {
            return null;
        }
        if (str_starts_with($digits, '0') && strlen($digits) === 11) {
            $digits = '58' . substr($digits, 1);
        }

        return $digits . '@c.us';
    }
}
