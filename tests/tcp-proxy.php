<?php
declare(strict_types=1);
// Test helper: forwards 127.0.0.1:<listen> to 127.0.0.1:<target>. Stopping this process simulates the Wavelog
// database becoming unreachable without changing its configured host/port (and so its source identity).
[$listen, $target] = [(int) ($argv[1] ?? 0), (int) ($argv[2] ?? 3306)];
$server = stream_socket_server("tcp://127.0.0.1:$listen", $errno, $error);
if (!$server) { fwrite(STDERR, "listen failed: $error\n"); exit(1); }
$peers = [];   // (int) socket => socket of the other side
$sockets = [];
while (true) {
    $read = array_merge([$server], array_values($sockets)); $write = $except = null;
    if (@stream_select($read, $write, $except, 1) === false) break;
    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = @stream_socket_accept($server, 0); if (!$client) continue;
            $upstream = @stream_socket_client("tcp://127.0.0.1:$target", $errno, $error, 5);
            if (!$upstream) { fclose($client); continue; }
            $sockets[(int) $client] = $client; $sockets[(int) $upstream] = $upstream;
            $peers[(int) $client] = $upstream; $peers[(int) $upstream] = $client;
            continue;
        }
        if (!isset($sockets[(int) $socket])) continue;   // closed earlier in this round together with its peer
        $data = @fread($socket, 65536);
        $other = $peers[(int) $socket] ?? null;
        if ($data === '' || $data === false || !$other) {
            foreach ([$socket, $other] as $s) if ($s) { unset($sockets[(int) $s], $peers[(int) $s]); @fclose($s); }
            continue;
        }
        for ($sent = 0; $sent < strlen($data);) { $n = @fwrite($other, substr($data, $sent)); if (!$n) break; $sent += $n; }
    }
}
