-- sql/schema.sql
-- Compatible con MySQL 8 / MariaDB 10.4+. Crear la BD desde el panel y seleccionarla antes de importar.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS customers (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    document_id  VARCHAR(20)  NOT NULL,
    full_name    VARCHAR(150) NOT NULL,
    phone        VARCHAR(30)  NULL,
    email        VARCHAR(150) NULL,
    address      VARCHAR(255) NULL,
    is_active    TINYINT(1)   NOT NULL DEFAULT 1,
    created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customers_document (document_id),
    KEY idx_customers_name (full_name),
    KEY idx_customers_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plans (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    name                VARCHAR(100)  NOT NULL,
    price_usd           DECIMAL(10,2) NOT NULL,
    billing_days        SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    max_bottles_family  TINYINT UNSIGNED  NOT NULL,
    daily_refill_cap    TINYINT UNSIGNED  NOT NULL,
    grace_hours         SMALLINT UNSIGNED NOT NULL DEFAULT 48,
    is_active           TINYINT(1)    NOT NULL DEFAULT 1,
    created_at          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_plans_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admins (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username       VARCHAR(50)  NOT NULL,
    full_name      VARCHAR(150) NOT NULL,
    password_hash  VARCHAR(255) NOT NULL,
    role           ENUM('admin','cashier') NOT NULL DEFAULT 'cashier',
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    last_login_at  DATETIME     NULL,
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_admins_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscriptions (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id           INT UNSIGNED NOT NULL,
    plan_id               INT UNSIGNED NOT NULL,
    status                ENUM('pending_payment','active','grace','suspended','cancelled') NOT NULL DEFAULT 'pending_payment',
    started_at            DATETIME NULL,
    current_period_start  DATETIME NULL,
    current_period_end    DATETIME NULL,
    qr_secret             CHAR(64) NULL,
    cancelled_at          DATETIME NULL,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_subscriptions_customer (customer_id, status),
    KEY idx_subscriptions_status_end (status, current_period_end),
    KEY idx_subscriptions_plan (plan_id),
    CONSTRAINT fk_subscriptions_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE RESTRICT,
    CONSTRAINT fk_subscriptions_plan     FOREIGN KEY (plan_id)     REFERENCES plans (id)     ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
    id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    subscription_id  INT UNSIGNED  NOT NULL,
    amount_usd       DECIMAL(10,2) NOT NULL,
    method           ENUM('cash','transfer','pago_movil','card','other') NOT NULL,
    reference        VARCHAR(100)  NULL,
    proof_path       VARCHAR(255)  NULL,
    status           ENUM('pending','confirmed','rejected') NOT NULL DEFAULT 'confirmed',
    period_start     DATETIME      NULL,
    period_end       DATETIME      NULL,
    received_by      INT UNSIGNED  NULL,
    verified_by      INT UNSIGNED  NULL,
    verified_at      DATETIME      NULL,
    review_note      VARCHAR(255)  NULL,
    paid_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_payments_subscription (subscription_id, paid_at),
    KEY idx_payments_reference (reference),
    KEY idx_payments_received_by (received_by),
    CONSTRAINT fk_payments_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions (id) ON DELETE RESTRICT,
    CONSTRAINT fk_payments_admin        FOREIGN KEY (received_by)     REFERENCES admins (id)        ON DELETE SET NULL,
    CONSTRAINT fk_payments_verified_by  FOREIGN KEY (verified_by)     REFERENCES admins (id)        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ledger inmutable: solo INSERT. request_uuid UNIQUE garantiza idempotencia ante reintentos.
-- business_date se guarda explícito para contar el tope diario con índice, sin funciones sobre columnas.
CREATE TABLE IF NOT EXISTS redemptions (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_uuid     CHAR(36)     NOT NULL,
    subscription_id  INT UNSIGNED NOT NULL,
    customer_id      INT UNSIGNED NOT NULL,
    bottles          TINYINT UNSIGNED NOT NULL DEFAULT 1,
    business_date    DATE         NOT NULL,
    redeemed_by      INT UNSIGNED NULL,
    redeemed_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_redemptions_request_uuid (request_uuid),
    KEY idx_redemptions_daily (subscription_id, business_date),
    KEY idx_redemptions_customer (customer_id, redeemed_at),
    KEY idx_redemptions_cashier (redeemed_by, redeemed_at),
    CONSTRAINT fk_redemptions_subscription FOREIGN KEY (subscription_id) REFERENCES subscriptions (id) ON DELETE RESTRICT,
    CONSTRAINT fk_redemptions_customer     FOREIGN KEY (customer_id)     REFERENCES customers (id)     ON DELETE RESTRICT,
    CONSTRAINT fk_redemptions_admin        FOREIGN KEY (redeemed_by)     REFERENCES admins (id)        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Triggers de una sola sentencia (sin DELIMITER) para que importen igual en phpMyAdmin y CLI.
-- Nota: ON DELETE SET NULL sobre redeemed_by dispararía un UPDATE interno; se evita borrando admins (usar is_active=0).
CREATE TRIGGER trg_redemptions_no_update BEFORE UPDATE ON redemptions
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'redemptions es un ledger inmutable';

CREATE TRIGGER trg_redemptions_no_delete BEFORE DELETE ON redemptions
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'redemptions es un ledger inmutable';

INSERT INTO plans (name, price_usd, billing_days, max_bottles_family, daily_refill_cap, grace_hours)
VALUES ('Plan Agua Hogar', 6.00, 30, 3, 1, 48);
