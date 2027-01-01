<?php
declare(strict_types=1);

/**
 * Klien API RouterOS untuk RouterOS 6.43 ke atas dan RouterOS 7.
 * Satu instance memakai satu koneksi untuk banyak perintah. Ini penting
 * untuk generate voucher ribuan agar tidak login ulang tiap voucher.
 */
/**
 * Batas respons RouterOS. Deadline adalah anggaran keseluruhan per
 * koneksi, dihitung sejak connect dan mencakup login serta semua
 * talk sesudahnya dalam batch yang sama. Deadline tidak pernah
 * di-reset per talk, jadi batch berisi banyak perintah kecil yang
 * masing masing lambat tetap berhenti pada batas total yang sama.
 * Batch voucher yang berhenti di tengah ditandai sebagian tersinkron
 * dan sisanya dicoba lagi antrean, bukan ditahan tanpa akhir.
 * Batas baris dan byte tetap per perintah agar satu respons raksasa
 * tidak menghabiskan memori.
 */
function routeros_response_limits(): array {
    return ['deadline_seconds' => 30, 'max_rows' => 20000,
        'max_bytes' => 32 * 1024 * 1024, 'max_word_bytes' => 2 * 1024 * 1024];
}
final class RouterOsClient {
    private $sock = null;
    private string $readBuffer = '';
    private float $deadline = 0.0;
    private int $bytesRead = 0;
    private bool $allowPrivate;
    private bool $tlsVerify;
    public function __construct(
        private string $host,
        private int $port,
        private string $user,
        private string $pass,
        private bool $ssl = false,
        ?bool $allowPrivate = null,
        bool $tlsVerify = true
    ) {
        $this->allowPrivate = $allowPrivate ?? (
            envv('MIKHMON_ALLOW_PRIVATE_ROUTER') === '1' && app_env() !== 'production'
        );
        $this->tlsVerify = $tlsVerify;
    }
    public function connect(): array {
        // Anggaran waktu keseluruhan koneksi dimulai di sini, sebelum
        // socket dibuka, dan dipakai bersama login dan semua perintah
        // berikutnya. Koneksi baru sesudah close mendapat anggaran baru.
        $this->deadline = microtime(true)
            + routeros_response_limits()['deadline_seconds'];
        $connectHost = $this->host;
        if (!$this->allowPrivate) {
            $ips = resolve_public_ips($this->host);
            if (!$ips) {
                return ['ok' => false, 'message' => 'Alamat router harus alamat publik. Alamat lokal dan privat ditolak demi keamanan server.'];
            }
            $connectHost = $ips[0];
        }
        $errno = 0; $errstr = '';
        $targetHost = str_contains($connectHost, ':') ? '[' . $connectHost . ']' : $connectHost;
        $target = ($this->ssl ? 'ssl' : 'tcp') . "://{$targetHost}:{$this->port}";
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => $this->tlsVerify,
            'verify_peer_name' => $this->tlsVerify,
            'peer_name' => $this->host,
            'SNI_enabled' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);
        $this->sock = @stream_socket_client($target, $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->sock) {
            return ['ok' => false, 'message' => "Tidak bisa terhubung ke {$this->host}:{$this->port}. Periksa alamat, port API, dan firewall router."];
        }
        stream_set_timeout($this->sock, 15);
        if (function_exists('socket_import_stream')) {
            $rawSocket = @socket_import_stream($this->sock);
            if ($rawSocket) @socket_set_option($rawSocket, SOL_TCP, TCP_NODELAY, 1);
        }
        $r = $this->talk(['/login', '=name=' . $this->user, '=password=' . $this->pass]);
        if ($this->hasTrap($r)) {
            $this->close();
            return ['ok' => false, 'message' => 'Login API ditolak router. Periksa username dan password API.'];
        }
        return ['ok' => true, 'message' => 'Terhubung ke router.'];
    }
    private function writeWord(string $w): void {
        $len = strlen($w);
        if ($len < 0x80) $h = chr($len);
        elseif ($len < 0x4000) $h = chr(($len >> 8) | 0x80) . chr($len & 0xFF);
        elseif ($len < 0x200000) $h = chr(($len >> 16) | 0xC0) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        elseif ($len < 0x10000000) $h = chr(0xE0) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        else $h = chr(0xF0) . chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        $packet = $h . $w;
        $written = 0;
        while ($written < strlen($packet)) {
            $this->applyRemainingTimeout();
            $n = fwrite($this->sock, substr($packet, $written));
            if ($n === false || $n === 0) throw new RuntimeException('Koneksi router terputus saat mengirim perintah.');
            $written += $n;
        }
    }
    private function applyRemainingTimeout(): void {
        $this->checkDeadline();
        if ($this->deadline > 0 && $this->sock) {
            $remaining = $this->deadline - microtime(true);
            if ($remaining <= 0) {
                throw new RuntimeException('Respons router melewati batas waktu total.');
            }
            $seconds = (int)floor(min(15.0, $remaining));
            $micros = (int)round((min(15.0, $remaining) - $seconds) * 1000000);
            if ($micros >= 1000000) { $seconds++; $micros -= 1000000; }
            stream_set_timeout($this->sock, $seconds, $micros);
        }
    }
    private function checkDeadline(): void {
        if ($this->deadline > 0 && microtime(true) > $this->deadline) {
            throw new RuntimeException('Respons router melewati batas waktu total.');
        }
        if ($this->bytesRead > routeros_response_limits()['max_bytes']) {
            throw new RuntimeException('Respons router terlalu besar.');
        }
    }
    private function readExact(int $len): ?string {
        while (strlen($this->readBuffer) < $len) {
            $this->applyRemainingTimeout();
            $chunk = fread($this->sock, 8192);
            if ($chunk === '' || $chunk === false) return null;
            $this->bytesRead += strlen($chunk);
            $this->checkDeadline();
            $this->readBuffer .= $chunk;
        }
        $data = substr($this->readBuffer, 0, $len);
        $this->readBuffer = substr($this->readBuffer, $len);
        return $data;
    }
    private function readWord(): ?string {
        $b = $this->readExact(1);
        if ($b === null) return null;
        $c = ord($b);
        if (($c & 0x80) === 0) $len = $c;
        elseif (($c & 0xC0) === 0x80) {
            $x = $this->readExact(1); if ($x === null) return null;
            $len = (($c & 0x3F) << 8) + ord($x);
        } elseif (($c & 0xE0) === 0xC0) {
            $x = $this->readExact(2); if ($x === null) return null;
            $len = (($c & 0x1F) << 16) + (ord($x[0]) << 8) + ord($x[1]);
        } elseif (($c & 0xF0) === 0xE0) {
            $x = $this->readExact(3); if ($x === null) return null;
            $len = (($c & 0x0F) << 24) + (ord($x[0]) << 16) + (ord($x[1]) << 8) + ord($x[2]);
        } else {
            $x = $this->readExact(4); if ($x === null) return null;
            $len = (ord($x[0]) << 24) + (ord($x[1]) << 16) + (ord($x[2]) << 8) + ord($x[3]);
        }
        if ($len > routeros_response_limits()['max_word_bytes']) {
            throw new RuntimeException('Respons router terlalu besar.');
        }
        return $len === 0 ? '' : $this->readExact($len);
    }
    public function talk(array $words): array {
        // Deadline keseluruhan per koneksi tidak di-reset di sini.
        // Hanya talk pertama tanpa connect yang memulai anggaran,
        // talk berikutnya memakai sisa anggaran koneksi yang sama.
        if ($this->deadline <= 0) {
            $this->deadline = microtime(true)
                + routeros_response_limits()['deadline_seconds'];
        }
        $this->checkDeadline();
        $this->bytesRead = 0;
        $packet = '';
        foreach (array_merge($words, ['']) as $w) {
            $w = (string)$w;
            $len = strlen($w);
            if ($len < 0x80) $h = chr($len);
            elseif ($len < 0x4000) $h = chr(($len >> 8) | 0x80) . chr($len & 0xFF);
            elseif ($len < 0x200000) $h = chr(($len >> 16) | 0xC0) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
            elseif ($len < 0x10000000) $h = chr(0xE0) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
            else $h = chr(0xF0) . chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
            $packet .= $h . $w;
        }
        $written = 0;
        while ($written < strlen($packet)) {
            $this->applyRemainingTimeout();
            $n = fwrite($this->sock, substr($packet, $written));
            if ($n === false || $n === 0) throw new RuntimeException('Koneksi router terputus saat mengirim perintah.');
            $written += $n;
        }
        $rows = []; $row = [];
        while (true) {
            $this->checkDeadline();
            $w = $this->readWord();
            if ($w === null) throw new RuntimeException('Koneksi router terputus saat membaca respons.');
            if ($w === '') {
                if ($row) $rows[] = $row;
                if (count($rows) > routeros_response_limits()['max_rows']) {
                    throw new RuntimeException('Respons router terlalu banyak baris.');
                }
                $row = [];
                $last = end($rows);
                if ($last && (isset($last['!done']) || isset($last['!trap']) || isset($last['!fatal']))) break;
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
    private function hasTrap(array $rows): bool {
        foreach ($rows as $row) if (isset($row['!trap']) || isset($row['!fatal'])) return true;
        return false;
    }
    private function result(array $rows, string $okMessage): array {
        foreach ($rows as $row) {
            if (isset($row['!trap']) || isset($row['!fatal'])) {
                return ['ok' => false, 'message' => $row['message'] ?? 'Router menolak perintah.'];
            }
        }
        return ['ok' => true, 'message' => $okMessage];
    }
    public function systemInfo(): array {
        $resource = $this->talk(['/system/resource/print', '=.proplist=version,board-name,architecture-name,uptime,cpu-load,free-memory,total-memory']);
        $identity = $this->talk(['/system/identity/print', '=.proplist=name']);
        $info = [];
        foreach (array_merge($resource, $identity) as $row) {
            foreach (['version','board-name','architecture-name','uptime','cpu-load','free-memory','total-memory','name'] as $k) {
                if (isset($row[$k])) $info[$k] = $row[$k];
            }
        }
        return $info;
    }
    public function addHotspotUser(string $username, string $password, string $profile, string $comment = '', ?int $validityMinutes = null, array $extra = []): array {
        $words = ['/ip/hotspot/user/add', '=name=' . $username, '=password=' . $password,
            '=profile=' . $profile, '=comment=' . $comment];
        if ($validityMinutes !== null && $validityMinutes > 0) {
            $words[] = '=limit-uptime=' . routeros_duration($validityMinutes);
        }
        foreach (['server','disabled','limit-bytes-total','mac-address'] as $key) {
            if (isset($extra[$key]) && $extra[$key] !== '' && $extra[$key] !== null) $words[] = '=' . $key . '=' . $extra[$key];
        }
        $r = $this->result($this->talk($words), 'User dibuat di router.');
        if (!$r['ok'] && str_contains(strtolower($r['message']), 'already have user')) {
            return ['ok' => true, 'message' => 'User sudah ada di router.', 'already' => true];
        }
        return $r;
    }
    public function addHotspotUsers(array $users): array {
        $ok = 0; $failed = [];
        foreach ($users as $u) {
            try {
                $r = $this->addHotspotUser(
                    (string)$u['username'], (string)$u['password'], (string)$u['profile'],
                    (string)($u['comment'] ?? ''), isset($u['validity_minutes']) ? (int)$u['validity_minutes'] : null,
                    is_array($u['extra'] ?? null) ? $u['extra'] : []
                );
            } catch (Throwable $ex) {
                $failed[(string)$u['username']] = $ex->getMessage();
                break;
            }
            if ($r['ok']) $ok++;
            else $failed[(string)$u['username']] = $r['message'];
        }
        return ['ok' => $failed === [], 'created' => $ok, 'failed' => $failed,
            'message' => $failed === [] ? "$ok user tersinkron ke router." : "$ok user tersinkron, " . count($failed) . ' gagal.'];
    }
    public function addProfile(string $name, string $rateLimit, int $sharedUsers, ?int $validityMinutes = null, array $extra = []): array {
        $rate = $rateLimit;
        if (!empty($extra['burst_limit'])) {
            $rate .= ' ' . $extra['burst_limit'];
            if (!empty($extra['burst_threshold'])) $rate .= ' ' . $extra['burst_threshold'];
            if (!empty($extra['burst_time'])) $rate .= ' ' . $extra['burst_time'];
        }
        $words = ['/ip/hotspot/user/profile/add', '=name=' . $name, '=rate-limit=' . $rate,
            '=shared-users=' . $sharedUsers];
        if ($validityMinutes !== null && $validityMinutes > 0) {
            $words[] = '=session-timeout=' . routeros_duration($validityMinutes);
        }
        foreach (['address-pool','mac-cookie-timeout','on-login'] as $key) {
            if (!empty($extra[$key])) $words[] = '=' . $key . '=' . $extra[$key];
        }
        $r = $this->result($this->talk($words), 'Profile dibuat di router.');
        if (!$r['ok'] && str_contains(strtolower($r['message']), 'already have')) {
            return ['ok' => true, 'message' => 'Profile sudah ada di router.', 'already' => true];
        }
        return $r;
    }
    private function removeByName(string $path, string $name, string $label): array {
        $r = $this->talk([$path . '/print', '?name=' . $name, '=.proplist=.id']);
        foreach ($r as $row) {
            if (!empty($row['.id'])) {
                return $this->result($this->talk([$path . '/remove', '=.id=' . $row['.id']]), "$label dihapus dari router.");
            }
        }
        return ['ok' => true, 'message' => "$label tidak ditemukan di router."];
    }
    public function removeHotspotUser(string $username): array {
        return $this->removeByName('/ip/hotspot/user', $username, 'User');
    }
    public function removeProfile(string $name): array {
        return $this->removeByName('/ip/hotspot/user/profile', $name, 'Profil');
    }
    public function activeCount(): ?int {
        $r = $this->talk(['/ip/hotspot/active/print', '=count-only=']);
        foreach ($r as $row) if (isset($row['ret'])) return (int)$row['ret'];
        return null;
    }
    public function command(array $words): array {
        $rows = $this->talk($words);
        $result = $this->result($rows, 'Perintah router berhasil.');
        $data = [];
        foreach ($rows as $row) {
            if (isset($row['!re'])) {
                unset($row['!re']);
                $data[] = $row;
            } elseif (isset($row['!done']) && isset($row['ret'])) {
                $result['ret'] = $row['ret'];
            }
        }
        $result['rows'] = $data;
        return $result;
    }
    public function printRows(string $path, array $query = [], string $proplist = ''): array {
        $words = [$path . '/print'];
        foreach ($query as $k => $v) $words[] = '?' . $k . '=' . $v;
        if ($proplist !== '') $words[] = '=.proplist=' . $proplist;
        return $this->command($words);
    }
    public function setById(string $path, string $id, array $values): array {
        $words = [$path . '/set', '=.id=' . $id];
        foreach ($values as $k => $v) $words[] = '=' . $k . '=' . $v;
        return $this->command($words);
    }
    public function removeById(string $path, string $id): array {
        return $this->command([$path . '/remove', '=.id=' . $id]);
    }
    public function addRow(string $path, array $values): array {
        $words = [$path . '/add'];
        foreach ($values as $k => $v) if ($v !== '' && $v !== null) $words[] = '=' . $k . '=' . $v;
        return $this->command($words);
    }
    public function close(): void {
        if ($this->sock) fclose($this->sock);
        $this->sock = null;
        $this->deadline = 0.0;
        $this->bytesRead = 0;
        $this->readBuffer = '';
    }
}

function router_client(array $router): RouterOsClient {
    $isVpn = (($router['mode'] ?? '') === 'vpn')
        && preg_match('/^10\.77\.(?:[0-9]{1,3})\.(?:[0-9]{1,3})$/', (string)$router['host']) === 1;
    return new RouterOsClient(
        (string)$router['host'], (int)$router['api_port'], (string)$router['username'],
        decrypt_secret((string)$router['pass_enc']), (($router['mode'] ?? '') === 'nyata-ssl'),
        $isVpn ? true : null, (int)($router['tls_verify'] ?? 1) === 1
    );
}
function router_action(array $router, string $action, array $args): array {
    if (($router['mode'] ?? 'simulasi') === 'simulasi') {
        $created = $action === 'add_users' ? count($args['users'] ?? []) : 1;
        return ['ok' => true, 'simulasi' => true, 'created' => $created, 'failed' => [],
            'message' => 'Mode simulasi: aksi dicatat di aplikasi, tidak dikirim ke router nyata.'];
    }
    $client = router_client($router);
    $c = $client->connect();
    if (!$c['ok']) return $c + ['simulasi' => false, 'created' => 0, 'failed' => []];
    try {
        $r = match ($action) {
            'test' => ['ok' => true, 'message' => 'Koneksi API router berhasil.', 'info' => $client->systemInfo()],
            'add_user' => $client->addHotspotUser($args['username'], $args['password'], $args['profile'], $args['comment'] ?? '', $args['validity_minutes'] ?? null, is_array($args['extra'] ?? null) ? $args['extra'] : []),
            'add_users' => $client->addHotspotUsers($args['users'] ?? []),
            'add_profile' => $client->addProfile($args['name'], $args['rate_limit'], (int)$args['shared_users'], $args['validity_minutes'] ?? null, is_array($args['extra'] ?? null) ? $args['extra'] : []),
            'command' => $client->command(is_array($args['words'] ?? null) ? $args['words'] : []),
            'remove_user' => $client->removeHotspotUser($args['username']),
            'remove_profile' => $client->removeProfile($args['name']),
            default => ['ok' => false, 'message' => 'Aksi tidak dikenal.'],
        };
    } catch (Throwable $ex) {
        $r = ['ok' => false, 'message' => $ex->getMessage(), 'created' => 0, 'failed' => []];
    } finally { $client->close(); }
    return $r + ['simulasi' => false];
}
