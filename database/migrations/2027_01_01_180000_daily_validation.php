<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
/** Programs that validate once a day: what counts as "without connection" changes, and a copy is recognised when the replaced one returns. */
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
ALTER TABLE licensing.installations ADD COLUMN checks_daily boolean NOT NULL DEFAULT false;
ALTER TABLE licensing.installation_runtime ADD COLUMN replaced_id uuid, ADD COLUMN returned_at timestamptz;
SQL);
    }
    public function down(): void {
        DB::unprepared('ALTER TABLE licensing.installation_runtime DROP COLUMN returned_at, DROP COLUMN replaced_id; ALTER TABLE licensing.installations DROP COLUMN checks_daily;');
    }
};
