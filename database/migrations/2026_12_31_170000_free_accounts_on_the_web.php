<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
/** A product may also be opened for free in its web version: one free plan for each way of delivering it. */
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
ALTER TABLE catalog.plans DROP CONSTRAINT plans_self_service_local;
DROP INDEX catalog.plans_one_self_service;
CREATE UNIQUE INDEX plans_one_self_service ON catalog.plans(product_id,deployment) WHERE self_service AND status='active';
SQL);
    }
    public function down(): void {
        DB::unprepared("DROP INDEX catalog.plans_one_self_service; UPDATE catalog.plans SET self_service=false WHERE deployment='cloud'; CREATE UNIQUE INDEX plans_one_self_service ON catalog.plans(product_id) WHERE self_service AND status='active'; ALTER TABLE catalog.plans ADD CONSTRAINT plans_self_service_local CHECK(NOT self_service OR deployment='local');");
    }
};
