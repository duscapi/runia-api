<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
CREATE TABLE distribution.artifacts (
 release_id uuid PRIMARY KEY REFERENCES distribution.releases(id),
 sha256 char(64) NOT NULL CHECK(sha256 ~ '^[a-f0-9]{64}$'),
 size_bytes bigint NOT NULL CHECK(size_bytes BETWEEN 1 AND 104857600),
 created_at timestamptz NOT NULL DEFAULT now(), withdrawn_at timestamptz
);
CREATE TABLE distribution.downloads (
 id uuid PRIMARY KEY, release_id uuid NOT NULL REFERENCES distribution.artifacts(release_id),
 license_id uuid NOT NULL REFERENCES licensing.licenses(id),
 token_hash char(64) NOT NULL UNIQUE, manifest text NOT NULL,
 created_at timestamptz NOT NULL DEFAULT now(), expires_at timestamptz NOT NULL,
 used_at timestamptz, revoked_at timestamptz,
 CHECK(expires_at > created_at), CHECK(used_at IS NULL OR revoked_at IS NULL)
);
CREATE INDEX distribution_download_license_idx ON distribution.downloads(license_id,created_at);
CREATE INDEX distribution_download_release_idx ON distribution.downloads(release_id,created_at);
ALTER TABLE licensing.installations ADD COLUMN hardware_digest char(64) CHECK(hardware_digest ~ '^[a-f0-9]{64}$'),
 ADD COLUMN distribution_id uuid REFERENCES distribution.downloads(id);
SQL);
    }
    public function down(): void { throw new \RuntimeException('Restaura una copia previa; no elimines el historial de distribución.'); }
};
