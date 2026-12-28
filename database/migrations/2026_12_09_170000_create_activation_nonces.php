<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
CREATE TABLE licensing.activation_nonces (
 license_id uuid NOT NULL REFERENCES licensing.licenses(id),
 nonce uuid NOT NULL, expires_at timestamptz NOT NULL,
 PRIMARY KEY (license_id, nonce)
);
CREATE INDEX activation_nonces_expiry_idx ON licensing.activation_nonces(expires_at);
SQL);
    }
    public function down(): void { DB::unprepared('DROP TABLE licensing.activation_nonces'); }
};
