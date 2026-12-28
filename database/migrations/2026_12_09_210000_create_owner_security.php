<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void { DB::unprepared(<<<'SQL'
CREATE TABLE security.owner_mfa (
 user_id bigint PRIMARY KEY REFERENCES public.users(id) ON DELETE CASCADE,
 secret_encrypted text NOT NULL, last_step bigint NOT NULL DEFAULT -1,
 enabled_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE security.owner_recovery_codes (
 user_id bigint NOT NULL REFERENCES security.owner_mfa(user_id) ON DELETE CASCADE,
 code_hash char(64) NOT NULL, used_at timestamptz,
 PRIMARY KEY(user_id,code_hash)
);
CREATE TABLE security.owner_sessions (
 id uuid PRIMARY KEY, user_id bigint NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
 ip varchar(45), agent varchar(250), created_at timestamptz NOT NULL DEFAULT now(),
 last_seen_at timestamptz NOT NULL DEFAULT now(), expires_at timestamptz NOT NULL,
 revoked_at timestamptz
);
CREATE INDEX owner_sessions_user_idx ON security.owner_sessions(user_id,expires_at);
SQL); }
    public function down(): void { throw new \RuntimeException('Restore a backup instead of deleting security history.'); }
};
