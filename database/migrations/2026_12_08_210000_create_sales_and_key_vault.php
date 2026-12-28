<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
ALTER TABLE licensing.licenses ADD COLUMN activation_key_encrypted text;
CREATE TABLE billing.sales (
 id uuid PRIMARY KEY,
 customer_id uuid NOT NULL REFERENCES core.customers(id),
 plan_version_id uuid NOT NULL REFERENCES catalog.plan_versions(id),
 price_minor bigint NOT NULL CHECK(price_minor >= 0),
 discount_minor bigint NOT NULL CHECK(discount_minor >= 0 AND discount_minor <= price_minor),
 discount_reason varchar(250),
 total_minor bigint GENERATED ALWAYS AS (price_minor - discount_minor) STORED,
 currency char(3) NOT NULL CHECK(currency ~ '^[A-Z]{3}$'),
 status varchar(12) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','paid','cancelled')),
 license_id uuid UNIQUE REFERENCES licensing.licenses(id),
 payment_id uuid UNIQUE REFERENCES billing.payments(id),
 created_at timestamptz NOT NULL DEFAULT now(),
 updated_at timestamptz NOT NULL DEFAULT now(),
 CHECK ((status = 'paid' AND license_id IS NOT NULL AND payment_id IS NOT NULL) OR (status <> 'paid' AND license_id IS NULL AND payment_id IS NULL)),
 CHECK (discount_minor = 0 OR length(trim(discount_reason)) > 0 AND discount_reason IS NOT NULL)
);
CREATE INDEX sales_status_created_idx ON billing.sales(status, created_at DESC);
SQL);
    }
    public function down(): void {
        DB::unprepared('DROP TABLE billing.sales; ALTER TABLE licensing.licenses DROP COLUMN activation_key_encrypted;');
    }
};
