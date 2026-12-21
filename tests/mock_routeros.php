<?php
declare(strict_types=1);
/**
 * Mock API RouterOS untuk test lokal.
 * Pakai: php tests/mock_routeros.php 18728 /tmp/mock-stats.json
 */
$port = (int)($argv[1] ?? 18728);
$statsFile = $argv[2] ?? sys_get_temp_dir() . '/mikhmon-mock-routeros.json';
$server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if (!$server) { fwrite(STDERR, "$errstr\n"); exit(1); }
file_put_contents($statsFile, json_encode(['ready' => true, 'connections' => 0, 'logins' => 0, 'users' => 0, 'profiles' => 0]));
function read_exact($sock, int $len): ?string {
    $data = '';
    while (strlen($data) < $len) {
        $chunk = fread($sock, $len - strlen($data));
        if ($chunk === '' || $chunk === false) return null;
        $data .= $chunk;
    }
    return $data;
}
function read_word($sock): ?string {
    $b = read_exact($sock, 1);
    if ($b === null) return null;
    $c = ord($b);
    if (($c & 0x80) === 0) $len = $c;
    elseif (($c & 0xC0) === 0x80) $len = (($c & 0x3F) << 8) + ord(read_exact($sock, 1));
    elseif (($c & 0xE0) === 0xC0) { $x = read_exact($sock, 2); $len = (($c & 0x1F) << 16) + (ord($x[0]) << 8) + ord($x[1]); }
    else { $x = read_exact($sock, 3); $len = (($c & 0x0F) << 24) + (ord($x[0]) << 16) + (ord($x[1]) << 8) + ord($x[2]); }
    return $len === 0 ? '' : read_exact($sock, $len);
}
function write_word($sock, string $w): void {
    $len = strlen($w);
    if ($len < 0x80) $h = chr($len);
    elseif ($len < 0x4000) $h = chr(($len >> 8) | 0x80) . chr($len & 0xFF);
    else $h = chr(($len >> 16) | 0xC0) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
    fwrite($sock, $h . $w);
}
function reply($sock, array $rows): void {
    $packet = '';
    foreach ($rows as $row) {
        foreach (array_merge($row, ['']) as $word) {
            $len = strlen($word);
            $packet .= ($len < 0x80 ? chr($len) : chr(($len >> 8) | 0x80) . chr($len & 0xFF)) . $word;
        }
    }
    fwrite($sock, $packet);
}
$stats = ['ready' => true, 'connections' => 0, 'logins' => 0, 'users' => 0, 'profiles' => 0];
while (true) {
    $conn = @stream_socket_accept($server, 30);
    if (!$conn) break;
    $stats['connections']++;
    stream_set_timeout($conn, 10);
    if (function_exists('socket_import_stream')) {
        $rawSocket = @socket_import_stream($conn);
        if ($rawSocket) @socket_set_option($rawSocket, SOL_TCP, TCP_NODELAY, 1);
    }
    while (true) {
        $words = [];
        while (true) {
            $w = read_word($conn);
            if ($w === null) break 2;
            if ($w === '') break;
            $words[] = $w;
        }
        if (!$words) continue;
        $command = $words[0];
        if ($command === '/login') {
            $stats['logins']++;
            reply($conn, [['!done']]);
        } elseif ($command === '/system/resource/print') {
            reply($conn, [['!re', '=version=7.25.3 (stable)', '=board-name=mock', '=architecture-name=x86_64'], ['!done']]);
        } elseif ($command === '/system/identity/print') {
            reply($conn, [['!re', '=name=MockRouter'], ['!done']]);
        } elseif ($command === '/ip/hotspot/user/add') {
            $stats['users']++;
            reply($conn, [['!done', '=ret=*' . $stats['users']]]);
        } elseif ($command === '/ip/hotspot/user/profile/add') {
            $stats['profiles']++;
            reply($conn, [['!done', '=ret=*P' . $stats['profiles']]]);
        } elseif (str_ends_with($command, '/print')) {
            reply($conn, [['!done', '=ret=0']]);
        } else {
            reply($conn, [['!done']]);
        }
        file_put_contents($statsFile, json_encode($stats));
    }
    fclose($conn);
    file_put_contents($statsFile, json_encode($stats));
    break;
}
