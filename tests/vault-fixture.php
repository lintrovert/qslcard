<?php
// The parts every temporary test site needs: the vault and the core libraries bootstrap.php loads,
// and the bundled country file (stations look up their DXCC entity in it).
function copy_vault_fixture(string $root): void {
    $dir=$root.'/backend/tenant-config';if(!is_dir($dir))mkdir($dir,0700,true);
    foreach(['credential-vault.php','operations-lock.php','http-security.php','password-policy.php','local-cache.php','db-tls.php','public-cache.php','business-audit.php','request-mails.php','rate-limit.php','mail-content.php','mail-templates.php','notification-language.php','stations.php','dxcc-lookup.php','legacy-upgrade.php'] as $name)copy(__DIR__.'/../backend/lib/'.$name,$root.'/backend/lib/'.$name);
    if(!is_dir($root.'/backend/data'))mkdir($root.'/backend/data',0700,true);
    copy(__DIR__.'/../backend/data/cty.csv',$root.'/backend/data/cty.csv');
}
/** backend/config.php with $section sealed the way an early version wrote it: the section's contents alone. */
function sealed_config_fixture(string $root,array $config,string $section): string {
    $envelope=vault_seal('config:backend/config.php',$config[$section],$root);$config[$section]=[];
    return "<?php\nif(!function_exists('vault_open'))require_once __DIR__.'/lib/credential-vault.php';\nreturn array_replace(".var_export($config,true).",['".$section."'=>vault_open('config:backend/config.php',".var_export($envelope,true).",dirname(__DIR__))]);\n";
}
