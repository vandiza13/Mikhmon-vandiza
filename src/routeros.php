<?php
declare(strict_types=1);
/**
 * Klien API RouterOS (port 8728) untuk RouterOS 6.43 ke atas dan RouterOS 7.
 * Mode simulasi dipakai untuk pengujian tanpa router nyata dan selalu
 * dinyatakan terbuka di antarmuka.
 */
final class RouterOsClient {
    private $sock = null;
    public function __construct(private string $host, private int $port, private string $user, private string $pass, private bool $ssl = false) {}
    public function connect(): array {
        $errno = 0; $errstr = '';
        if (!host_is_public($this->host)) {
            return ['ok' => false, 'message' => 'Alamat router harus alamat publik. Alamat lokal dan privat ditolak demi keamanan server.'];
        }
        $target = ($this->ssl ? 'ssl' : 'tcp') . "://{$this->host}:{$this->port}";
        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $this->sock = @stream_socket_client($target, $errno, $errstr, 6, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->sock) return ['ok' => false, 'message' => "Tidak bisa terhubung ke {$this->host}:{$this->port}. Periksa alamat, port API, dan firewall router."];
        stream_set_timeout($this->sock, 6);
        $r = $this->talk(['/login', '=name=' . $this->user, '=password=' . $this->pass]);
        if (($r[0]['!trap'] ?? null) !== null || isset($r[0]['message'])) {
            return ['ok' => false, 'message' => 'Login API ditolak router. Periksa username dan password API.'];
        }
        return ['ok' => true, 'message' => 'Terhubung ke router.'];
    }
    private function writeWord(string $w): void {
        $len = strlen($w);
        if ($len < 0x80) $h = chr($len);
        elseif ($len < 0x4000) $h = chr(($len >> 8) | 0x80) . chr($len & 0xFF);
        elseif ($len < 0x200000) $h = chr(($len >> 16) | 0xC0) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        else $h = chr(0xE0) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        fwrite($this->sock, $h . $w);
    }
    private function readWord(): ?string {
        $b = fread($this->sock, 1);
        if ($b === '' || $b === false) return null;
        $c = ord($b);
        if (($c & 0x80) === 0) $len = $c;
        elseif (($c & 0xC0) === 0x80) $len = (($c & 0x3F) << 8) + ord(fread($this->sock, 1));
        elseif (($c & 0xE0) === 0xC0) { $x = fread($this->sock, 2); $len = (($c & 0x1F) << 16) + (ord($x[0]) << 8) + ord($x[1]); }
        elseif (($c & 0xF0) === 0xE0) { $x = fread($this->sock, 3); $len = (($c & 0x0F) << 24) + (ord($x[0]) << 16) + (ord($x[1]) << 8) + ord($x[2]); }
        else { $x = fread($this->sock, 4); $len = (ord($x[0]) << 24) + (ord($x[1]) << 16) + (ord($x[2]) << 8) + ord($x[3]); }
        $data = '';
        while (strlen($data) < $len) {
            $chunk = fread($this->sock, $len - strlen($data));
            if ($chunk === '' || $chunk === false) break;
            $data .= $chunk;
        }
        return $data;
    }
    public function talk(array $words): array {
        foreach ($words as $w) $this->writeWord($w);
        $this->writeWord('');
        $rows = []; $row = [];
        while (true) {
            $w = $this->readWord();
            if ($w === null) break;
            if ($w === '') {
                if ($row) $rows[] = $row;
                $row = [];
                $last = end($rows);
                if ($last && (isset($last['!done']) || isset($last['!trap']))) break;
                continue;
            }
            if (str_starts_with($w, '!')) { $row[$w] = true; continue; }
            if (str_starts_with($w, '=')) {
                $p = explode('=', substr($w, 1), 2);
                $row[$p[0]] = $p[1] ?? '';
            }
        }
        return $rows;
    }
    public function addHotspotUser(string $username, string $password, string $profile, string $comment = ''): array {
        $r = $this->talk(['/ip/hotspot/user/add', '=name=' . $username, '=password=' . $password,
            '=profile=' . $profile, '=comment=' . $comment]);
        foreach ($r as $row) if (isset($row['!trap'])) return ['ok' => false, 'message' => $row['message'] ?? 'Router menolak user.'];
        return ['ok' => true, 'message' => 'User dibuat di router.'];
    }
    public function addProfile(string $name, string $rateLimit, int $sharedUsers): array {
        $r = $this->talk(['/ip/hotspot/user/profile/add', '=name=' . $name, '=rate-limit=' . $rateLimit,
            '=shared-users=' . $sharedUsers]);
        foreach ($r as $row) if (isset($row['!trap'])) return ['ok' => false, 'message' => $row['message'] ?? 'Router menolak profile.'];
        return ['ok' => true, 'message' => 'Profile dibuat di router.'];
    }
    public function removeHotspotUser(string $username): array {
        $r = $this->talk(['/ip/hotspot/user/print', '?name=' . $username, '=.proplist=.id']);
        foreach ($r as $row) {
            if (!empty($row['.id'])) {
                $d = $this->talk(['/ip/hotspot/user/remove', '=.id=' . $row['.id']]);
                foreach ($d as $x) if (isset($x['!trap'])) return ['ok' => false, 'message' => $x['message'] ?? 'Router menolak hapus user.'];
                return ['ok' => true, 'message' => 'User dihapus dari router.'];
            }
        }
        return ['ok' => true, 'message' => 'User tidak ditemukan di router, data aplikasi tetap dihapus.'];
    }
    public function removeProfile(string $name): array {
        $r = $this->talk(['/ip/hotspot/user/profile/print', '?name=' . $name, '=.proplist=.id']);
        foreach ($r as $row) {
            if (!empty($row['.id'])) {
                $d = $this->talk(['/ip/hotspot/user/profile/remove', '=.id=' . $row['.id']]);
                foreach ($d as $x) if (isset($x['!trap'])) return ['ok' => false, 'message' => $x['message'] ?? 'Router menolak hapus profil.'];
                return ['ok' => true, 'message' => 'Profil dihapus dari router.'];
            }
        }
        return ['ok' => true, 'message' => 'Profil tidak ditemukan di router, data aplikasi tetap dihapus.'];
    }
    public function activeCount(): ?int {
        $r = $this->talk(['/ip/hotspot/active/print', '=count-only=']);
        foreach ($r as $row) if (isset($row['ret'])) return (int)$row['ret'];
        return null;
    }
    public function close(): void { if ($this->sock) fclose($this->sock); }
}

/** Jalankan aksi router sesuai mode. Simulasi tidak menyentuh jaringan. */
function router_action(array $router, string $action, array $args): array {
    if (($router['mode'] ?? 'simulasi') === 'simulasi') {
        return ['ok' => true, 'simulasi' => true,
            'message' => 'Mode simulasi: aksi dicatat di aplikasi, tidak dikirim ke router nyata.'];
    }
    $client = new RouterOsClient($router['host'], (int)$router['api_port'], $router['username'], decrypt_secret($router['pass_enc']), ($router['mode'] ?? '') === 'nyata-ssl');
    $c = $client->connect();
    if (!$c['ok']) return $c + ['simulasi' => false];
    try {
        $r = match ($action) {
            'test' => ['ok' => true, 'message' => 'Koneksi API router berhasil.'],
            'add_user' => $client->addHotspotUser($args['username'], $args['password'], $args['profile'], $args['comment'] ?? ''),
            'add_profile' => $client->addProfile($args['name'], $args['rate_limit'], (int)$args['shared_users']),
            'remove_user' => $client->removeHotspotUser($args['username']),
            'remove_profile' => $client->removeProfile($args['name']),
            default => ['ok' => false, 'message' => 'Aksi tidak dikenal.'],
        };
    } finally { $client->close(); }
    return $r + ['simulasi' => false];
}
