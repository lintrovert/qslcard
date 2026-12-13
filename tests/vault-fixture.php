<?php
function copy_vault_fixture(string $root): void {
    $dir=$root.'/backend/tenant-config';if(!is_dir($dir))mkdir($dir,0700,true);
    foreach(['credential-vault.php','credential-migration.php','operations-lock.php','http-security.php','password-policy.php','local-cache.php','public-cache.php','business-audit.php','request-mails.php','rate-limit.php','mail-content.php','mail-templates.php','notification-language.php'] as $name)copy(__DIR__.'/../backend/lib/'.$name,$root.'/backend/lib/'.$name);
    if(is_dir($root.'/database'))copy(__DIR__.'/../database/integrations.sql',$root.'/database/integrations.sql');
}
