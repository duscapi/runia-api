<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Owner inbox. The audit log is the durable event source; no secrets copied. */
class NotificationCenter
{
    public const TYPES = ['license_expired','license_expiring','sale_pending','installation_stale','activation_rejected','runtime_conflict','hardware_mismatch','device_pending','installation_activated','license_issued','sale_paid','renewal_paid','payment_recorded','release_created','download_started','installation_transferred'];
    public function preferences(): array
    {
        $p=DB::table('security.notification_preferences')->where('id',1)->first();
        return ['lead_days'=>(int)$p->lead_days,'muted_types'=>json_decode($p->muted_types,true,512,JSON_THROW_ON_ERROR),'synced_at'=>$p->synced_at];
    }
    public function visible()
    {
        return DB::table('security.notifications')->whereNotIn('type',$this->preferences()['muted_types']);
    }
    public function sync(): void
    {
        DB::transaction(function () {
            // Serialize scheduled and manual runs, including preference changes.
            DB::table('security.notification_preferences')->where('id',1)->lockForUpdate()->first();
            DB::unprepared(<<<'SQL'
WITH current_alerts AS MATERIALIZED (
 SELECT 'license_expired:'||l.id AS dedupe_key, 'license_expired' AS type, 'critical' AS priority,
 'Licencia vencida' AS title, c.name||' · '||p.name||' · '||l.plan_code AS body,
 'licenses' AS resource, l.id AS entity_id, l.customer_id, l.product_id
 FROM licensing.license_summary l JOIN core.customers c ON c.id=l.customer_id JOIN catalog.products p ON p.id=l.product_id
 WHERE l.status='active' AND l.customer_status='active' AND l.product_status='active' AND l.expires_at<=now()
 UNION ALL
 SELECT 'license_expiring:'||l.id, 'license_expiring','high','Licencia próxima a vencer',c.name||' · '||p.name||' · '||l.plan_code,
 'licenses',l.id,l.customer_id,l.product_id
 FROM licensing.license_summary l JOIN core.customers c ON c.id=l.customer_id JOIN catalog.products p ON p.id=l.product_id
 CROSS JOIN security.notification_preferences pref
 WHERE l.status='active' AND l.customer_status='active' AND l.product_status='active' AND l.expires_at>now() AND l.expires_at<=now()+make_interval(days=>pref.lead_days)
 UNION ALL
 SELECT 'sale_pending:'||s.id,'sale_pending','high','Venta pendiente de cobro',c.name||' · '||p.name,
 'sales',s.id,s.customer_id,p.id
 FROM billing.sales s JOIN core.customers c ON c.id=s.customer_id JOIN catalog.plan_versions v ON v.id=s.plan_version_id JOIN catalog.plans pl ON pl.id=v.plan_id JOIN catalog.products p ON p.id=pl.product_id
 WHERE s.status='pending'
 UNION ALL
 SELECT 'installation_stale:'||i.id,'installation_stale','medium','Instalación sin validación reciente',c.name||' · '||coalesce(nullif(i.label,''),p.name),
 'installations',i.id,l.customer_id,l.product_id
 FROM licensing.installations i JOIN licensing.license_summary l ON l.id=i.license_id JOIN core.customers c ON c.id=l.customer_id JOIN catalog.products p ON p.id=l.product_id
 WHERE i.status='active' AND l.status='active' AND l.customer_status='active' AND l.product_status='active' AND l.starts_at<=now() AND (l.expires_at IS NULL OR l.expires_at>now())
 AND coalesce(i.last_seen_at,i.created_at)<now()-coalesce((SELECT make_interval(days=>a.offline_days) FROM catalog.app_settings a WHERE a.product_id=l.product_id),CASE WHEN i.checks_daily THEN interval '3 days' ELSE interval '15 minutes' END)
 UNION ALL
 SELECT 'device_pending:'||d.id,'device_pending','high','Dispositivo pendiente de autorización',c.name||' · '||d.label,
 'licenses',l.id,l.customer_id,l.product_id
 FROM licensing.devices d JOIN licensing.installations i ON i.id=d.installation_id JOIN licensing.license_summary l ON l.id=d.license_id JOIN core.customers c ON c.id=l.customer_id
 WHERE d.status='pending' AND i.status='active' AND l.status='active' AND l.customer_status='active' AND l.product_status='active' AND l.starts_at<=now() AND (l.expires_at IS NULL OR l.expires_at>now())
), upserted AS (
 INSERT INTO security.notifications AS existing(dedupe_key,type,kind,priority,title,body,resource,entity_id,customer_id,product_id)
 SELECT dedupe_key,type,'alert',priority,title,body,resource,entity_id,customer_id,product_id FROM current_alerts WHERE true
 ON CONFLICT(dedupe_key) DO UPDATE SET
  title=excluded.title,body=excluded.body,customer_id=excluded.customer_id,product_id=excluded.product_id,
  created_at=CASE WHEN existing.resolved_at IS NOT NULL THEN now() ELSE existing.created_at END,
  read_at=CASE WHEN existing.resolved_at IS NOT NULL THEN NULL ELSE existing.read_at END,
  archived_at=NULL,resolved_at=NULL,updated_at=now()
 WHERE existing.resolved_at IS NOT NULL OR existing.body IS DISTINCT FROM excluded.body
 RETURNING id
)
UPDATE security.notifications n SET resolved_at=now(),updated_at=now()
 WHERE n.kind='alert' AND n.resolved_at IS NULL AND NOT EXISTS(SELECT 1 FROM current_alerts a WHERE a.dedupe_key=n.dedupe_key);
SQL);
            // Read a bounded history of committed audit events. Unique keys prevent duplicates,
            // even if an earlier identity value commits after a later one.
            DB::unprepared(<<<'SQL'
WITH events AS (
 SELECT a.id,a.created_at,CASE WHEN a.action='distribution.download_started' THEN dl.license_id ELSE a.target_id END AS target_id,
 CASE a.action WHEN 'installation.activated' THEN 'installation_activated' WHEN 'license.issued' THEN 'license_issued'
 WHEN 'sale.paid' THEN 'sale_paid' WHEN 'license.renewal_paid' THEN 'renewal_paid' WHEN 'payments.created' THEN 'payment_recorded'
 WHEN 'releases.created' THEN 'release_created' WHEN 'installation.activation_rejected' THEN 'activation_rejected' WHEN 'installation.runtime_conflict' THEN 'runtime_conflict' WHEN 'installation.hardware_mismatch' THEN 'hardware_mismatch' WHEN 'distribution.download_started' THEN 'download_started' WHEN 'installation.transferred' THEN 'installation_transferred' END AS type,
 CASE a.action WHEN 'installation.activated' THEN 'Instalación activada' WHEN 'license.issued' THEN 'Licencia emitida'
 WHEN 'sale.paid' THEN 'Cobro de venta confirmado' WHEN 'license.renewal_paid' THEN 'Renovación completada' WHEN 'payments.created' THEN 'Cobro registrado'
 WHEN 'releases.created' THEN 'Versión de software registrada' WHEN 'installation.activation_rejected' THEN 'Activación rechazada' WHEN 'installation.runtime_conflict' THEN 'Posible duplicación de instalación' WHEN 'installation.hardware_mismatch' THEN 'Cambio de identidad de equipo' WHEN 'distribution.download_started' THEN 'Descarga de software iniciada' WHEN 'installation.transferred' THEN 'Instalación transferida' END AS title,
 CASE a.action WHEN 'installation.transferred' THEN 'installations' WHEN 'installation.activated' THEN 'installations' WHEN 'sale.paid' THEN 'sales' WHEN 'payments.created' THEN 'payments' WHEN 'releases.created' THEN 'releases' ELSE 'licenses' END AS resource,
 coalesce(l.customer_id,s.customer_id) AS customer_id,coalesce(l.product_id,pl.product_id,r.product_id) AS product_id,
 CASE WHEN a.action IN ('installation.activation_rejected','installation.runtime_conflict','installation.hardware_mismatch') THEN 'critical' ELSE 'info' END AS priority,
 a.action
 FROM security.audit_logs a
 LEFT JOIN licensing.installations i ON a.action IN ('installation.activated','installation.transferred') AND i.id=a.target_id
 LEFT JOIN distribution.downloads dl ON a.action='distribution.download_started' AND dl.id=a.target_id
 LEFT JOIN billing.payments pay ON a.action='payments.created' AND pay.id=a.target_id
 LEFT JOIN licensing.license_summary l ON l.id=CASE WHEN a.action IN ('license.issued','license.renewal_paid','installation.activation_rejected','installation.runtime_conflict','installation.hardware_mismatch') THEN a.target_id ELSE coalesce(i.license_id,pay.license_id,dl.license_id) END
 LEFT JOIN billing.sales s ON a.action='sale.paid' AND s.id=a.target_id
 LEFT JOIN catalog.plan_versions v ON v.id=s.plan_version_id LEFT JOIN catalog.plans pl ON pl.id=v.plan_id
 LEFT JOIN distribution.releases r ON a.action='releases.created' AND r.id=a.target_id
 WHERE a.created_at>=now()-interval '30 days' AND a.target_id IS NOT NULL AND (a.action<>'distribution.download_started' OR dl.license_id IS NOT NULL)
 AND a.action IN ('installation.activated','license.issued','sale.paid','license.renewal_paid','payments.created','releases.created','installation.activation_rejected','installation.runtime_conflict','installation.hardware_mismatch','distribution.download_started','installation.transferred')
 AND NOT EXISTS(SELECT 1 FROM security.notifications n WHERE n.dedupe_key='audit:'||a.id)
)
INSERT INTO security.notifications(dedupe_key,type,kind,priority,title,body,resource,entity_id,customer_id,product_id,created_at,updated_at)
SELECT 'audit:'||e.id,e.type,'event',e.priority,e.title,
 concat_ws(' · ',c.name,p.name,CASE WHEN e.action='installation.activation_rejected' THEN 'Instalación duplicada o límite alcanzado' WHEN e.action='installation.runtime_conflict' THEN 'Otra instancia intentó utilizar una autorización vigente' WHEN e.action='installation.hardware_mismatch' THEN 'Validación rechazada: identidad de equipo diferente' END),
 e.resource,e.target_id,e.customer_id,e.product_id,e.created_at,e.created_at
 FROM events e LEFT JOIN core.customers c ON c.id=e.customer_id LEFT JOIN catalog.products p ON p.id=e.product_id WHERE true
 ON CONFLICT(dedupe_key) DO NOTHING;
SQL);
            DB::table('security.notification_preferences')->where('id',1)->update(['synced_at'=>now()]);
        });
    }
    /** Record only known-license limit/duplicate rejections, at most once per 15 min. */
    public function rejectedActivation(string $license): void
    {
        DB::transaction(function () use ($license) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(CAST(? AS text),0))',['activation-rejected:'.$license]);
            if (!DB::table('security.audit_logs')->where('action','installation.activation_rejected')->where('target_id',$license)->where('created_at','>=',now()->subMinutes(15))->exists()) {
                Audit::record('installation.activation_rejected',$license);
            }
        });
    }
    public function runtimeConflict(string $license,bool $hardware=false): void
    {
        DB::transaction(function () use ($license,$hardware) {
            $action=$hardware?'installation.hardware_mismatch':'installation.runtime_conflict';
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(CAST(? AS text),0))',[$action.':'.$license]);
            if (!DB::table('security.audit_logs')->where('action',$action)->where('target_id',$license)->where('created_at','>=',now()->subMinutes(15))->exists()) Audit::record($action,$license);
        });
    }
}
