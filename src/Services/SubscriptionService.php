<?php
// src/Services/SubscriptionService.php
declare(strict_types=1);

namespace Franwil\Services;

use Closure;
use DateInterval;
use DateTimeImmutable;
use PDO;
use PDOException;
use Throwable;

final class SubscriptionService
{
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** @var Closure():DateTimeImmutable */
    private readonly Closure $clock;

    /** @param (Closure():DateTimeImmutable)|null $clock Inyectable para razonar sobre fechas sin depender del reloj real. */
    public function __construct(private readonly PDO $pdo, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now');
    }

    /**
     * @return array{allowed:bool,code:string,message:string,subscription_status:?string,
     *               redemption_id:?int,remaining_today:?int}
     */
    public function validateAndRedeem(
        int $subscriptionId,
        string $requestUuid,
        string $cashierCode,
        int $units = 1
    ): array {
        if ($units < 1) {
            return self::deny('INVALID_UNITS', 'Las unidades deben ser al menos 1.');
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $requestUuid) !== 1) {
            return self::deny('INVALID_REQUEST_UUID', 'request_uuid no es un UUID válido.');
        }

        $requestUuid = strtolower($requestUuid);

        $this->pdo->beginTransaction();
        try {
            $result = $this->redeemInsideTransaction($subscriptionId, $requestUuid, $cashierCode, $units);
            // Las denegaciones no escriben nada; commit y rollback son equivalentes, se usa commit para liberar el lock.
            $this->pdo->commit();

            return $result;
        } catch (PDOException $e) {
            $this->rollBackQuietly();

            // Carrera con otra petición del mismo UUID que insertó primero: es un reintento legítimo.
            if ($this->isDuplicateKey($e)) {
                return $this->respondToExistingRequest($subscriptionId, $requestUuid);
            }
            throw $e;
        } catch (Throwable $e) {
            $this->rollBackQuietly();
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    private function redeemInsideTransaction(
        int $subscriptionId,
        string $requestUuid,
        string $cashierCode,
        int $units
    ): array {
        // El lock serializa cajas concurrentes sobre la misma suscripción: evita pasarse del tope diario.
        $subscription = $this->lockSubscription($subscriptionId);
        if ($subscription === null) {
            return self::deny('SUBSCRIPTION_NOT_FOUND', 'Suscripción no encontrada.');
        }

        $existing = $this->findRedemptionByUuid($requestUuid);
        if ($existing !== null) {
            return $this->idempotentResponse($existing, $subscription);
        }

        $cashierId = $this->findActiveCashierId($cashierCode);
        if ($cashierId === null) {
            return self::deny('CASHIER_NOT_FOUND', 'Cajero no válido o inactivo.', $subscription['status']);
        }

        $now = ($this->clock)();
        $effectiveStatus = $this->effectiveStatus($subscription, $now);

        if (!in_array($effectiveStatus, ['active', 'grace'], true)) {
            return self::deny(
                'SUBSCRIPTION_' . strtoupper($effectiveStatus),
                self::statusMessage($effectiveStatus),
                $effectiveStatus
            );
        }

        $cap = (int) $subscription['daily_refill_cap'];
        $today = $now->format('Y-m-d');
        $usedToday = $this->bottlesRedeemedOn($subscriptionId, $today);

        if ($usedToday + $units > $cap) {
            return self::deny(
                'DAILY_CAP_EXCEEDED',
                sprintf('Tope diario alcanzado: %d de %d recargas usadas hoy.', $usedToday, $cap),
                $effectiveStatus,
                max(0, $cap - $usedToday)
            );
        }

        $redemptionId = $this->insertRedemption(
            $requestUuid,
            $subscriptionId,
            (int) $subscription['customer_id'],
            $units,
            $today,
            $cashierId,
            $now
        );

        return [
            'allowed'             => true,
            'code'                => $effectiveStatus === 'grace' ? 'OK_GRACE' : 'OK',
            'message'             => $effectiveStatus === 'grace'
                ? 'Canje registrado. Suscripción en período de gracia: debe renovar pronto.'
                : 'Canje registrado.',
            'subscription_status' => $effectiveStatus,
            'redemption_id'       => $redemptionId,
            'remaining_today'     => $cap - $usedToday - $units,
        ];
    }

    /** @return array<string,mixed>|null */
    private function lockSubscription(int $subscriptionId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.customer_id, s.status, s.current_period_end,
                    p.daily_refill_cap, p.grace_hours
               FROM subscriptions s
               JOIN plans p ON p.id = s.plan_id
              WHERE s.id = :id
                FOR UPDATE'
        );
        $stmt->execute(['id' => $subscriptionId]);

        return $stmt->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    private function findRedemptionByUuid(string $requestUuid): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, subscription_id FROM redemptions WHERE request_uuid = :uuid'
        );
        $stmt->execute(['uuid' => $requestUuid]);

        return $stmt->fetch() ?: null;
    }

    private function findActiveCashierId(string $cashierCode): ?int
    {
        // El "código de cajero" es el username del admin; ambos roles pueden canjear.
        $stmt = $this->pdo->prepare(
            'SELECT id FROM admins WHERE username = :code AND is_active = 1'
        );
        $stmt->execute(['code' => $cashierCode]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function bottlesRedeemedOn(int $subscriptionId, string $businessDate): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(bottles), 0) FROM redemptions
              WHERE subscription_id = :id AND business_date = :day'
        );
        $stmt->execute(['id' => $subscriptionId, 'day' => $businessDate]);

        return (int) $stmt->fetchColumn();
    }

    private function insertRedemption(
        string $requestUuid,
        int $subscriptionId,
        int $customerId,
        int $units,
        string $businessDate,
        int $cashierId,
        DateTimeImmutable $now
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO redemptions
                (request_uuid, subscription_id, customer_id, bottles, business_date, redeemed_by, redeemed_at)
             VALUES (:uuid, :sub, :cust, :units, :day, :cashier, :at)'
        );
        $stmt->execute([
            'uuid'    => $requestUuid,
            'sub'     => $subscriptionId,
            'cust'    => $customerId,
            'units'   => $units,
            'day'     => $businessDate,
            'cashier' => $cashierId,
            'at'      => $now->format(self::DATETIME_FORMAT),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Estado almacenado + fechas => estado efectivo. No se depende de un cron que
     * actualice `status`: la verdad se calcula en cada canje.
     *
     * @param array<string,mixed> $subscription
     */
    private function effectiveStatus(array $subscription, DateTimeImmutable $now): string
    {
        $stored = (string) $subscription['status'];

        if ($stored === 'cancelled') {
            return 'cancelled';
        }
        // 'pending_payment' aún no tiene pago confirmado: no puede consumir.
        if ($stored === 'suspended' || $stored === 'pending_payment') {
            return 'suspended';
        }

        $periodEnd  = new DateTimeImmutable((string) $subscription['current_period_end']);
        $graceLimit = $periodEnd->add(new DateInterval('PT' . (int) $subscription['grace_hours'] . 'H'));

        return match (true) {
            $now <= $periodEnd  => 'active',
            $now <= $graceLimit => 'grace',
            default             => 'suspended',
        };
    }

    /** @param array<string,mixed> $subscription */
    private function idempotentResponse(array $existing, array $subscription): array
    {
        // Mismo UUID usado en otra suscripción es un error del cliente, no un reintento.
        if ((int) $existing['subscription_id'] !== (int) $subscription['id']) {
            return self::deny('REQUEST_UUID_CONFLICT', 'request_uuid ya fue usado en otra suscripción.');
        }

        return [
            'allowed'             => true,
            'code'                => 'IDEMPOTENT_OK',
            'message'             => 'Canje ya registrado previamente.',
            'subscription_status' => (string) $subscription['status'],
            'redemption_id'       => (int) $existing['id'],
            'remaining_today'     => null,
        ];
    }

    /** @return array<string,mixed> */
    private function respondToExistingRequest(int $subscriptionId, string $requestUuid): array
    {
        $existing = $this->findRedemptionByUuid($requestUuid);
        if ($existing === null || (int) $existing['subscription_id'] !== $subscriptionId) {
            return self::deny('REQUEST_UUID_CONFLICT', 'request_uuid ya fue usado en otra suscripción.');
        }

        return [
            'allowed'             => true,
            'code'                => 'IDEMPOTENT_OK',
            'message'             => 'Canje ya registrado previamente.',
            'subscription_status' => null,
            'redemption_id'       => (int) $existing['id'],
            'remaining_today'     => null,
        ];
    }

    private function isDuplicateKey(PDOException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062;
    }

    private function rollBackQuietly(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private static function statusMessage(string $status): string
    {
        return match ($status) {
            'cancelled' => 'La suscripción fue cancelada.',
            default     => 'Suscripción suspendida o con pago vencido.',
        };
    }

    /** @return array<string,mixed> */
    private static function deny(
        string $code,
        string $message,
        ?string $status = null,
        ?int $remainingToday = null
    ): array {
        return [
            'allowed'             => false,
            'code'                => $code,
            'message'             => $message,
            'subscription_status' => $status,
            'redemption_id'       => null,
            'remaining_today'     => $remainingToday,
        ];
    }
}
