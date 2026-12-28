<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
CREATE TABLE billing.renewals (
 id uuid PRIMARY KEY,
 license_id uuid NOT NULL REFERENCES licensing.licenses(id),
 plan_version_id uuid NOT NULL REFERENCES catalog.plan_versions(id),
 payment_id uuid NOT NULL UNIQUE REFERENCES billing.payments(id),
 previous_expires_at timestamptz NOT NULL,
 expires_at timestamptz NOT NULL CHECK(expires_at > previous_expires_at),
 price_minor bigint NOT NULL CHECK(price_minor>=0),
 discount_minor bigint NOT NULL CHECK(discount_minor>=0 AND discount_minor<=price_minor),
 discount_reason varchar(250),
 currency char(3) NOT NULL,
 created_at timestamptz NOT NULL DEFAULT now(),
 CHECK(discount_minor=0 OR (discount_reason IS NOT NULL AND length(trim(discount_reason))>0))
);
CREATE INDEX renewals_license_idx ON billing.renewals(license_id,created_at DESC);
SQL);
    }
    public function down(): void { DB::unprepared('DROP TABLE billing.renewals'); }
};
