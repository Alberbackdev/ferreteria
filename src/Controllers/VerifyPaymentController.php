<?php
// src/Controllers/VerifyPaymentController.php
declare(strict_types=1);

namespace Franwil\Controllers;

use DateInterval;
use DateTimeImmutable;
use Franwil\Http\Api;
use Franwil\Http\ApiException;
use Franwil\Services\AuthService;
use Franwil\Services\QrTokenService;
use Franwil\Services\WahaNotificationService;
use PDO;
use Throwable;

final class VerifyPaymentController
{
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthService $auth,
        private readonly ?WahaNotificationService $notifier = null,
        private readonly ?QrTokenService $qrTokens = null,
        private readonly string $publicBaseUrl = '',
    ) {
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function handle(): array
    {
        $admin = $this->auth->requireRole('admin');
        $input = Api::input();

        $paymentId = filter_var($input['payment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $decision  = (string) ($input['decision'] ?? '');
        $note      = trim((string) ($input['note'] ?? ''));

        $errors = [];
        if ($paymentId === false) {
            $errors['payment_id'] = 'payment_id inválido.';
        }
        if (!in_array($decision, ['approve', 'reject'], true)) {
            $errors['decision'] = "Use 'approve' o 'reject'.";
        }
        if (mb_strlen($note) > 255) {
            $errors['note'] = 'La nota no puede superar 255 caracteres.';
        }
        if ($errors !== []) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Hay datos inválidos.', $errors);
        }

        $this->pdo->beginTransaction();
        try {
            $row = $this->lockPaymentAndSubscription($paymentId);

            if ($row['payment_status'] !== 'pending') {
                throw new ApiException(409, 'PAYMENT_ALREADY_REVIEWED', 'Este pago ya fue revisado.');
            }

            $data = $decision === 'approve'
                ? $this->approve($row, (int) $admin['id'], $note)
                : $this->reject($row, (int) $admin['id'], $note);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        // La llamada HTTP a WAHA va fuera de la transacción para no retener locks de BD.
        $data['whatsapp_notification'] = $this->sendNotification($decision, $row, $data, $note);

        return [200, ['ok' => true, 'data' => $data]];
    }

    /** @return array<string,mixed> */
    private function lockPaymentAndSubscription(int $paymentId): array
    {
        // Un solo FOR UPDATE bloquea pago y suscripción: dos admins no pueden aprobar el mismo pago.
        $stmt = $this->pdo->prepare(
            'SELECT pay.id AS payment_id, pay.status AS payment_status, pay.subscription_id,
                    s.status AS subscription_status, s.qr_secret, s.started_at,
                    p.billing_days, p.name AS plan_name,
                    c.full_name AS customer_name, c.phone AS customer_phone
               FROM payments pay
               JOIN subscriptions s ON s.id = pay.subscription_id
               JOIN plans p ON p.id = s.plan_id
               JOIN customers c ON c.id = s.customer_id
              WHERE pay.id = :id
                FOR UPDATE'
        );
        $stmt->execute(['id' => $paymentId]);

        return $stmt->fetch() ?: throw new ApiException(404, 'PAYMENT_NOT_FOUND', 'Pago no encontrado.');
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function approve(array $row, int $adminId, string $note): array
    {
        if ($row['subscription_status'] === 'cancelled') {
            throw new ApiException(409, 'SUBSCRIPTION_CANCELLED', 'La suscripción fue cancelada; no se puede aprobar.');
        }

        $start = new DateTimeImmutable('now');
        $end   = $start->add(new DateInterval('P' . (int) $row['billing_days'] . 'D'));
        $startSql = $start->format(self::DATETIME_FORMAT);
        $endSql   = $end->format(self::DATETIME_FORMAT);

        $this->pdo->prepare(
            "UPDATE payments
                SET status = 'confirmed', period_start = :start, period_end = :end,
                    verified_by = :admin, verified_at = :now, review_note = :note
              WHERE id = :id"
        )->execute([
            'start' => $startSql, 'end' => $endSql, 'admin' => $adminId,
            'now' => $startSql, 'note' => $note === '' ? null : $note, 'id' => $row['payment_id'],
        ]);

        // Se conserva el qr_secret existente para que el QR ya entregado siga siendo válido tras una reactivación.
        $qrSecret = $row['qr_secret'] ?? bin2hex(random_bytes(32));

        $this->pdo->prepare(
            "UPDATE subscriptions
                SET status = 'active', started_at = COALESCE(started_at, :start),
                    current_period_start = :start, current_period_end = :end, qr_secret = :secret
              WHERE id = :id"
        )->execute(['start' => $startSql, 'end' => $endSql, 'secret' => $qrSecret, 'id' => $row['subscription_id']]);

        $passUrl = $this->buildPassUrl((int) $row['subscription_id'], (string) $qrSecret);

        return [
            'payment_id'           => (int) $row['payment_id'],
            'payment_status'       => 'confirmed',
            'subscription_id'      => (int) $row['subscription_id'],
            'subscription_status'  => 'active',
            'current_period_start' => $startSql,
            'current_period_end'   => $endSql,
            'pass_url'             => $passUrl,
        ];
    }

    private function buildPassUrl(int $subscriptionId, string $qrSecret): ?string
    {
        if ($this->qrTokens === null || $this->publicBaseUrl === '') {
            return null;
        }
        $token = $this->qrTokens->generatePayload($subscriptionId, $qrSecret, 'pass');

        return rtrim($this->publicBaseUrl, '/') . '/mi-pase.php?token=' . rawurlencode($token);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $data
     * @return array{sent:bool,reason:?string,message_id:?string}
     */
    private function sendNotification(string $decision, array $row, array $data, string $note): array
    {
        if ($this->notifier === null) {
            return ['sent' => false, 'reason' => 'NOTIFIER_NOT_CONFIGURED', 'message_id' => null];
        }

        $phone = (string) ($row['customer_phone'] ?? '');
        $name  = (string) ($row['customer_name'] ?? '');
        $plan  = (string) ($row['plan_name'] ?? '');

        if ($decision === 'approve') {
            $endFormatted = (new DateTimeImmutable((string) $data['current_period_end']))->format('d/m/Y');
            $passUrl = (string) ($data['pass_url'] ?? ($this->publicBaseUrl !== '' ? rtrim($this->publicBaseUrl, '/') . '/mi-pase.php' : 'mi-pase.php'));

            return $this->notifier->notifyPaymentApproved($phone, $name, $plan, $endFormatted, $passUrl);
        }

        return $this->notifier->notifyPaymentRejected($phone, $name, $plan, $note === '' ? null : $note);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function reject(array $row, int $adminId, string $note): array
    {
        $this->pdo->prepare(
            "UPDATE payments
                SET status = 'rejected', verified_by = :admin, verified_at = NOW(), review_note = :note
              WHERE id = :id"
        )->execute(['admin' => $adminId, 'note' => $note === '' ? null : $note, 'id' => $row['payment_id']]);

        // Se cancela solo una suscripción que nunca se activó; así el cliente puede reenviar un pago corregido.
        $newStatus = $row['subscription_status'] === 'pending_payment' ? 'cancelled' : $row['subscription_status'];
        $this->pdo->prepare('UPDATE subscriptions SET status = :status WHERE id = :id')
            ->execute(['status' => $newStatus, 'id' => $row['subscription_id']]);

        return [
            'payment_id'          => (int) $row['payment_id'],
            'payment_status'      => 'rejected',
            'subscription_id'     => (int) $row['subscription_id'],
            'subscription_status' => $newStatus,
        ];
    }
}
