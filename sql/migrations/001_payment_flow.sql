-- sql/migrations/001_payment_flow.sql
-- Para BD ya importada con el schema inicial. En instalaciones nuevas, schema.sql ya incluye estos cambios.
UPDATE subscriptions SET status = 'suspended' WHERE status = 'pending';

ALTER TABLE subscriptions
    MODIFY status ENUM('pending_payment','active','grace','suspended','cancelled') NOT NULL DEFAULT 'pending_payment',
    MODIFY started_at DATETIME NULL,
    MODIFY current_period_start DATETIME NULL,
    MODIFY current_period_end DATETIME NULL,
    ADD COLUMN qr_secret CHAR(64) NULL AFTER current_period_end;

ALTER TABLE payments
    MODIFY method ENUM('cash','transfer','pago_movil','card','other') NOT NULL,
    MODIFY period_start DATETIME NULL,
    MODIFY period_end DATETIME NULL,
    ADD COLUMN proof_path VARCHAR(255) NULL AFTER reference,
    ADD COLUMN verified_by INT UNSIGNED NULL AFTER received_by,
    ADD COLUMN verified_at DATETIME NULL AFTER verified_by,
    ADD COLUMN review_note VARCHAR(255) NULL AFTER verified_at,
    ADD CONSTRAINT fk_payments_verified_by FOREIGN KEY (verified_by) REFERENCES admins (id) ON DELETE SET NULL;
