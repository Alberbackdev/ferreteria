<?php
// src/Controllers/ValidateRedemptionController.php
declare(strict_types=1);

namespace Franwil\Controllers;

use DateInterval;
use DateTimeImmutable;
use Franwil\Http\Api;
use Franwil\Http\ApiException;
use Franwil\Services\AuthService;
use Franwil\Services\QrTokenService;
use Franwil\Services\SubscriptionService;
use PDO;

final class ValidateRedemptionController
{
    private const HTTP_STATUS_BY_DENIAL = [
        'SUBSCRIPTION_NOT_FOUND' => 404,
        'INVALID_UNITS'          => 422,
        'INVALID_REQUEST_UUID'   => 422,
        'REQUEST_UUID_CONFLICT'  => 409,
        'DAILY_CAP_EXCEEDED'     => 409,
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthService $auth,
        private readonly QrTokenService $qrTokens,
        private readonly SubscriptionService $subscriptions
    ) {
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function handle(): array
    {
        $cashier = $this->auth->requireRole('cashier');
        $input   = Api::input();

        $payload     = trim((string) ($input['payload'] ?? ''));
        $requestUuid = trim((string) ($input['request_uuid'] ?? ''));
        $units       = filter_var($input['units'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $errors = [];
        if ($payload === '') {
            $errors['payload'] = 'Payload del QR requerido.';
        }
        if ($requestUuid === '') {
            $errors['request_uuid'] = 'request_uuid requerido.';
        }
        if ($units === false) {
            $errors['units'] = 'units debe ser un entero mayor o igual a 1.';
        }
        if ($errors !== []) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Hay datos inválidos.', $errors);
        }

        $subscriptionId = $this->authenticateQr($payload);

        // El código de cajero sale de la sesión, no del cliente: nadie puede canjear a nombre de otro.
        $result = $this->subscriptions->validateAndRedeem($subscriptionId, $requestUuid, $cashier['username'], $units);

        $status = $result['allowed'] ? 200 : (self::HTTP_STATUS_BY_DENIAL[$result['code']] ?? 403);

        return [$status, ['ok' => $result['allowed']] + ['data' => $result]];
    }

    private function authenticateQr(string $payload): int
    {
        // Mensaje único para todos los fallos del QR: no revela si la suscripción existe.
        $invalidQr = new ApiException(401, 'INVALID_QR', 'QR inválido o vencido.');

        $claimedId = $this->qrTokens->peekSubscriptionId($payload);
        if ($claimedId === null) {
            throw $invalidQr;
        }

        $stmt = $this->pdo->prepare('SELECT qr_secret FROM subscriptions WHERE id = :id');
        $stmt->execute(['id' => $claimedId]);
        $qrSecret = $stmt->fetchColumn();

        if (!is_string($qrSecret) || $qrSecret === '') {
            throw $invalidQr;
        }

        // Hoy y ayer: tolera un QR generado justo antes de medianoche.
        $today = new DateTimeImmutable('today');
        $windows = [$today->format('Y-m-d'), $today->sub(new DateInterval('P1D'))->format('Y-m-d')];

        $verifiedId = $this->qrTokens->verifyPayload($payload, $qrSecret, $windows);
        if ($verifiedId === null) {
            throw $invalidQr;
        }

        return $verifiedId;
    }
}
