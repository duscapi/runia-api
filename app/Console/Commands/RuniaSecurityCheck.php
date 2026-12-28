<?php
namespace App\Console\Commands;
use App\Services\LeaseSigner;
use App\Http\Middleware\AdminNetwork;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
final class RuniaSecurityCheck extends Command
{
    protected $signature='runia:security-check';
    protected $description='Read-only production readiness checks; never prints secrets';
    public function handle(LeaseSigner $signer): int
    {
        $ok=true;
        $check=function(bool $condition,string $label)use(&$ok) {
            if($condition)$this->info('OK: '.$label);
            else{$ok=false;$this->error('FAIL: '.$label);}
        };
        $production=function(bool $condition,string $label)use($check){if(app()->environment('local')&&!$condition){$this->warn('LOCAL: '.$label.' (requerido en producción)');return;}$check($condition,$label);};
        $production(app()->environment('production'),'APP_ENV=production');
        $check(!config('app.debug'),'APP_DEBUG=false');
        $production(str_starts_with((string)config('app.url'),'https://'),'APP_URL HTTPS');
        $production(!config('runia.docs_enabled'),'Swagger deshabilitado');
        $production(AdminNetwork::validCidrs((array)config('runia.admin_cidrs',[])),'Redes privadas de administración configuradas');
        $check(config('session.driver')==='database' && (bool)config('session.encrypt') && (bool)config('session.block'),'Sesiones en BD, cifradas y serializadas');
        $check(config('session.http_only')===true && in_array(config('session.same_site'),['lax','strict'],true),'Cookies HttpOnly y SameSite');
        $production(config('session.secure')===true,'Cookies Secure');
        $check(!config('session.domain'),'Cookie de host exclusivo (SESSION_DOMAIN sin definir)');
        $check(in_array(config('cache.default'),['database','redis'],true),'Cache persistente compatible con bloqueos y límites');
        try {$plain=bin2hex(random_bytes(16));$check(\Illuminate\Support\Facades\Crypt::decryptString(\Illuminate\Support\Facades\Crypt::encryptString($plain))===$plain,'APP_KEY y cifrado válidos');}catch(\Throwable){$check(false,'APP_KEY inválida o cifrado no disponible');}
        try {
            $path=realpath((string)config('runia.signing_key_path'));
            $public=realpath(public_path());
            $mode=$path!==false?fileperms($path):false;
            $check($path!==false && $public!==false && $mode!==false && is_file($path) && !str_starts_with($path,$public.DIRECTORY_SEPARATOR) && ($mode&0077)===0,'Clave de firma fuera de public/ y sin permisos de grupo/otros');
            $signer->publicKey();$check(true,'Clave Ed25519 válida');
        } catch (\Throwable) {$check(false,'Clave Ed25519 válida');}
        try {
            $role=DB::selectOne("SELECT CASE WHEN EXISTS (SELECT 1 FROM pg_roles r WHERE pg_has_role(current_user,r.oid,'MEMBER') AND (r.rolsuper OR r.rolcreatedb OR r.rolcreaterole OR r.rolreplication OR r.rolbypassrls OR r.rolname IN ('pg_read_all_data','pg_write_all_data','pg_read_server_files','pg_write_server_files','pg_execute_server_program','pg_database_owner'))) OR has_database_privilege(current_user,current_database(),'CREATE') OR EXISTS (SELECT 1 FROM pg_namespace n WHERE n.nspname IN ('public','core','catalog','licensing','billing','distribution','security') AND has_schema_privilege(current_user,n.oid,'CREATE')) THEN 1 ELSE 0 END AS elevated");
            $check($role!==null && (int)$role->elevated===0,'Rol PostgreSQL sin privilegios elevados ni permisos DDL');
            $check((int)DB::table('public.users')->where('is_owner',true)->count()===1,'Exactamente un propietario');
        } catch (\Throwable) {$check(false,'Conexión PostgreSQL y propietario verificables');}
        try {
            $check((int)DB::selectOne("SELECT CASE WHEN to_regclass('licensing.cloud_tickets') IS NOT NULL AND has_table_privilege(current_user,to_regclass('licensing.cloud_tickets'),'SELECT') AND has_table_privilege(current_user,to_regclass('licensing.cloud_tickets'),'INSERT') AND has_table_privilege(current_user,to_regclass('licensing.cloud_tickets'),'UPDATE') THEN 1 ELSE 0 END AS ready")->ready===1,'Cloud: autorizaciones individuales disponibles');
        } catch (\Throwable) {$check(false,'Cloud: migración de autorizaciones pendiente');}
        try {
            $ready=DB::selectOne("SELECT count(*) AS n FROM (VALUES ('licensing.devices'),('licensing.active_sessions'),('licensing.installation_runtime')) AS t(name) WHERE to_regclass(name) IS NOT NULL AND has_table_privilege(current_user,to_regclass(name),'SELECT') AND has_table_privilege(current_user,to_regclass(name),'INSERT') AND has_table_privilege(current_user,to_regclass(name),'UPDATE')");
            $check((int)$ready->n===3,'Dispositivos y sesiones: tablas y permisos disponibles');
        } catch (\Throwable) {$check(false,'Dispositivos y sesiones: migración o permisos pendientes');}
        try {
            $ready=DB::selectOne("SELECT count(*) AS n FROM (VALUES ('distribution.artifacts'),('distribution.downloads')) AS t(name) WHERE to_regclass(name) IS NOT NULL AND has_table_privilege(current_user,to_regclass(name),'SELECT') AND has_table_privilege(current_user,to_regclass(name),'INSERT') AND has_table_privilege(current_user,to_regclass(name),'UPDATE')");
            $check((int)$ready->n===2,'Distribución privada: tablas y permisos disponibles');
        } catch (\Throwable) {$check(false,'Distribución privada: migración o permisos pendientes');}
        $dir=storage_path('app/runia-artifacts');$public=realpath(public_path());$real=realpath(is_dir($dir)?$dir:dirname($dir));
        $check($public!==false && $real!==false && $real!==$public && !str_starts_with($real,$public.DIRECTORY_SEPARATOR) && !is_link($dir) && (is_dir($dir)?is_writable($dir)&&(fileperms($dir)&0077)===0:is_writable(dirname($dir))),'Distribución privada: almacenamiento fuera de public/');
        try { $owner=DB::table('public.users')->where('is_owner',true)->first(); $mfa=$owner?\App\Services\OwnerSecurity::mfa($owner->id):null; $valid=false; if($mfa){$raw=base64_decode(\Illuminate\Support\Facades\Crypt::decryptString($mfa->secret_encrypted),true);$valid=$raw!==false&&strlen($raw)===20;} $production($valid,'2FA configurado y secreto descifrable'); if($owner)\App\Services\OwnerSecurity::query($owner->id)->count(); $check(true,'Registro administrativo de sesiones disponible'); }catch(\Throwable){$check(false,'Migración de seguridad o 2FA inválido');}
        $backup=realpath((string)config('runia.backup_dir'));$recipients=realpath((string)config('runia.backup_recipients'));$root=realpath(base_path());
        $production($backup!==false&&$recipients!==false&&is_file($recipients)&&is_readable($recipients)&&is_dir($backup)&&is_writable($backup)&&(fileperms($backup)&0077)===0&&$backup!==$root&&!str_starts_with($backup,$root.DIRECTORY_SEPARATOR)&&!str_starts_with($recipients,$root.DIRECTORY_SEPARATOR),'Directorio de backups y destinatarios age configurados');
        $this->warn('Comprobar aparte: TLS real, VPN/ACL, restauración, Composer/npm audit, scheduler, monitoreo externo y pruebas HTTP del SDK.');
        return $ok?self::SUCCESS:self::FAILURE;
    }
}
