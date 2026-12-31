<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
/** A mark of kind "account": an email proved by its owner, that opens its paid licence on another phone. */
return new class extends Migration {
    public function up(): void {
        DB::unprepared("ALTER TABLE licensing.app_marks DROP CONSTRAINT app_marks_kind_check;
ALTER TABLE licensing.app_marks ADD CONSTRAINT app_marks_kind_check CHECK(kind IN ('device','email','business','account'));
CREATE INDEX customers_email_lower_idx ON core.customers(lower(email));");
    }
    public function down(): void {
        DB::unprepared("DROP INDEX core.customers_email_lower_idx; DELETE FROM licensing.app_marks WHERE kind='account';
ALTER TABLE licensing.app_marks DROP CONSTRAINT app_marks_kind_check;
ALTER TABLE licensing.app_marks ADD CONSTRAINT app_marks_kind_check CHECK(kind IN ('device','email','business'));");
    }
};
