<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
-- The plan customers receive when they open their own account from the product.
ALTER TABLE catalog.plans ADD COLUMN self_service boolean NOT NULL DEFAULT false;
ALTER TABLE catalog.plans ADD CONSTRAINT plans_self_service_local CHECK(NOT self_service OR deployment='local');
CREATE UNIQUE INDEX plans_one_self_service ON catalog.plans(product_id) WHERE self_service AND status='active';
-- A sale that upgrades a free licence instead of issuing another one.
ALTER TABLE billing.sales ADD COLUMN upgrade_license_id uuid REFERENCES licensing.licenses(id);
CREATE UNIQUE INDEX sales_one_pending_upgrade ON billing.sales(upgrade_license_id) WHERE status='pending';
SQL);
    }
    public function down(): void {
        DB::unprepared('ALTER TABLE billing.sales DROP COLUMN upgrade_license_id; ALTER TABLE catalog.plans DROP COLUMN self_service;');
    }
};
