<?php
declare(strict_types=1);
// Outgoing connections chosen by a user (net-guard.php): only global unicast addresses, for literal addresses and names.
require __DIR__.'/../backend/lib/net-guard.php';
$blocked=['0.0.0.0','10.0.0.1','127.0.0.1','169.254.169.254','172.16.0.1','192.168.1.1','100.64.0.1','100.100.100.200','100.127.255.254','192.0.2.1','198.18.0.1','198.51.100.1','203.0.113.1','224.0.0.1','239.255.255.250','240.0.0.1','255.255.255.255','::','::1','::ffff:127.0.0.1','::ffff:8.8.8.8','fc00::1','fd00::1','fe80::1','ff02::1','2001:db8::1','64:ff9b::7f00:1'];
foreach($blocked as $ip){
    if(net_is_public_ip($ip))throw new RuntimeException('Non-public IP allowed: '.$ip);
    try{net_public_ips($ip);throw new LogicException('Connection destination allowed: '.$ip);}catch(RuntimeException $error){if($error->getMessage()!=='Private address rejected')throw $error;}
}
foreach(['8.8.8.8','1.1.1.1','2606:4700:4700::1111','2001:4860:4860::8888'] as $ip){
    if(!net_is_public_ip($ip)||net_public_ips($ip)!==[$ip])throw new RuntimeException('Public IP rejected: '.$ip);
}
echo "PASS: non-public IPv4/IPv6, shared/metadata-like ranges, multicast and mapped/NAT64 addresses refused as destinations, public addresses accepted.\n";
