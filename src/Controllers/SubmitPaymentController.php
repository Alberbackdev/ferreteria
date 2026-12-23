<?php
// src/Controllers/SubmitPaymentController.php
declare(strict_types=1);

namespace Franwil\Controllers;

use Franwil\Http\Api;
use Franwil\Http\ApiException;
use PDO;
use Throwable;

final class SubmitPaymentController
{
    private const METHODS = ['cash', 'transfer', 'pago_movil', 'card'];
    private const MAX_PROOF_BYTES = 5 * 1024 * 1024;
    /** extensión => MIME real permitido (se verifica el contenido, no solo el nombre). */
    private const PROOF_TYPES = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'pdf'  => 'application/pdf',
    ];

    public function __construct(private readonly PDO $pdo, private readonly string $proofsDir)
    {
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function handle(): array
    {
        $data = $this->validate(Api::input());
        $proofFile = $this->storeProof($_FILES['proof'] ?? null);

        try {
            $result = $this->persist($data, $proofFile);
        } catch (Throwable $e) {
            // Sin registro en BD el archivo quedaría huérfano.
            if ($proofFile !== null) {
                @unlink($this->proofsDir . DIRECTORY_SEPARATOR . $proofFile);
            }
            throw $e;
        }

        return [201, ['ok' => true, 'data' => $result]];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{full_name:string,phone:string,email:string,document_id:string,plan_id:int,method:string,reference:?string}
     */
    private function validate(array $input): array
    {
        $errors = [];

        $firstNames = preg_replace('/\s+/', ' ', trim((string) ($input['first_names'] ?? ''))) ?? '';
        if (mb_strlen($firstNames) < 2 || mb_strlen($firstNames) > 75) {
            $errors['first_names'] = 'Ingresa tus nombres (2 a 75 caracteres).';
        }

        $lastNames = preg_replace('/\s+/', ' ', trim((string) ($input['last_names'] ?? ''))) ?? '';
        if (mb_strlen($lastNames) < 2 || mb_strlen($lastNames) > 75) {
            $errors['last_names'] = 'Ingresa tus apellidos (2 a 75 caracteres).';
        }

        // Normaliza V-12.345.678 / v12345678 => V12345678 para que el mismo cliente no se duplique.
        $documentId = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string) ($input['document_id'] ?? '')) ?? '');
        if (preg_match('/^[VEJGP]?\d{5,10}$/', $documentId) !== 1) {
            $errors['document_id'] = 'Cédula inválida.';
        }

        $phone = preg_replace('/\D+/', '', (string) ($input['phone'] ?? '')) ?? '';
        if (strlen($phone) < 10 || strlen($phone) > 15) {
            $errors['phone'] = 'Teléfono inválido (10 a 15 dígitos).';
        }

        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if ($email === '' || mb_strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Ingresa un correo electrónico válido.';
        }

        $planId = filter_var($input['plan_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($planId === false) {
            $errors['plan_id'] = 'plan_id inválido.';
        }

        $method = (string) ($input['method'] ?? '');
        if (!in_array($method, self::METHODS, true)) {
            $errors['method'] = 'Método inválido. Use: ' . implode(', ', self::METHODS) . '.';
        }

        $reference = trim((string) ($input['reference'] ?? ''));
        if ($method !== 'cash' && $reference === '') {
            $errors['reference'] = 'La referencia es obligatoria para este método.';
        }
        if (mb_strlen($reference) > 100) {
            $errors['reference'] = 'La referencia no puede superar 100 caracteres.';
        }

        if ($errors !== []) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Hay datos inválidos.', $errors);
        }

        return [
            'full_name'   => trim($firstNames . ' ' . $lastNames),
            'phone'       => $phone,
            'email'       => $email,
            'document_id' => $documentId,
            'plan_id'     => $planId,
            'method'      => $method,
            'reference'   => $reference === '' ? null : $reference,
        ];
    }

    /** @param array<string,mixed>|null $file @return string|null nombre de archivo guardado */
    private function storeProof(?array $file): ?string
    {
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $message = in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'El comprobante supera el tamaño máximo permitido.'
                : 'No se pudo recibir el comprobante.';
            throw new ApiException(422, 'VALIDATION_ERROR', $message, ['proof' => $message]);
        }
        if ($file['size'] > self::MAX_PROOF_BYTES) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Comprobante demasiado grande (máx. 5 MB).', [
                'proof' => 'Máximo 5 MB.',
            ]);
        }

        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);

        if (!isset(self::PROOF_TYPES[$extension]) || self::PROOF_TYPES[$extension] !== $mime) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Comprobante debe ser JPG, PNG o PDF.', [
                'proof' => 'Formato no permitido.',
            ]);
        }

        if (!is_dir($this->proofsDir) && !mkdir($this->proofsDir, 0750, true) && !is_dir($this->proofsDir)) {
            throw new \RuntimeException('No se pudo crear el directorio de comprobantes.');
        }

        // Nombre aleatorio: evita colisiones y que se adivine la URL o se ejecute un nombre malicioso.
        $storedName = bin2hex(random_bytes(16)) . '.' . $extension;
        if (!move_uploaded_file($file['tmp_name'], $this->proofsDir . DIRECTORY_SEPARATOR . $storedName)) {
            throw new \RuntimeException('No se pudo guardar el comprobante.');
        }

        return $storedName;
    }

    /**
     * @param array{full_name:string,phone:string,email:string,document_id:string,plan_id:int,method:string,reference:?string} $data
     * @return array<string,mixed>
     */
    private function persist(array $data, ?string $proofFile): array
    {
        $this->pdo->beginTransaction();
        try {
            $plan = $this->findActivePlan($data['plan_id']);

            $customerId = $this->upsertCustomerAndLock($data);
            $this->assertNoOpenSubscription($customerId, $data['plan_id']);

            $this->pdo->prepare('INSERT INTO subscriptions (customer_id, plan_id) VALUES (:customer, :plan)')
                ->execute(['customer' => $customerId, 'plan' => $data['plan_id']]);
            $subscriptionId = (int) $this->pdo->lastInsertId();

            $this->pdo->prepare(
                "INSERT INTO payments (subscription_id, amount_usd, method, reference, proof_path, status)
                 VALUES (:sub, :amount, :method, :reference, :proof, 'pending')"
            )->execute([
                'sub'       => $subscriptionId,
                'amount'    => $plan['price_usd'],
                'method'    => $data['method'],
                'reference' => $data['reference'],
                'proof'     => $proofFile,
            ]);
            $paymentId = (int) $this->pdo->lastInsertId();

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'customer_id'     => $customerId,
            'subscription_id' => $subscriptionId,
            'payment_id'      => $paymentId,
            'status'          => 'pending_payment',
            'amount_usd'      => $plan['price_usd'],
            'message'         => 'Pago recibido. Será verificado en breve.',
        ];
    }

    /** @return array<string,mixed> */
    private function findActivePlan(int $planId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, price_usd FROM plans WHERE id = :id AND is_active = 1');
        $stmt->execute(['id' => $planId]);

        return $stmt->fetch() ?: throw new ApiException(404, 'PLAN_NOT_FOUND', 'El plan no existe o no está disponible.');
    }

    /** @param array<string,mixed> $data */
    private function upsertCustomerAndLock(array $data): int
    {
        // Upsert atómico: dos envíos simultáneos con la misma cédula no crean clientes duplicados.
        $this->pdo->prepare(
            'INSERT INTO customers (document_id, full_name, phone, email) VALUES (:doc, :name, :phone, :email)
             ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), phone = VALUES(phone), email = VALUES(email)'
        )->execute([
            'doc'   => $data['document_id'],
            'name'  => $data['full_name'],
            'phone' => $data['phone'],
            'email' => $data['email'],
        ]);

        $stmt = $this->pdo->prepare('SELECT id, is_active FROM customers WHERE document_id = :doc FOR UPDATE');
        $stmt->execute(['doc' => $data['document_id']]);
        $customer = $stmt->fetch();

        if ((int) $customer['is_active'] !== 1) {
            throw new ApiException(403, 'CUSTOMER_INACTIVE', 'Este cliente está deshabilitado. Contacte a la tienda.');
        }

        return (int) $customer['id'];
    }

    private function assertNoOpenSubscription(int $customerId, int $planId): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT status FROM subscriptions
              WHERE customer_id = :customer AND plan_id = :plan
                AND status IN ('pending_payment','active','grace')
              LIMIT 1"
        );
        $stmt->execute(['customer' => $customerId, 'plan' => $planId]);
        $status = $stmt->fetchColumn();

        if ($status !== false) {
            $message = $status === 'pending_payment'
                ? 'Ya tienes un pago pendiente de verificación.'
                : 'Ya tienes una suscripción vigente a este plan.';
            throw new ApiException(409, 'SUBSCRIPTION_EXISTS', $message);
        }
    }
}
