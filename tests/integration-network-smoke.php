<?php
declare(strict_types=1);
require __DIR__.'/../backend/lib/integration-settings.php';
$blocked=['0.0.0.0','10.0.0.1','127.0.0.1','169.254.169.254','172.16.0.1','192.168.1.1','100.64.0.1','100.100.100.200','100.127.255.254','192.0.2.1','198.18.0.1','198.51.100.1','203.0.113.1','224.0.0.1','239.255.255.250','240.0.0.1','255.255.255.255','::','::1','::ffff:127.0.0.1','::ffff:8.8.8.8','fc00::1','fd00::1','fe80::1','ff02::1','2001:db8::1','64:ff9b::7f00:1'];
foreach($blocked as $ip){
    if(integration_is_public_ip($ip))throw new RuntimeException('Non-public IP allowed: '.$ip);
    try{integration_public_ips($ip);throw new LogicException('Connection destination allowed: '.$ip);}catch(RuntimeException $error){}
}
foreach(['8.8.8.8','1.1.1.1','2606:4700:4700::1111','2001:4860:4860::8888'] as $ip){
    if(!integration_is_public_ip($ip)||integration_public_ips($ip)!==[$ip])throw new RuntimeException('Public IP rejected: '.$ip);
}
$input=['mode'=>'own','site_url'=>'https://example.test','token'=>'wl2_fixture','host'=>'100.100.100.200','database'=>'fixture','username'=>'fixture','password'=>'fixture','station_ids'=>[1]];
try{integration_validate($input,false);throw new LogicException('Untrusted database destination accepted');}catch(InvalidArgumentException $error){}
$input['host']='db.example.test';$input['site_url']='https://100.100.100.200';
try{integration_validate($input,false);throw new LogicException('Untrusted HTTP destination accepted');}catch(InvalidArgumentException $error){}
if(integration_validate($input,true)['data']['trusted']!==true)throw new RuntimeException('Explicit trusted override broken');
echo "PASS: non-public IPv4/IPv6, shared/metadata-like ranges, multicast, mapped/NAT64, public controls, validation and connection-time rejection, explicit trusted override. No network connections or credentials used.\n";
