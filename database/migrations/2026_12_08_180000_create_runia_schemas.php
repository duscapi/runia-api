<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Runia Control requiere PostgreSQL (DB_CONNECTION=pgsql).');
        }
        DB::unprepared(<<<'SQL'
CREATE SCHEMA core;
CREATE SCHEMA catalog;
CREATE SCHEMA licensing;
CREATE SCHEMA billing;
CREATE SCHEMA distribution;
CREATE SCHEMA security;
ALTER TABLE public.users ADD COLUMN is_owner boolean NOT NULL DEFAULT false;
CREATE UNIQUE INDEX users_single_owner ON public.users (is_owner) WHERE is_owner;
CREATE TABLE core.customers (
 id uuid PRIMARY KEY, name varchar(150) NOT NULL, email varchar(254), tax_id varchar(30),
 status varchar(16) NOT NULL DEFAULT 'active' CHECK(status IN ('active','suspended')),
 created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE catalog.products (
 id uuid PRIMARY KEY, code varchar(60) NOT NULL UNIQUE CHECK(code ~ '^[a-z][a-z0-9_-]*$'),
 name varchar(150) NOT NULL, description text, status varchar(16) NOT NULL DEFAULT 'active' CHECK(status IN ('active','archived')),
 created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE catalog.features (
 id uuid PRIMARY KEY, product_id uuid NOT NULL REFERENCES catalog.products(id),
 code varchar(60) NOT NULL CHECK(code ~ '^[a-z][a-z0-9_]*$'), name varchar(150) NOT NULL,
 kind varchar(12) NOT NULL CHECK(kind IN ('boolean','limit')),
 created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(product_id,code)
);
CREATE TABLE catalog.plans (
 id uuid PRIMARY KEY, product_id uuid NOT NULL REFERENCES catalog.products(id),
 code varchar(60) NOT NULL CHECK(code ~ '^[a-z][a-z0-9_-]*$'), name varchar(150) NOT NULL,
 deployment varchar(10) NOT NULL CHECK(deployment IN ('local','cloud')),
 status varchar(16) NOT NULL DEFAULT 'active' CHECK(status IN ('active','archived')),
 created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
 UNIQUE(product_id,code,deployment), UNIQUE(id,product_id)
);
CREATE TABLE catalog.plan_versions (
 id uuid PRIMARY KEY, plan_id uuid NOT NULL REFERENCES catalog.plans(id), version integer NOT NULL CHECK(version>0),
 price_minor bigint NOT NULL CHECK(price_minor>=0), currency char(3) NOT NULL CHECK(currency ~ '^[A-Z]{3}$'),
 billing_cycle varchar(12) NOT NULL CHECK(billing_cycle IN ('once','monthly','yearly','trial')),
 max_installations integer NOT NULL CHECK(max_installations BETWEEN 1 AND 10000),
 entitlements jsonb NOT NULL DEFAULT '{}'::jsonb CHECK(jsonb_typeof(entitlements)='object'),
 created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(plan_id,version), UNIQUE(id,plan_id)
);
CREATE FUNCTION catalog.prevent_version_changes() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'Published plan versions are immutable'; END; $$;
CREATE TRIGGER immutable_plan_version BEFORE UPDATE OR DELETE ON catalog.plan_versions
FOR EACH ROW EXECUTE FUNCTION catalog.prevent_version_changes();
CREATE TABLE licensing.licenses (
 id uuid PRIMARY KEY, customer_id uuid NOT NULL REFERENCES core.customers(id),
 plan_version_id uuid NOT NULL REFERENCES catalog.plan_versions(id),
 key_hash char(64) NOT NULL UNIQUE, key_hint varchar(12) NOT NULL,
 status varchar(16) NOT NULL DEFAULT 'active' CHECK(status IN ('active','suspended','revoked')),
 starts_at timestamptz NOT NULL DEFAULT now(), expires_at timestamptz,
 created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
 CHECK(expires_at IS NULL OR expires_at > starts_at)
);
CREATE INDEX licenses_customer_idx ON licensing.licenses(customer_id);
CREATE INDEX licenses_plan_idx ON licensing.licenses(plan_version_id);
CREATE TABLE licensing.installations (
 id uuid PRIMARY KEY, license_id uuid NOT NULL REFERENCES licensing.licenses(id),
 client_id uuid NOT NULL, label varchar(150), credential_hash char(64) NOT NULL UNIQUE,
 status varchar(16) NOT NULL DEFAULT 'active' CHECK(status IN ('active','revoked')),
 last_seen_at timestamptz, created_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX installations_active_client ON licensing.installations(license_id,client_id) WHERE status='active';
CREATE INDEX installations_license_idx ON licensing.installations(license_id,status);
CREATE TABLE billing.subscriptions (
 id uuid PRIMARY KEY, license_id uuid NOT NULL UNIQUE REFERENCES licensing.licenses(id),
 status varchar(16) NOT NULL DEFAULT 'active' CHECK(status IN ('active','cancelled')),
 next_due_at timestamptz NOT NULL, created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE billing.payments (
 id uuid PRIMARY KEY, license_id uuid NOT NULL REFERENCES licensing.licenses(id),
 amount_minor bigint NOT NULL CHECK(amount_minor>=0), currency char(3) NOT NULL CHECK(currency ~ '^[A-Z]{3}$'),
 reference varchar(150) NOT NULL, paid_at timestamptz NOT NULL, created_at timestamptz NOT NULL DEFAULT now(),
 UNIQUE(license_id,reference)
);
CREATE TABLE distribution.releases (
 id uuid PRIMARY KEY, product_id uuid NOT NULL REFERENCES catalog.products(id),
 version varchar(60) NOT NULL, notes text, sha256 char(64) CHECK(sha256 ~ '^[a-f0-9]{64}$'),
 created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(product_id,version)
);
CREATE TABLE security.audit_logs (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, actor_id bigint REFERENCES public.users(id),
 action varchar(100) NOT NULL, target_id uuid, details jsonb NOT NULL DEFAULT '{}'::jsonb,
 created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX audit_created_idx ON security.audit_logs(created_at);
CREATE VIEW licensing.license_summary AS
SELECT l.id,l.customer_id,l.plan_version_id,l.key_hint,l.status,l.starts_at,l.expires_at,l.created_at,l.updated_at,
 p.product_id,p.deployment,p.code AS plan_code,v.version,v.billing_cycle,v.price_minor,v.currency,v.max_installations,
 v.entitlements,pr.code AS product_code,pr.status AS product_status,c.status AS customer_status,
 (SELECT count(*) FROM licensing.installations i WHERE i.license_id=l.id AND i.status='active') AS active_installations
FROM licensing.licenses l JOIN catalog.plan_versions v ON v.id=l.plan_version_id
JOIN catalog.plans p ON p.id=v.plan_id JOIN catalog.products pr ON pr.id=p.product_id
JOIN core.customers c ON c.id=l.customer_id;
SQL);
    }
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP VIEW licensing.license_summary;
DROP TABLE security.audit_logs, distribution.releases, billing.payments, billing.subscriptions, licensing.installations, licensing.licenses, catalog.plan_versions, catalog.plans, catalog.features, catalog.products, core.customers;
DROP FUNCTION catalog.prevent_version_changes();
DROP INDEX public.users_single_owner;
ALTER TABLE public.users DROP COLUMN is_owner;
DROP SCHEMA security, distribution, billing, licensing, catalog, core;
SQL);
    }
};
