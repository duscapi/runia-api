<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
ALTER TABLE licensing.installations ADD COLUMN public_key varchar(43);
ALTER TABLE licensing.installations ADD CONSTRAINT installation_public_key_format CHECK (public_key IS NULL OR public_key ~ '^[A-Za-z0-9_-]{43}$');
CREATE TABLE licensing.request_nonces (
 installation_id uuid NOT NULL REFERENCES licensing.installations(id),
 nonce uuid NOT NULL, expires_at timestamptz NOT NULL,
 PRIMARY KEY (installation_id, nonce)
);
CREATE INDEX request_nonces_expiry_idx ON licensing.request_nonces(expires_at);
SQL);
    }
    public function down(): void {
        DB::unprepared('DROP TABLE licensing.request_nonces; ALTER TABLE licensing.installations DROP COLUMN public_key;');
    }
};
