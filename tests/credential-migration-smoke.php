<?php
declare(strict_types=1);
require __DIR__.'/vault-fixture.php';
$root=sys_get_temp_dir().'/qsl_migration_test_'.bin2hex(random_bytes(6));
mkdir($root.'/backend/lib',0700,true);copy_vault_fixture($root);
foreach(['credential-migration.php','oqrs.php','notification-language.php','request-options.php'] as $name)copy(__DIR__.'/../backend/lib/'.$name,$root.'/backend/lib/'.$name);
file_put_contents($root.'/backend/tenant-config/.vault-runtime.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
require $root.'/backend/lib/credential-migration.php';
function migration_check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
try{
    $local=['password'=>'fixed-site-password','username'=>'fixed-site-user'];$mail=['password'=>'fixed-mail-password'];$wl=['site_url'=>'https://fixture.example.test','token'=>'wl2_private_fixture'];
    $config=['db'=>$local,'wavelog'=>$wl,'app'=>['admin_password_hash'=>'fixture-hash'],'mail'=>$mail];
    $path=$root.'/backend/config.php';$code=migration_config_code($path,$root,$config,true);migration_atomic_write($path,$code);
    migration_check((require $path)===$config,'Config compatibility failed');
    migration_check(!str_contains($code,$wl['token']),'API token still plaintext');
    migration_check(str_contains($code,$local['password'])&&str_contains($code,$mail['password']),'Fixed site config unexpectedly changed');
    $db=['host'=>'db.example.test','username'=>'private-user','password'=>'private-password','database'=>'fixture'];
    $path=$root.'/backend/wavelog-db.config.php';$code=migration_config_code($path,$root,$db);migration_atomic_write($path,$code);
    migration_check((require $path)===$db,'Legacy database include failed');
    migration_check(!str_contains($code,$db['username'])&&!str_contains($code,$db['password']),'Database credential plaintext');
    $path=$root.'/backend/tenant-config/'.str_repeat('a',32).'.php';$tenant=['wavelog'=>$wl,'oqrs'=>['database'=>$db]];
    migration_atomic_write($path,migration_config_code($path,$root,$tenant));migration_check((require $path)===$tenant,'Member config compatibility');
    $before=file_get_contents($path);migration_atomic_write($path,migration_config_code($path,$root,['replacement'=>true]));migration_atomic_write($path,$before);migration_check((require $path)===$tenant,'Atomic rollback failed');
    migration_check(count(glob($root.'/backend/.credential-stage-*'))===0,'Staging left behind');
    echo "PASS: encrypted legacy root/member configs, no plaintext external credentials, unchanged fixed site/SMTP settings, compatible includes, atomic replacement and rollback. Temporary files only.\n";
}finally{if(is_dir($root)&&str_starts_with(realpath($root),realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'qsl_migration_test_')){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$f)$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());rmdir($root);}}
