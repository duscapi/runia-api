<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Administrative authentication now uses a session, never a bearer token.
        DB::table('public.personal_access_tokens')->delete();
    }

    public function down(): void
    {
        // Revoked credentials cannot safely be restored.
    }
};
