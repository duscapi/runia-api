<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
/** Products that run on phones: self-service trials, short keys and long offline leases. */
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
CREATE TABLE catalog.app_settings (
 product_id uuid PRIMARY KEY REFERENCES catalog.products(id),
 key_prefix varchar(8) NOT NULL UNIQUE CHECK(key_prefix ~ '^[A-Z]{3,8}$'),
 offline_days integer NOT NULL CHECK(offline_days BETWEEN 1 AND 60),
 trial_days integer NOT NULL CHECK(trial_days BETWEEN 1 AND 90),
 marks_key char(64) NOT NULL, -- Hides emails in app_marks. Losing it lets people repeat the trial.
 trial_version_id uuid NOT NULL REFERENCES catalog.plan_versions(id),
 created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now()
);
-- Who already used a product. Only keyed hashes; they outlive the customer's account so a trial is not repeated.
CREATE TABLE licensing.app_marks (
 product_id uuid NOT NULL REFERENCES catalog.products(id),
 kind varchar(10) NOT NULL CHECK(kind IN ('device','email','business')),
 hash char(64) NOT NULL CHECK(hash ~ '^[a-f0-9]{64}$'),
 license_id uuid NOT NULL REFERENCES licensing.licenses(id),
 created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
 PRIMARY KEY(product_id,kind,hash)
);
CREATE INDEX app_marks_license_idx ON licensing.app_marks(license_id);
SQL);
    }
    public function down(): void { DB::unprepared('DROP TABLE licensing.app_marks; DROP TABLE catalog.app_settings;'); }
};
