-- Run once before deploying the PHP/React patch. MySQL 8 / MariaDB.
ALTER TABLE company_settings ADD COLUMN paystack_checkout_enabled TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE payment_links ADD COLUMN recipient_email VARCHAR(254) NULL DEFAULT NULL;
