<?php
namespace App\Services;
/** POSIX ustar with two fixed, regular files. No user-controlled paths or archive extraction. */
final class PrivateBundle {
    public static function path(string $id): string {
        if (!preg_match('/^[a-f0-9-]{36}$/D',$id)) throw new \InvalidArgumentException('Invalid artifact id');
        return storage_path('app/runia-artifacts/'.$id.'.zip');
    }
    public static function header(string $name,int $size): string {
        if (!in_array($name,['software.zip','runia-manifest.jwt'],true) || $size<0 || $size>104857600) throw new \InvalidArgumentException('Invalid tar entry');
        $header=str_pad($name,100,"\0").sprintf('%07o',0644)."\0".str_repeat('0000000' . "\0",2).sprintf('%011o',$size)."\0".sprintf('%011o',0)."\0".str_repeat(' ',8).'0'.str_repeat("\0",100)."ustar\0".'00'.str_repeat("\0",247);
        $header=str_pad($header,512,"\0");
        if(strlen($header)!==512) throw new \LogicException('Invalid tar header length');
        return substr_replace($header,sprintf('%06o',array_sum(unpack('C*',$header)))."\0 ",148,8);
    }
    public static function padding(int $size): string {return str_repeat("\0",(512-$size%512)%512);}
    public static function size(int $size,int $manifest): int {return 2048+$size+strlen(self::padding($size))+$manifest+strlen(self::padding($manifest));}
    public static function write($file,int $size,string $manifest): void {
        echo self::header('software.zip',$size);
        if (fpassthru($file)!==$size) throw new \RuntimeException('Artifact changed during transfer');
        echo self::padding($size),self::header('runia-manifest.jwt',strlen($manifest)),$manifest,self::padding(strlen($manifest)),str_repeat("\0",1024);
    }
}
