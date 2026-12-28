<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
ALTER TABLE catalog.plan_versions ADD COLUMN max_devices integer CHECK(max_devices BETWEEN 1 AND 10000),
 ADD COLUMN max_sessions integer CHECK(max_sessions BETWEEN 1 AND 10000),
 ADD COLUMN max_sessions_per_user integer CHECK(max_sessions_per_user BETWEEN 1 AND 10000),
 ADD CHECK(max_sessions_per_user <= max_sessions AND max_sessions <= max_devices);
CREATE TABLE licensing.installation_runtime (
 installation_id uuid PRIMARY KEY REFERENCES licensing.installations(id),
 runtime_id uuid NOT NULL, public_key varchar(43) NOT NULL CHECK(public_key ~ '^[A-Za-z0-9_-]{43}$'), expires_at timestamptz NOT NULL, last_seen_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE licensing.devices (
 id uuid PRIMARY KEY, license_id uuid NOT NULL REFERENCES licensing.licenses(id),
 installation_id uuid NOT NULL REFERENCES licensing.installations(id),
 public_key varchar(43) NOT NULL CHECK(public_key ~ '^[A-Za-z0-9_-]{43}$'),
 label varchar(150) NOT NULL, status varchar(12) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','active','revoked')),
 created_at timestamptz NOT NULL DEFAULT now(), approved_at timestamptz, revoked_at timestamptz, last_seen_at timestamptz,
 UNIQUE(license_id,public_key)
);
CREATE INDEX devices_license_status ON licensing.devices(license_id,status);
CREATE TABLE licensing.active_sessions (
 id uuid PRIMARY KEY, license_id uuid NOT NULL REFERENCES licensing.licenses(id),
 installation_id uuid NOT NULL REFERENCES licensing.installations(id), device_id uuid NOT NULL REFERENCES licensing.devices(id),
 runtime_id uuid NOT NULL, user_ref varchar(128) NOT NULL,
 created_at timestamptz NOT NULL DEFAULT now(), last_seen_at timestamptz NOT NULL DEFAULT now(),
 expires_at timestamptz NOT NULL, closed_at timestamptz, close_reason varchar(30)
);
CREATE INDEX sessions_license_active ON licensing.active_sessions(license_id,expires_at) WHERE closed_at IS NULL;
CREATE INDEX sessions_device ON licensing.active_sessions(device_id);
CREATE OR REPLACE VIEW licensing.license_summary AS
SELECT l.id,l.customer_id,l.plan_version_id,l.key_hint,l.status,l.starts_at,l.expires_at,l.created_at,l.updated_at,
 p.product_id,p.deployment,p.code AS plan_code,v.version,v.billing_cycle,v.price_minor,v.currency,v.max_installations,
 v.entitlements,pr.code AS product_code,pr.status AS product_status,c.status AS customer_status,
 (SELECT count(*) FROM licensing.installations i WHERE i.license_id=l.id AND i.status='active') AS active_installations,
 coalesce(v.max_devices, CASE WHEN jsonb_typeof(v.entitlements->'terminals')='number' THEN greatest(1,least(10000,floor((v.entitlements->>'terminals')::numeric)))::integer ELSE 1 END) AS max_devices,
 coalesce(v.max_sessions, CASE WHEN jsonb_typeof(v.entitlements->'terminals')='number' THEN greatest(1,least(10000,floor((v.entitlements->>'terminals')::numeric)))::integer ELSE 1 END) AS max_sessions,
 coalesce(v.max_sessions_per_user,1) AS max_sessions_per_user
FROM licensing.licenses l JOIN catalog.plan_versions v ON v.id=l.plan_version_id
JOIN catalog.plans p ON p.id=v.plan_id JOIN catalog.products pr ON pr.id=p.product_id
JOIN core.customers c ON c.id=l.customer_id;
SQL);
    }
    public function down(): void { throw new \RuntimeException('Migración de seguridad irreversible automáticamente. Restaura una copia previa para revertir sin perder registros.'); }
};
