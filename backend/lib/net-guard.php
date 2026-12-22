<?php
declare(strict_types=1);
// Outgoing connections chosen by a user (a member's mail server, an address typed in a setting) must go to the public
// internet: never this machine or a private network. Resolve once with net_public_ips() and connect to that address.

/** True for a global unicast address (not private, reserved, loopback, link-local or multicast). */
function net_is_public_ip(string $ip): bool {
    if (!defined('FILTER_FLAG_GLOBAL_RANGE') || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    $packed = inet_pton($ip);
    if ($packed === false) return false;
    return strlen($packed) === 4 ? ord($packed[0]) < 224 : (ord($packed[0]) & 0xe0) === 0x20;
}

/** The host's addresses (A and AAAA), all public; RuntimeException 'DNS unavailable' or 'Private address rejected'. */
function net_public_ips(string $host): array {
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_column(dns_get_record($host, DNS_A | DNS_AAAA) ?: [], 'ip');
    if (!filter_var($host, FILTER_VALIDATE_IP)) foreach (dns_get_record($host, DNS_AAAA) ?: [] as $row) if (isset($row['ipv6'])) $ips[] = $row['ipv6'];
    $ips = array_values(array_unique($ips));
    if (!$ips) throw new RuntimeException('DNS unavailable');
    foreach ($ips as $ip) if (!net_is_public_ip($ip)) throw new RuntimeException('Private address rejected');
    return $ips;
}
