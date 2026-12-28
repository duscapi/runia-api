<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        DB::unprepared(<<<'SQL'
CREATE TABLE security.notification_preferences (
 id integer PRIMARY KEY CHECK(id=1),
 lead_days integer NOT NULL DEFAULT 30 CHECK(lead_days IN (1,7,30)),
 muted_types jsonb NOT NULL DEFAULT '[]'::jsonb CHECK(jsonb_typeof(muted_types)='array'),
 synced_at timestamptz
);
INSERT INTO security.notification_preferences(id) VALUES (1);
CREATE TABLE security.notifications (
 id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
 dedupe_key text NOT NULL UNIQUE,
 type varchar(40) NOT NULL,
 kind varchar(10) NOT NULL CHECK(kind IN ('alert','event')),
 priority varchar(10) NOT NULL CHECK(priority IN ('critical','high','medium','info')),
 title text NOT NULL, body text NOT NULL,
 resource varchar(30) NOT NULL, entity_id uuid NOT NULL,
 customer_id uuid, product_id uuid,
 created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
 read_at timestamptz, resolved_at timestamptz, archived_at timestamptz,
 CHECK(kind='alert' OR resolved_at IS NULL),
 CHECK(kind='event' OR archived_at IS NULL OR resolved_at IS NOT NULL)
);
CREATE INDEX notifications_recent_idx ON security.notifications(created_at DESC,id DESC);
CREATE INDEX notifications_open_idx ON security.notifications(priority,created_at DESC) WHERE kind='alert' AND resolved_at IS NULL;
CREATE INDEX notifications_unread_idx ON security.notifications(created_at DESC) WHERE read_at IS NULL AND archived_at IS NULL;
CREATE INDEX notifications_customer_idx ON security.notifications(customer_id,created_at DESC);
CREATE INDEX notifications_product_idx ON security.notifications(product_id,created_at DESC);
CREATE INDEX audit_notification_source_idx ON security.audit_logs(created_at,action);
SQL);
    }
    public function down(): void { DB::unprepared('DROP INDEX security.audit_notification_source_idx; DROP TABLE security.notifications, security.notification_preferences;'); }
};
