<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../lib/bootstrap.php';require __DIR__.'/../lib/credential-migration.php';
$apply=in_array('--apply',$argv,true);$root=realpath(dirname(__DIR__,2));$pdo=platform_db();$guard=null;$backup=null;
try{
    $guard=fopen(__DIR__.'/../tenant-config/.migration-lock.php','c+');if(!$guard||!flock($guard,LOCK_EX|LOCK_NB))throw new RuntimeException('MIGRATION_BUSY');
    $owners=['root'];foreach($pdo->query('SELECT id FROM qsl_platform_users') as $row)$owners[]=$row['id'];
    $pending=[];$files=[];$reports=[];$existing=[];
    foreach($owners as $owner){
        $stored=integration_row($owner);$legacy=integration_legacy($owner);$data=integration_load($owner);
        if($stored)$existing[$owner]=$stored;
        if(integration_ready($data)){
            $roundtrip=vault_open($owner,vault_seal($owner,$data));if($roundtrip!==$data)throw new RuntimeException('INTEGRATION_ROUNDTRIP_FAILED');
            $reports[$owner]=migration_verify_connection($roundtrip);
            if(!$stored)$pending[$owner]=$data;
        }
        $path=$owner==='root'?$root.'/backend/config.php':$root.'/backend/tenant-config/'.$owner.'.php';
        if(is_file($path)){
            $text=file_get_contents($path);$config=require $path;
            if(!str_contains($text,'vault_open(')&&($owner!=='root'||!empty($config['wavelog']['token'])))$files[$path]=['old'=>$text,'new'=>migration_config_code($path,$root,$config,$owner==='root'),'expected'=>$config];
            $oqrs=$owner==='root'?(is_file($root.'/backend/oqrs.config.php')?require $root.'/backend/oqrs.config.php':[]):($config['oqrs']??[]);
            $dbPath=$oqrs['database_config']??null;
            if(is_string($dbPath)&&is_file($dbPath)){
                $resolved=realpath($dbPath);$allowed=realpath($root.'/backend').DIRECTORY_SEPARATOR;
                if(!str_starts_with($resolved,$allowed))throw new RuntimeException('EXTERNAL_CONFIG_REQUIRES_MANUAL_MIGRATION');
                $text=file_get_contents($resolved);if(!str_contains($text,'vault_open(')){$dbConfig=require $resolved;$files[$resolved]=['old'=>$text,'new'=>migration_config_code($resolved,$root,$dbConfig),'expected'=>$dbConfig];}
            }
        }
    }
    foreach($argv as $arg)if(str_starts_with($arg,'--archive=')){
        $path=realpath(substr($arg,10));
        if(!$path||!is_file($path)||str_starts_with(strtolower(str_replace('\\','/',$path)),strtolower(str_replace('\\','/',$root)).'/'))throw new RuntimeException('ARCHIVE_MUST_BE_EXISTING_EXTERNAL_DOCUMENT');
        $old=file_get_contents($path);if(!str_starts_with($old,'# Encrypted credential archive'))$files[$path]=['old'=>$old,'archive'=>true];
    }
    echo json_encode(['phase'=>'preflight','mode'=>$apply?'apply':'check','accounts'=>count($owners),'new_encrypted_records'=>count($pending),'plaintext_files_to_migrate'=>count($files),'checks'=>$reports],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    if(!$apply)exit(0);
    $backupDir=getenv('QSL_CREDENTIAL_BACKUP_DIR');$realBackup=$backupDir?realpath($backupDir):false;
    if(!$realBackup||!is_dir($realBackup)||str_starts_with(strtolower(str_replace('\\','/',$realBackup)).'/',strtolower(str_replace('\\','/',$root)).'/'))throw new RuntimeException('BACKUP_DIRECTORY_MUST_EXIST_OUTSIDE_WEBROOT');
    $backup=$realBackup.'/qsl-credentials-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.vault.json';
    foreach($files as &$file)if(!empty($file['archive']))$file['new']="# Encrypted credential archive\n\nThe previous document is preserved inside the encrypted migration backup:\n\n".$backup."\n\nIt can only be opened with this install's runtime key. Do not upload plaintext output to the website.\n";unset($file);
    $snapshot=['files'=>array_map(fn($f)=>$f['old'],$files),'existing_integrations'=>$existing,'pending_owners'=>array_keys($pending)];$sealed=vault_seal('migration-backup',$snapshot);
    if(vault_open('migration-backup',$sealed)!==$snapshot)throw new RuntimeException('BACKUP_VERIFICATION_FAILED');
    $handle=fopen($backup,'x');if(!$handle)throw new RuntimeException('BACKUP_CREATE_FAILED');@chmod($backup,0600);try{if(fwrite($handle,$sealed)!==strlen($sealed)||!fflush($handle))throw new RuntimeException('BACKUP_WRITE_FAILED');}finally{fclose($handle);}
    $changed=[];$pdo->beginTransaction();
    try{
        foreach($pending as $owner=>$data){
            $s=$pdo->prepare('SELECT owner FROM qsl_integrations WHERE owner=? FOR UPDATE');$s->execute([$owner]);if($s->fetch())throw new RuntimeException('CONFIG_CHANGED_DURING_MIGRATION');
            integration_write($owner,['mode'=>'own','data'=>$data],'root');
            if(integration_load($owner)!==$data)throw new RuntimeException('DATABASE_ENVELOPE_VERIFICATION_FAILED');
        }
        foreach($files as $path=>$file){
            if(file_get_contents($path)!==$file['old'])throw new RuntimeException('FILE_CHANGED_DURING_MIGRATION');
            migration_atomic_write($path,$file['new']);$changed[]=$path;
            if(!empty($file['archive'])){if(file_get_contents($path)!==$file['new'])throw new RuntimeException('ARCHIVE_POINTER_VERIFICATION_FAILED');}
            elseif((require $path)!==$file['expected'])throw new RuntimeException('COMPATIBILITY_CONFIG_VERIFICATION_FAILED');
        }
        foreach(array_keys($reports) as $owner)$reports[$owner]=migration_verify_connection(integration_load($owner));
        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();foreach(array_reverse($changed) as $path)migration_atomic_write($path,$files[$path]['old']);throw $e;
    }
    echo json_encode(['phase'=>'complete','encrypted_records'=>count($pending),'encrypted_files'=>count($files),'backup'=>$backup,'checks'=>$reports],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){
    $safe=$e instanceof PDOException?'DATABASE_ERROR_'.($e->errorInfo[1]??$e->getCode()):$e->getMessage();
    if(!preg_match('/^[A-Z0-9_]+$/D',$safe))$safe='MIGRATION_FAILED';
    fwrite(STDERR,json_encode(['phase'=>'failed','code'=>$safe,'backup'=>$backup],JSON_UNESCAPED_SLASHES)."\n");exit(1);
}finally{if(is_resource($guard)){flock($guard,LOCK_UN);fclose($guard);}}
