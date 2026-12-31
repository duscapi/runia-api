<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
/** Everything a product needs to work with Runia is set in the panel, not in code or in environment variables. */
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
-- What the customer must do with the key. Null: the panel writes a general text.
ALTER TABLE catalog.products ADD COLUMN activation_help varchar(600);
-- Anyone may download its installable packages, without a code.
ALTER TABLE catalog.products ADD COLUMN public_downloads boolean NOT NULL DEFAULT false;
UPDATE catalog.products SET activation_help='Abre el programa en tu navegador, pulsa «Ya pagué un plan y tengo una clave» y pégala junto con los datos de tu restaurante.' WHERE code='tavo';
-- Another runtime asked for the place of this one. It is a copy only if this one is still alive afterwards.
ALTER TABLE licensing.installation_runtime ADD COLUMN contested_at timestamptz;
-- A licence may be sold a plan more than once: free, then monthly, then yearly.
ALTER TABLE billing.sales DROP CONSTRAINT sales_license_id_key;
CREATE INDEX sales_license_idx ON billing.sales(license_id);
SQL);
    }
    public function down(): void {
        DB::unprepared('DROP INDEX billing.sales_license_idx; ALTER TABLE billing.sales ADD CONSTRAINT sales_license_id_key UNIQUE(license_id); ALTER TABLE licensing.installation_runtime DROP COLUMN contested_at; ALTER TABLE catalog.products DROP COLUMN public_downloads, DROP COLUMN activation_help;');
    }
};
