<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../lib/bootstrap.php';
try{
    $secrets=[];$owners=['root'];foreach(platform_db()->query('SELECT id FROM qsl_platform_users') as $row)$owners[]=$row['id'];
    foreach($owners as $owner){$data=integration_load($owner);foreach([$data['wavelog']['token']??'',$data['oqrs']['database']['password']??''] as $value)if(is_string($value)&&strlen($value)>=8)$secrets[$value]=true;}
    $paths=[];$root=dirname(__DIR__,2);
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $file){if($file->isFile()&&$file->getSize()<20*1024*1024&&!preg_match('~[/\\\\](?:\.git|node_modules|vendor)[/\\\\]~',$file->getPathname()))$paths[]=$file->getPathname();}
    foreach(array_slice($argv,1) as $path)if(is_file($path))$paths[]=$path;
    $matches=[];foreach(array_unique($paths) as $path){$text=file_get_contents($path);foreach(array_keys($secrets) as $secret)if(str_contains($text,$secret)){$matches[]=$path;break;}}
    echo json_encode(['checked_files'=>count($paths),'plaintext_match_files'=>$matches],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){fwrite(STDERR,"Credential audit failed; no credentials printed.\n");exit(1);}
