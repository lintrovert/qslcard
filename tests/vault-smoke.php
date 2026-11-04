<?php
declare(strict_types=1);
require __DIR__.'/vault-fixture.php';
$root=sys_get_temp_dir().'/qsl_vault_test_'.bin2hex(random_bytes(6));
mkdir($root.'/backend/lib',0700,true);copy_vault_fixture($root);
file_put_contents($root.'/backend/tenant-config/.vault-runtime.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
require $root.'/backend/lib/credential-vault.php';
require __DIR__.'/../backend/lib/wavelog.php';
$count=0;
function vault_check(bool $ok,string $why): void {global $count;$count++;if(!$ok)throw new RuntimeException($why);}
function vault_reject(callable $f,string $why): void {try{$f();}catch(Throwable $e){vault_check(true,$why);return;}throw new RuntimeException($why);}
try{
 vault_check(wavelog_scoped_query(['station_ids'=>[1,2]],'qso',['station_id'=>'999'])['station_id']==='1,2','Request scope cannot be overridden');
 vault_check(wavelog_scoped_query(['station_ids'=>[1]],'confirmation',[])['station_id']==='1','Confirmation scope enforced');
 vault_reject(fn()=>wavelog_scoped_query(['station_ids'=>[]],'qso',[]),'Empty scope accepted');
 wavelog_assert_scope([1,2],[['station_id'=>1],['station_id'=>2]]);
 vault_reject(fn()=>wavelog_assert_scope([1],[['station_id'=>2]]),'Out-of-scope response accepted');
 vault_reject(fn()=>wavelog_assert_scope([1],[['id'=>2]]),'Unscoped response accepted');
 $data=['database'=>['password'=>'never-plaintext-123'],'token'=>'api-secret-fixture'];$sealed=vault_seal('owner-a',$data);
 vault_check(!str_contains($sealed,'never-plaintext')&&!str_contains($sealed,'api-secret'),'Ciphertext only');
 vault_check(vault_open('owner-a',$sealed)===$data,'Runtime round trip');
 vault_reject(fn()=>vault_open('owner-b',$sealed),'Cross-owner envelope accepted');
 $e=json_decode($sealed,true);$e['owner']='owner-b';vault_reject(fn()=>vault_open('owner-b',json_encode($e)),'Owner substitution accepted');
 $e=json_decode($sealed,true);$e['kid']=str_repeat('0',64);vault_reject(fn()=>vault_open('owner-a',json_encode($e)),'Key substitution accepted');
 foreach(['payload','runtime'] as $field){$e=json_decode($sealed,true);$raw=base64_decode($e[$field]);$raw[30]=chr(ord($raw[30])^1);$e[$field]=base64_encode($raw);vault_reject(fn()=>vault_open('owner-a',json_encode($e)),'Tampered '.$field);}
 $runtime=$root.'/backend/tenant-config/.vault-runtime.php';$original=file_get_contents($runtime);
 file_put_contents($runtime,'<?php return '.var_export(base64_encode(random_bytes(32)),true).';');vault_reject(fn()=>vault_open('owner-a',$sealed),'Other runtime key accepted');
 unlink($runtime);vault_reject(fn()=>vault_open('owner-a',$sealed),'Missing runtime key accepted');vault_reject(fn()=>vault_seal('owner-a',$data),'Sealed without runtime key');file_put_contents($runtime,$original);
 vault_check(vault_open('owner-a',$sealed)===$data,'Original runtime key opens again');
 echo "PASS: $count scope, ciphertext, owner/key binding, AES-GCM tamper, other/missing runtime key checks.\n";
}finally{if(is_dir($root)&&str_starts_with(realpath($root),realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'qsl_vault_test_')){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$f)$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());rmdir($root);}}
