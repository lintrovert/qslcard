<?php
declare(strict_types=1);
// Every secret is sealed with a random data key, which is itself sealed with this install's runtime key
// (backend/tenant-config/.vault-runtime.php, created at install). Back that file up with the database.
function vault_key_id(): string {return 'runtime-v1';}
function vault_initialize(string $root,PDO $pdo): void {
    $path=$root.'/backend/tenant-config/.vault-runtime.php';
    if(is_file($path)){
        $value=require $path;$raw=is_string($value)?base64_decode($value,true):false;
        if($raw===false||strlen($raw)!==32)throw new RuntimeException('已有运行密钥无效，请从备份恢复，不可覆盖。');
        return;
    }
    if((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='qsl_integrations'")->fetchColumn()>0&&(int)$pdo->query('SELECT COUNT(*) FROM qsl_integrations WHERE envelope IS NOT NULL')->fetchColumn()>0)throw new RuntimeException('已有加密配置但运行密钥缺失，请从备份恢复，不可重新生成。');
    if((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='qsl_recovery_mail'")->fetchColumn()>0&&(int)$pdo->query('SELECT COUNT(*) FROM qsl_recovery_mail')->fetchColumn()>0)throw new RuntimeException('已有加密邮件但运行密钥缺失，请从备份恢复，不可重新生成。');
    $file=@fopen($path,'x');if(!$file)throw new RuntimeException('无法初始化运行密钥，目录不可写或正在初始化。');
    $content='<?php return '.var_export(base64_encode(random_bytes(32)),true).';';
    try{if(fwrite($file,$content)!==strlen($content))throw new RuntimeException('运行密钥写入不完整。');fflush($file);}finally{fclose($file);}
    @chmod($path,0400);
}
function vault_runtime_key(?string $root=null): string {
    $path=($root??dirname(__DIR__,2)).'/backend/tenant-config/.vault-runtime.php';
    if(!is_file($path))throw new RuntimeException('VAULT_RUNTIME_KEY_NOT_INITIALIZED');
    $value=require $path;$raw=is_string($value)?base64_decode($value,true):false;
    if($raw===false||strlen($raw)!==32)throw new RuntimeException('VAULT_RUNTIME_KEY_INVALID');
    return $raw;
}
function vault_encrypt_bytes(#[SensitiveParameter] string $plain,#[SensitiveParameter] string $key,string $aad): string {
    if(strlen($key)!==32)throw new RuntimeException('VAULT_KEY_LENGTH');
    $iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,$aad,16);
    if($cipher===false)throw new RuntimeException('VAULT_ENCRYPT_FAILED');
    return base64_encode($iv.$tag.$cipher);
}
function vault_decrypt_bytes(#[SensitiveParameter] string $cipher,#[SensitiveParameter] string $key,string $aad): string {
    $raw=base64_decode($cipher,true);
    if(strlen($key)!==32||$raw===false||strlen($raw)<28)throw new RuntimeException('VAULT_ENVELOPE_INVALID');
    $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),$aad);
    if($plain===false)throw new RuntimeException('VAULT_AUTHENTICATION_FAILED');return $plain;
}
function vault_seal(string $owner,#[SensitiveParameter] array $data,?string $root=null): string {
    $kid=vault_key_id();$dek=random_bytes(32);$aad='qsl-vault:v1:'.$owner.':'.$kid;
    return json_encode(['v'=>1,'owner'=>$owner,'kid'=>$kid,'payload'=>vault_encrypt_bytes(json_encode($data,JSON_THROW_ON_ERROR),$dek,$aad),'runtime'=>vault_encrypt_bytes($dek,vault_runtime_key($root),$aad.':runtime')],JSON_THROW_ON_ERROR);
}
function vault_open(string $owner,#[SensitiveParameter] string $envelope,?string $root=null): array {
    $e=json_decode($envelope,true,32,JSON_THROW_ON_ERROR);$kid=vault_key_id();
    if(($e['v']??null)!==1||($e['owner']??null)!==$owner||($e['kid']??null)!==$kid)throw new RuntimeException('VAULT_IDENTITY_MISMATCH');
    $aad='qsl-vault:v1:'.$owner.':'.$kid;
    $dek=vault_decrypt_bytes($e['runtime'],vault_runtime_key($root),$aad.':runtime');
    return json_decode(vault_decrypt_bytes($e['payload'],$dek,$aad),true,32,JSON_THROW_ON_ERROR);
}
