<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
CREATE TABLE licensing.cloud_tickets (
 id uuid PRIMARY KEY, license_id uuid NOT NULL REFERENCES licensing.licenses(id),
 token_hash char(64) NOT NULL UNIQUE, license_key_hash char(64) NOT NULL,
 client_id uuid NOT NULL, public_key varchar(43) NOT NULL,
 created_at timestamptz NOT NULL DEFAULT now(), expires_at timestamptz NOT NULL,
 used_at timestamptz, revoked_at timestamptz,
 CHECK (expires_at > created_at), CHECK (used_at IS NULL OR revoked_at IS NULL)
);
CREATE INDEX cloud_tickets_license_idx ON licensing.cloud_tickets(license_id);
SQL);
    }
    public function down(): void { DB::unprepared('DROP TABLE licensing.cloud_tickets'); }
};
