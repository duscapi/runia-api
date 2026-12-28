<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Illuminate\Support\Facades\File;
/** Encrypted logical snapshot. The private age identity must stay off the server. */
final class RuniaBackup extends Command {
    protected $signature='runia:backup';
    protected $description='Create an age-encrypted backup of database, configuration, signing keys and artifacts';
    public function handle(): int {
        $dir=realpath((string)config('runia.backup_dir'));$recipients=realpath((string)config('runia.backup_recipients'));
        $root=realpath(base_path());$key=realpath((string)config('runia.signing_key_path'));
        if(!$dir||!$recipients||!$key||!is_dir($dir)||!is_file($recipients)||!is_writable($dir)||($mode=fileperms($dir))===false||($mode&0077)!==0||$dir===$root||str_starts_with($dir,$root.DIRECTORY_SEPARATOR)||$recipients===$root||str_starts_with($recipients,$root.DIRECTORY_SEPARATOR)){$this->error('Configura directorio privado externo (0700) y archivo de destinatarios age fuera del proyecto.');return self::FAILURE;}
        $db=config('database.connections.pgsql');if(config('database.default')!=='pgsql'||!empty($db['url'])||!is_file(base_path('.env'))){$this->error('Backup requiere PostgreSQL configurado por variables DB_* y .env existente.');return self::FAILURE;}
        $lock=fopen($dir.'/.backup.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){$this->error('Ya hay un backup en curso.');return self::FAILURE;}
        $suffix=gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(5));$tmp=$dir.'/.work-'.$suffix;$partial=$dir.'/.runia-'.$suffix.'.age.part';$dest=$dir.'/runia-'.$suffix.'.tar.age';
        $old=umask(0077);
        $run=function(array $cmd,array $env=[]){$p=new Process($cmd,null,$env,null,1800);$p->run();if(!$p->isSuccessful())throw new \RuntimeException('Falló el proceso de backup: '.$cmd[0]);};
        try{
            if(!mkdir($tmp,0700))throw new \RuntimeException('No se pudo crear directorio temporal.');
            // A successful dump is a consistent PostgreSQL snapshot. Published artifacts are immutable.
            $run(['pg_dump','--format=custom','--no-owner','--no-acl','--no-password','--host',(string)$db['host'],'--port',(string)$db['port'],'--username',(string)$db['username'],'--file',$tmp.'/database.dump',(string)$db['database']],['PGPASSWORD'=>(string)$db['password']]);
            $run(['pg_restore','--list',$tmp.'/database.dump']);
            if(!copy(base_path('.env'),$tmp.'/app.env')||!copy($key,$tmp.'/signing.key'))throw new \RuntimeException('No se pudieron copiar secretos.');
            foreach(glob($key.'.public-*')?:[] as $path){if(!is_file($path)||is_link($path)||!copy($path,$tmp.'/runia-signing.key.public-'.substr($path,strlen($key.'.public-'))))throw new \RuntimeException('No se pudo copiar clave pública histórica.');}
            if(is_file($key.'.next')&&(is_link($key.'.next')||!copy($key.'.next',$tmp.'/signing.key.next')))throw new \RuntimeException('No se pudo copiar clave preparada.');
            $art=storage_path('app/runia-artifacts');
            if(is_dir($art)){if(is_link($art))throw new \RuntimeException('Ruta de artefactos inválida.');$run(['cp','-a','--',$art,$tmp.'/artifacts']);}
            else mkdir($tmp.'/artifacts',0700);
            if(file_put_contents($tmp.'/metadata.json',json_encode(['format'=>1,'created_at'=>gmdate(DATE_ATOM),'database'=>$db['database'],'version'=>'2.2.0'],JSON_THROW_ON_ERROR))===false)throw new \RuntimeException('No se pudo escribir metadata.');
            $run(['tar','-C',$tmp,'-cf',$tmp.'.tar','.']);
            $run(['age','-R',$recipients,'-o',$partial,$tmp.'.tar']);
            if(!is_file($partial)||filesize($partial)<100||!rename($partial,$dest))throw new \RuntimeException('No se pudo finalizar backup cifrado.');
            $this->info('Backup cifrado: '.basename($dest));return self::SUCCESS;
        }catch(\Throwable $e){$this->error('Backup fallido. Revisa permisos, conexión y herramientas pg_dump/pg_restore/age.');return self::FAILURE;}
        finally{if(is_dir($tmp))File::deleteDirectory($tmp);foreach([$tmp.'.tar',$partial] as $f)if(is_file($f))@unlink($f);umask($old);flock($lock,LOCK_UN);fclose($lock);}
    }
}
