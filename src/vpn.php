<?php
declare(strict_types=1);

/*
 * VPN tenant Mikhmon.
 *
 * Aplikasi menyimpan alokasi, kunci publik, dan secret tenant terenkripsi.
 * Private key hub dan CA OpenVPN hanya ada di agent. Status aktif hanya
 * ditulis sesudah agent mengonfirmasi peer, route, dan firewall terpasang.
 */

function vpn_schema(?PDO $db = null): PDO {
    $db ??= central_db();
    $db->exec("CREATE TABLE IF NOT EXISTS vpn_allocations(
        account_id INTEGER PRIMARY KEY,
        block_index INTEGER NOT NULL UNIQUE,
        network TEXT NOT NULL UNIQUE,
        router_ip TEXT NOT NULL UNIQUE,
        owner_ip TEXT NOT NULL UNIQUE,
        api_port INTEGER NOT NULL DEFAULT 8728,
        protocol TEXT NOT NULL DEFAULT 'wireguard',
        status TEXT NOT NULL DEFAULT 'pending',
        desired_version INTEGER NOT NULL DEFAULT 0,
        applied_version INTEGER NOT NULL DEFAULT 0,
        last_error TEXT,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS vpn_peers(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        account_id INTEGER NOT NULL DEFAULT 0,
        kind TEXT NOT NULL,
        protocol TEXT NOT NULL,
        address TEXT NOT NULL,
        public_key TEXT,
        username TEXT,
        secret_enc TEXT,
        cert_fingerprint TEXT,
        generation INTEGER NOT NULL DEFAULT 1,
        status TEXT NOT NULL DEFAULT 'pending',
        last_handshake_at TEXT,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        revoked_at TEXT,
        UNIQUE(account_id, kind, generation))");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_vpn_peers_account ON vpn_peers(account_id, kind, status)");
    // Satu reservasi provisioning per akun dan jenis peer. Indeks parsial
    // ini menjadi pagar terakhir bila dua permintaan tiba bersamaan,
    // selain transaksi BEGIN IMMEDIATE pada vpn_reserve_peer.
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_vpn_peers_one_pending
        ON vpn_peers(account_id, kind) WHERE status='pending'");
    $db->exec("CREATE TABLE IF NOT EXISTS vpn_jobs(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        account_id INTEGER NOT NULL DEFAULT 0,
        action TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending',
        attempts INTEGER NOT NULL DEFAULT 0,
        last_error TEXT,
        available_at INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        finished_at TEXT)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_vpn_jobs_status ON vpn_jobs(status, available_at, id)");
    $db->exec("CREATE TABLE IF NOT EXISTS vpn_agent_state(
        id INTEGER PRIMARY KEY CHECK(id=1),
        desired_version INTEGER NOT NULL DEFAULT 0,
        applied_version INTEGER NOT NULL DEFAULT 0,
        hub_public_key TEXT,
        ca_fingerprint TEXT,
        status TEXT NOT NULL DEFAULT 'unknown',
        last_seen_at TEXT,
        last_error TEXT)");
    ensure_column($db, 'vpn_allocations', 'frozen_reason', 'TEXT');
    $db->exec("INSERT OR IGNORE INTO vpn_agent_state(id) VALUES(1)");
    return $db;
}

function vpn_config(): array {
    return [
        'endpoint' => envv('MIKHMON_VPN_ENDPOINT', 'vpn.mikhmon.invalid'),
        'wireguard_port' => max(1024, min(65535, (int)envv('MIKHMON_VPN_WIREGUARD_PORT', '51820'))),
        'openvpn_port' => max(1024, min(65535, (int)envv('MIKHMON_VPN_OPENVPN_PORT', '1195'))),
        'winbox_port' => max(1024, min(65535, (int)envv('MIKHMON_VPN_WINBOX_PORT', '8291'))),
        'agent_url' => rtrim(envv('MIKHMON_VPN_AGENT_URL'), '/'),
        'agent_token' => envv('MIKHMON_VPN_AGENT_TOKEN'),
        'agent_ca' => envv('MIKHMON_VPN_AGENT_CA'),
    ];
}

/**
 * Serialisasi mutasi VPN antar proses app dan worker.
 *
 * Provisioning, pencabutan, freeze, rotasi god, dan rekonsiliasi sama
 * sama mengubah database lalu meminta agent menerapkan snapshot.
 * Tanpa kunci bersama, dua aksi bisa saling menimpa urutan agent
 * walau generation masing masing sudah unik. Storage app dan worker
 * adalah volume yang sama pada compose production dan staging.
 * Kedalaman statis membuat pemanggilan bersarang dalam proses yang
 * sama tidak mengunci dirinya sendiri.
 */
function vpn_with_mutation_lock(callable $operation): mixed {
    static $depth = 0;
    static $handle = null;
    if ($depth > 0) {
        $depth++;
        try {
            return $operation();
        } finally {
            $depth--;
        }
    }
    $path = storage_dir() . '/vpn-mutation.lock';
    $handle = @fopen($path, 'c');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        if (is_resource($handle)) fclose($handle);
        $handle = null;
        throw new RuntimeException('VPN sedang diproses. Tunggu sebentar lalu coba lagi.');
    }
    $depth = 1;
    try {
        return $operation();
    } finally {
        $depth = 0;
        flock($handle, LOCK_UN);
        fclose($handle);
        $handle = null;
    }
}

/**
 * Pesan VPN yang aman ditampilkan ke pengguna.
 *
 * Hanya pesan validasi dan keadaan yang memang ditulis untuk
 * pengguna yang diteruskan. SQLSTATE, nama tabel, path server,
 * pesan curl, dan error mentah agent dicatat di log server oleh
 * pemanggil, tetapi tidak pernah menjadi flash atau catatan agent
 * pada halaman tenant.
 */
function vpn_friendly_error_message(Throwable $ex): string {
    $message = trim($ex->getMessage());
    if (str_starts_with($message, 'Agent VPN tidak terjangkau')) {
        return 'Agent VPN belum bisa dihubungi. Tunggu sebentar lalu coba lagi.';
    }
    $safePrefixes = [
        'Jenis peer VPN tidak valid.',
        'Verifikasi email Anda dulu sebelum membuat VPN.',
        'Langganan tidak aktif, VPN dibekukan.',
        'Peer owner hanya untuk paket Plus Remote.',
        'Peer owner memakai WireGuard.',
        'Agent VPN belum dikonfigurasi.',
        'Agent VPN belum mengonfirmasi',
        'Agent VPN menolak permintaan.',
        'Respons agent VPN tidak',
        'Tanda tangan respons agent VPN tidak valid.',
        'Blok alamat VPN habis.',
        'Email pelanggan belum terverifikasi',
        'Status VPN tidak valid.',
        'Kunci publik WireGuard god tidak valid.',
        'Kunci publik god itu sudah aktif',
        'VPN sedang diproses.',
        'VPN sedang dibuat.',
        'Pembuatan VPN ini sudah digantikan permintaan yang lebih baru.',
    ];
    foreach ($safePrefixes as $prefix) {
        if (str_starts_with($message, $prefix)) return mb_substr($message, 0, 300);
    }
    return 'VPN belum bisa diproses saat ini. Tunggu sebentar lalu coba lagi.';
}

function vpn_subscription_active(array $account): bool {
    // VPN hanya untuk admin atau tenant yang emailnya sudah terverifikasi
    // dan masa aktifnya masih berjalan.
    return ($account['role'] ?? '') === 'admin'
        || (account_email_verified($account)
            && strtotime((string)($account['sub_until'] ?? '')) >= strtotime(date('Y-m-d')));
}

function vpn_block(int $index): array {
    if ($index < 1 || $index > 8190) throw new RuntimeException('Blok alamat VPN habis.');
    $base = (10 << 24) | (77 << 16) | ($index * 8);
    $ip = static fn(int $offset): string => long2ip($base + $offset);
    return ['network' => $ip(0) . '/29', 'router_ip' => $ip(1), 'owner_ip' => $ip(2)];
}

function vpn_allocation(int $accountId): ?array {
    $db = vpn_schema();
    $st = $db->prepare('SELECT * FROM vpn_allocations WHERE account_id=?');
    $st->execute([$accountId]);
    return $st->fetch() ?: null;
}

/**
 * Keputusan alamat router saat operator menyimpan router.
 * Alamat di jaringan VPN Vandiza (10.77.0.0/16) hanya boleh alamat router
 * alokasi tenant itu sendiri, dan otomatis menjadi mode VPN. Alamat VPN
 * tenant lain, hub, god, app, dan owner ditolak demi isolasi. Mode VPN
 * memakai alamat alokasi sendiri apa pun isian alamatnya. Alamat publik
 * hanya untuk router tanpa VPN.
 */
function vpn_router_host_decision(?array $allocation, string $host, string $mode): array {
    $host = trim($host);
    $isVpnRange = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        && str_starts_with($host, '10.77.');
    if ($isVpnRange) {
        if (!$allocation || $host !== (string)$allocation['router_ip']) {
            return ['ok' => false, 'message' => 'Alamat VPN itu bukan alamat router Anda. '
                . 'Pakai alamat router VPN Anda sendiri dari menu VPN Remote.'];
        }
        $mode = 'vpn';
    }
    if ($mode === 'vpn') {
        if (!$allocation) {
            return ['ok' => false, 'message' => 'Buat VPN router dulu di menu VPN Remote.'];
        }
        if (($allocation['status'] ?? '') !== 'active') {
            return ['ok' => false, 'message' => 'VPN router Anda belum aktif. '
                . 'Aktifkan dulu di menu VPN Remote, lalu simpan router ini.'];
        }
        return ['ok' => true, 'mode' => 'vpn', 'host' => (string)$allocation['router_ip'],
            'api_port' => (int)$allocation['api_port']];
    }
    return ['ok' => true, 'mode' => $mode, 'host' => $host, 'api_port' => null];
}

function vpn_peer(int $accountId, string $kind): ?array {
    // Peer yang sedang berlaku hanya active atau frozen. Peer pending
    // adalah reservasi provisioning dan peer revoked adalah riwayat,
    // keduanya tidak boleh dianggap script atau konfigurasi yang bisa
    // dipakai.
    $db = vpn_schema();
    $st = $db->prepare("SELECT * FROM vpn_peers
        WHERE account_id=? AND kind=? AND status IN ('active','frozen')
        ORDER BY generation DESC LIMIT 1");
    $st->execute([$accountId, $kind]);
    return $st->fetch() ?: null;
}

function vpn_latest_peer(int $accountId, string $kind): ?array {
    $db = vpn_schema();
    $st = $db->prepare("SELECT * FROM vpn_peers
        WHERE account_id=? AND kind=? ORDER BY generation DESC LIMIT 1");
    $st->execute([$accountId, $kind]);
    return $st->fetch() ?: null;
}

/**
 * Reservasi generation peer berikutnya secara atomik.
 *
 * Generation dihitung dari semua status, termasuk revoked. Inilah
 * perbaikan bug peer dicabut lalu dibuat ulang: peer aktif memang
 * tidak ada, tetapi generation lama tetap sudah terpakai dan tidak
 * boleh dipilih lagi. Baris pending ditulis dalam BEGIN IMMEDIATE
 * sebelum agent dipanggil, jadi dua permintaan bersamaan tidak bisa
 * memilih generation yang sama. Permintaan kedua yang tiba saat
 * reservasi masih segar ditolak dengan pesan ramah. Reservasi yang
 * ditinggal proses mati lebih dari dua menit dicabut agar akun tidak
 * terkunci selamanya, generationnya tetap tidak dipakai ulang.
 */
function vpn_reserve_peer(int $accountId, string $kind, string $protocol,
        string $address, ?PDO $db = null): array {
    $db = vpn_schema($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT id, updated_at FROM vpn_peers
            WHERE account_id=? AND kind=? AND status='pending'
            ORDER BY generation DESC");
        $st->execute([$accountId, $kind]);
        $pending = $st->fetchAll();
        $st->closeCursor();
        foreach ($pending as $row) {
            $updatedAt = strtotime((string)$row['updated_at']);
            if ($updatedAt !== false && $updatedAt < time() - 120) {
                $db->prepare("UPDATE vpn_peers
                    SET status='revoked', secret_enc=NULL, revoked_at=?, updated_at=?
                    WHERE id=? AND status='pending'")
                    ->execute([date('c'), date('c'), (int)$row['id']]);
            } else {
                throw new RuntimeException(
                    'VPN sedang dibuat. Tunggu sebentar lalu muat ulang halaman ini.');
            }
        }
        $st = $db->prepare("SELECT COALESCE(MAX(generation),0)+1 AS generation
            FROM vpn_peers WHERE account_id=? AND kind=?");
        $st->execute([$accountId, $kind]);
        $generation = (int)$st->fetch()['generation'];
        $st->closeCursor();
        $db->prepare("INSERT INTO vpn_peers(
                account_id,kind,protocol,address,generation,status,created_at,updated_at)
            VALUES(?,?,?,?,?,'pending',?,?)")
            ->execute([$accountId, $kind, $protocol, $address, $generation,
                date('c'), date('c')]);
        $id = (int)$db->lastInsertId();
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    $st = $db->prepare('SELECT * FROM vpn_peers WHERE id=?');
    $st->execute([$id]);
    return $st->fetch();
}

function vpn_fail_reserved_peer(int $peerId): void {
    try {
        vpn_schema()->prepare("UPDATE vpn_peers
            SET status='revoked', secret_enc=NULL, revoked_at=?, updated_at=?
            WHERE id=? AND status='pending'")
            ->execute([date('c'), date('c'), $peerId]);
    } catch (Throwable $ex) {
        error_log('vpn reservasi gagal dicabut: ' . $ex->getMessage());
    }
}

/**
 * Aktifkan reservasi sesudah agent mengonfirmasi material.
 *
 * Peer lama dicabut dan reservasi diaktifkan dalam satu transaksi.
 * Bila reservasi ternyata sudah digantikan generation yang lebih
 * baru, reservasi ini dicabut dan tidak boleh menimpa peer baru.
 */
function vpn_activate_reserved_peer(array $reserved, array $material, int $version): array {
    $db = vpn_schema();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare('SELECT * FROM vpn_peers WHERE id=?');
        $st->execute([(int)$reserved['id']]);
        $current = $st->fetch();
        $st->closeCursor();
        if (!$current || $current['status'] !== 'pending') {
            throw new RuntimeException(
                'Pembuatan VPN ini sudah digantikan permintaan yang lebih baru. Muat ulang halaman ini.');
        }
        $st = $db->prepare("SELECT COUNT(*) c FROM vpn_peers
            WHERE account_id=? AND kind=? AND generation>? AND status!='revoked'");
        $st->execute([(int)$current['account_id'], $current['kind'],
            (int)$current['generation']]);
        $newer = (int)$st->fetch()['c'];
        $st->closeCursor();
        if ($newer > 0) {
            $db->prepare("UPDATE vpn_peers
                SET status='revoked', secret_enc=NULL, revoked_at=?, updated_at=?
                WHERE id=? AND status='pending'")
                ->execute([date('c'), date('c'), (int)$current['id']]);
            $db->exec('COMMIT');
            throw new RuntimeException(
                'Pembuatan VPN ini sudah digantikan permintaan yang lebih baru. Muat ulang halaman ini.');
        }
        $db->prepare("UPDATE vpn_peers
            SET status='revoked', secret_enc=NULL, revoked_at=?, updated_at=?
            WHERE account_id=? AND kind=? AND id<>?
              AND status IN ('active','frozen')")
            ->execute([date('c'), date('c'), (int)$current['account_id'],
                $current['kind'], (int)$current['id']]);
        $db->prepare("UPDATE vpn_peers
            SET public_key=?, username=?, secret_enc=?, cert_fingerprint=?,
                status='active', updated_at=?
            WHERE id=? AND status='pending'")
            ->execute([
                $material['public_key'] ?? null,
                $material['username'] ?? null,
                encrypt_secret(json_encode($material, JSON_UNESCAPED_SLASHES)),
                $material['cert_fingerprint'] ?? null,
                date('c'),
                (int)$current['id'],
            ]);
        $db->prepare("UPDATE vpn_allocations
            SET status='active', frozen_reason=NULL, desired_version=?, applied_version=?,
                last_error=NULL, updated_at=?
            WHERE account_id=?")
            ->execute([$version, $version, date('c'), (int)$current['account_id']]);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    $st = $db->prepare('SELECT * FROM vpn_peers WHERE id=?');
    $st->execute([(int)$reserved['id']]);
    return $st->fetch();
}

function vpn_allocate(array $account, int $apiPort, string $protocol): array {
    return vpn_with_mutation_lock(
        static fn(): array => vpn_allocate_locked($account, $apiPort, $protocol));
}

function vpn_allocate_locked(array $account, int $apiPort, string $protocol): array {
    $db = vpn_schema();
    $apiPort = max(1, min(65535, $apiPort));
    $protocol = $protocol === 'openvpn' ? 'openvpn' : 'wireguard';
    $existing = vpn_allocation((int)$account['id']);
    if ($existing) {
        if ((int)$existing['api_port'] !== $apiPort || $existing['protocol'] !== $protocol) {
            $db->prepare('UPDATE vpn_allocations SET api_port=?, protocol=?, updated_at=? WHERE account_id=?')
                ->execute([$apiPort, $protocol, date('c'), (int)$account['id']]);
            $existing = vpn_allocation((int)$account['id']);
        }
        return $existing;
    }
    $db->beginTransaction();
    try {
        $next = (int)$db->query('SELECT COALESCE(MAX(block_index),0)+1 n FROM vpn_allocations')->fetch()['n'];
        $block = vpn_block($next);
        $db->prepare('INSERT INTO vpn_allocations(account_id,block_index,network,router_ip,owner_ip,api_port,protocol,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,? ,?,?)')
            ->execute([(int)$account['id'], $next, $block['network'], $block['router_ip'], $block['owner_ip'],
                $apiPort, $protocol, 'pending', date('c'), date('c')]);
        $db->commit();
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        throw $ex;
    }
    audit((int)$account['id'], 'vpn_allocate', $block['network'] . ' ' . $protocol);
    return vpn_allocation((int)$account['id']);
}

function vpn_next_desired_version(): int {
    $db = vpn_schema();
    $db->exec('UPDATE vpn_agent_state SET desired_version=desired_version+1 WHERE id=1');
    return (int)$db->query('SELECT desired_version FROM vpn_agent_state WHERE id=1')->fetch()['desired_version'];
}

function vpn_desired_snapshot(?int $version = null): array {
    $db = vpn_schema();
    $state = $db->query('SELECT * FROM vpn_agent_state WHERE id=1')->fetch();
    $version ??= (int)$state['desired_version'];
    $cfg = vpn_config();
    $allocations = [];
    $rows = $db->query("SELECT a.*, acc.plan, acc.sub_until, acc.status account_status, acc.email_verified_at
        FROM vpn_allocations a JOIN accounts acc ON acc.id=a.account_id ORDER BY a.block_index")->fetchAll();
    foreach ($rows as $r) {
        $active = $r['account_status'] === 'active'
            && !empty($r['email_verified_at'])
            && strtotime((string)$r['sub_until']) >= strtotime(date('Y-m-d'))
            && $r['status'] === 'active';
        $allocations[] = [
            'account_id' => (int)$r['account_id'],
            'network' => $r['network'],
            'router_ip' => $r['router_ip'],
            'owner_ip' => $r['owner_ip'],
            'api_port' => (int)$r['api_port'],
            'winbox_port' => $cfg['winbox_port'],
            'plan' => $r['plan'],
            'active' => $active,
        ];
    }
    $peers = [];
    $peerRows = $db->query("SELECT p.*, a.plan, a.sub_until, a.status account_status, a.email_verified_at, al.status allocation_status
        FROM vpn_peers p
        LEFT JOIN accounts a ON a.id=p.account_id
        LEFT JOIN vpn_allocations al ON al.account_id=p.account_id
        WHERE p.status IN ('active','frozen')
        ORDER BY p.account_id, p.kind, p.generation")->fetchAll();
    foreach ($peerRows as $p) {
        $enabled = $p['status'] === 'active';
        if ((int)$p['account_id'] > 0) {
            $enabled = $enabled && $p['account_status'] === 'active'
                && !empty($p['email_verified_at'])
                && strtotime((string)$p['sub_until']) >= strtotime(date('Y-m-d'))
                && $p['allocation_status'] === 'active';
            if ($p['kind'] === 'owner') $enabled = $enabled && $p['plan'] === 'plus';
        }
        $peers[] = [
            'account_id' => (int)$p['account_id'],
            'kind' => $p['kind'],
            'protocol' => $p['protocol'],
            'address' => $p['address'],
            'public_key' => $p['public_key'] ?: '',
            'username' => $p['username'] ?: '',
            'cert_fingerprint' => $p['cert_fingerprint'] ?: '',
            'generation' => (int)$p['generation'],
            'enabled' => $enabled,
        ];
    }
    return [
        'version' => $version,
        'network' => '10.77.0.0/16',
        'hub_ip' => '10.77.0.1',
        'god_ip' => '10.77.0.2',
        'app_ip' => '10.77.0.3',
        'wireguard_port' => $cfg['wireguard_port'],
        'openvpn_port' => $cfg['openvpn_port'],
        'allocations' => $allocations,
        'peers' => $peers,
    ];
}

function vpn_agent_request(string $path, array $payload): array {
    $cfg = vpn_config();
    if ($cfg['agent_url'] === '' || strlen($cfg['agent_token']) < 32) {
        throw new RuntimeException('Agent VPN belum dikonfigurasi.');
    }
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if ($body === false) throw new RuntimeException('Payload agent VPN tidak valid.');
    $timestamp = (string)time();
    $nonce = bin2hex(random_bytes(16));
    $signature = hash_hmac('sha256', $timestamp . "\n" . $nonce . "\n" . $body, $cfg['agent_token']);
    $ch = curl_init($cfg['agent_url'] . $path);
    $options = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-Mikhmon-Timestamp: ' . $timestamp,
            'X-Mikhmon-Nonce: ' . $nonce,
            'X-Mikhmon-Signature: ' . $signature,
        ],
    ];
    if ($cfg['agent_ca'] !== '') $options[CURLOPT_CAINFO] = $cfg['agent_ca'];
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    if ($raw === false) {
        $error = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('Agent VPN tidak terjangkau: ' . $error);
    }
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $headers = substr((string)$raw, 0, $headerSize);
    $responseBody = substr((string)$raw, $headerSize);
    if (!preg_match('/^X-Mikhmon-Signature:\s*([a-f0-9]{64})\s*$/mi', $headers, $m)) {
        throw new RuntimeException('Respons agent VPN tidak bertanda tangan.');
    }
    $expected = hash_hmac('sha256', $responseBody, $cfg['agent_token']);
    if (!hash_equals($expected, strtolower($m[1]))) {
        throw new RuntimeException('Tanda tangan respons agent VPN tidak valid.');
    }
    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) throw new RuntimeException('Respons agent VPN tidak valid.');
    if ($status < 200 || $status >= 300 || empty($decoded['ok'])) {
        throw new RuntimeException((string)($decoded['error'] ?? 'Agent VPN menolak permintaan.'));
    }
    return $decoded;
}

function vpn_record_agent_success(array $response): void {
    $db = vpn_schema();
    $db->prepare("UPDATE vpn_agent_state SET applied_version=?, hub_public_key=COALESCE(NULLIF(?,''),hub_public_key),
        ca_fingerprint=COALESCE(NULLIF(?,''),ca_fingerprint), status='ok', last_seen_at=?, last_error=NULL WHERE id=1")
        ->execute([(int)($response['applied_version'] ?? 0), (string)($response['hub_public_key'] ?? ''),
            (string)($response['ca_fingerprint'] ?? ''), date('c')]);
}

function vpn_apply_snapshot(string $action = 'apply', int $accountId = 0): array {
    $db = vpn_schema();
    $version = vpn_next_desired_version();
    $snapshot = vpn_desired_snapshot($version);
    $db->prepare("INSERT INTO vpn_jobs(account_id,action,status,attempts,available_at,created_at,updated_at) VALUES(?,?,'running',1,?,?,?)")
        ->execute([$accountId, $action, time(), date('c'), date('c')]);
    $jobId = (int)$db->lastInsertId();
    try {
        $response = vpn_agent_request('/v1/apply', ['snapshot' => $snapshot]);
        if ((int)($response['applied_version'] ?? -1) !== $version) {
            throw new RuntimeException('Agent VPN belum mengonfirmasi versi konfigurasi terbaru.');
        }
        vpn_record_agent_success($response);
        $db->prepare("UPDATE vpn_jobs SET status='done', finished_at=?, updated_at=? WHERE id=?")
            ->execute([date('c'), date('c'), $jobId]);
        if ($accountId > 0) {
            $db->prepare('UPDATE vpn_allocations SET applied_version=?, last_error=NULL, updated_at=? WHERE account_id=?')
                ->execute([$version, date('c'), $accountId]);
        }
        return $response;
    } catch (Throwable $ex) {
        $db->prepare("UPDATE vpn_jobs SET status='pending', last_error=?, available_at=?, updated_at=? WHERE id=?")
            ->execute([mb_substr($ex->getMessage(), 0, 500), time() + 60, date('c'), $jobId]);
        $db->prepare("UPDATE vpn_agent_state SET status='error', last_error=? WHERE id=1")
            ->execute([mb_substr($ex->getMessage(), 0, 500)]);
        if ($accountId > 0) {
            $db->prepare('UPDATE vpn_allocations SET last_error=?, updated_at=? WHERE account_id=?')
                ->execute([vpn_friendly_error_message($ex), date('c'), $accountId]);
        }
        throw $ex;
    }
}

function vpn_provision(array $account, string $kind, string $protocol, int $apiPort): array {
    return vpn_with_mutation_lock(
        static fn(): array => vpn_provision_locked($account, $kind, $protocol, $apiPort));
}

function vpn_provision_locked(array $account, string $kind, string $protocol, int $apiPort): array {
    if (!in_array($kind, ['router', 'owner'], true)) throw new InvalidArgumentException('Jenis peer VPN tidak valid.');
    // Baca ulang akun agar salinan sesi lama tidak bisa melewati gerbang.
    $stAccount = central_db()->prepare("SELECT * FROM accounts WHERE id=?");
    $stAccount->execute([(int)($account['id'] ?? 0)]);
    $account = $stAccount->fetch() ?: $account;
    if (!account_email_verified($account)) {
        throw new RuntimeException('Verifikasi email Anda dulu sebelum membuat VPN.');
    }
    if (!vpn_subscription_active($account)) throw new RuntimeException('Langganan tidak aktif, VPN dibekukan.');
    if ($kind === 'owner' && ($account['plan'] ?? '') !== 'plus') {
        throw new RuntimeException('Peer owner hanya untuk paket Plus Remote.');
    }
    $existingAllocation = vpn_allocation((int)$account['id']);
    if ($existingAllocation && ($existingAllocation['frozen_reason'] ?? '') === 'admin') {
        throw new RuntimeException('VPN dibekukan admin. Hubungi Vandiza Tech untuk membuka kembali.');
    }
    if ($kind === 'owner' && !vpn_peer((int)$account['id'], 'router')) {
        throw new RuntimeException('Buat VPN router dulu sebelum VPN owner.');
    }
    $protocol = $protocol === 'openvpn' ? 'openvpn' : 'wireguard';
    if ($kind === 'owner' && $protocol !== 'wireguard') {
        throw new RuntimeException('Peer owner memakai WireGuard.');
    }
    $allocation = vpn_allocate($account, $apiPort, $kind === 'router' ? $protocol : (string)(vpn_allocation((int)$account['id'])['protocol'] ?? $protocol));
    $old = vpn_peer((int)$account['id'], $kind);
    $previousLatest = vpn_latest_peer((int)$account['id'], $kind);
    $address = $kind === 'router' ? $allocation['router_ip'] : $allocation['owner_ip'];

    // Reservasi generation ditulis dulu secara atomik. Peer revoked
    // tetap dihitung, jadi membuat ulang sesudah dicabut tidak pernah
    // memilih generation lama yang menabrak UNIQUE.
    $reserved = vpn_reserve_peer((int)$account['id'], $kind, $protocol, $address);
    $generation = (int)$reserved['generation'];

    try {
        // Snapshot kandidat dikirim ke agent. Agent membuat material,
        // memasang peer dan firewall, lalu mengembalikan material
        // tenant satu kali. Baris pending tidak masuk snapshot, peer
        // lama tetap berlaku sampai kandidat terkonfirmasi.
        $version = vpn_next_desired_version();
        $snapshot = vpn_desired_snapshot($version);
        foreach ($snapshot['allocations'] as &$item) {
            if ($item['account_id'] === (int)$account['id']) $item['active'] = true;
        }
        unset($item);
        $response = vpn_agent_request('/v1/provision', [
            'snapshot' => $snapshot,
            'peer' => [
                'account_id' => (int)$account['id'],
                'kind' => $kind,
                'protocol' => $protocol,
                'address' => $address,
                'generation' => $generation,
                'enabled' => true,
            ],
        ]);
        if ((int)($response['applied_version'] ?? -1) !== $version || empty($response['material'])) {
            throw new RuntimeException('Agent VPN belum mengonfirmasi provisioning.');
        }
        $peer = vpn_activate_reserved_peer($reserved, $response['material'], $version);
    } catch (Throwable $ex) {
        // Generation reservasi yang gagal tetap dikonsumsi sebagai
        // revoked. Percobaan berikutnya naik ke generation sesudahnya,
        // bukan memakai ulang nomor yang mungkin sudah dilihat agent.
        vpn_fail_reserved_peer((int)$reserved['id']);
        throw $ex;
    }
    vpn_record_agent_success($response);
    if ($kind === 'router') vpn_attach_router($account, $allocation);
    $auditAction = $old ? 'vpn_rotate'
        : (($previousLatest && $previousLatest['status'] === 'revoked')
            ? 'vpn_recreate' : 'vpn_provision');
    audit((int)$account['id'], $auditAction,
        $kind . ' ' . $protocol . ' generasi ' . $generation);
    return $peer;
}

function vpn_attach_router(array $account, ?array $allocation = null): void {
    $allocation ??= vpn_allocation((int)$account['id']);
    if (!$allocation) return;
    $db = tenant_db((int)$account['id']);
    $router = $db->query('SELECT * FROM routers ORDER BY id LIMIT 1')->fetch();
    if ($router) {
        $db->prepare("UPDATE routers SET host=?, api_port=?, mode='vpn', last_status=? WHERE id=?")
            ->execute([$allocation['router_ip'], (int)$allocation['api_port'],
                'VPN aktif, menunggu handshake router.', (int)$router['id']]);
    }
}

function vpn_revoke(array $account, string $kind): void {
    vpn_with_mutation_lock(static function () use ($account, $kind): void {
        vpn_revoke_locked($account, $kind);
    });
}

function vpn_revoke_locked(array $account, string $kind): void {
    if (!in_array($kind, ['router', 'owner'], true)) throw new InvalidArgumentException('Jenis peer VPN tidak valid.');
    $db = vpn_schema();
    $peer = vpn_peer((int)$account['id'], $kind);
    if (!$peer) {
        // Reservasi pending yang ditinggal proses mati ikut dicabut.
        // Kunci mutasi memastikan tidak ada provisioning hidup yang
        // sedang memakai reservasi ini pada proses lain.
        $db->prepare("UPDATE vpn_peers
            SET status='revoked', secret_enc=NULL, revoked_at=?, updated_at=?
            WHERE account_id=? AND kind=? AND status='pending'")
            ->execute([date('c'), date('c'), (int)$account['id'], $kind]);
        return;
    }
    $db->prepare("UPDATE vpn_peers SET status='revoked', secret_enc=NULL, revoked_at=?, updated_at=? WHERE id=?")
        ->execute([date('c'), date('c'), (int)$peer['id']]);
    if ($kind === 'router') {
        // Owner tidak boleh hidup sendiri sesudah router dicabut.
        $db->prepare("UPDATE vpn_peers SET status='revoked', secret_enc=NULL, revoked_at=?, updated_at=?
            WHERE account_id=? AND kind='owner' AND status IN ('active','frozen','pending')")
            ->execute([date('c'), date('c'), (int)$account['id']]);
        $db->prepare("UPDATE vpn_allocations SET status='revoked', frozen_reason=NULL, updated_at=? WHERE account_id=?")
            ->execute([date('c'), (int)$account['id']]);
    }
    try {
        vpn_apply_snapshot('revoke_' . $kind, (int)$account['id']);
    } catch (Throwable $ex) {
        audit((int)$account['id'], 'vpn_revoke_pending', $kind);
        throw $ex;
    }
    audit((int)$account['id'], 'vpn_revoke', $kind);
}

function vpn_set_allocation_status(array $account, string $status, string $reason): void {
    vpn_with_mutation_lock(static function () use ($account, $status, $reason): void {
        vpn_set_allocation_status_locked($account, $status, $reason);
    });
}

function vpn_set_allocation_status_locked(array $account, string $status, string $reason): void {
    if (!in_array($status, ['active', 'frozen'], true)) throw new InvalidArgumentException('Status VPN tidak valid.');
    if ($status === 'active') {
        $stAccount = central_db()->prepare("SELECT * FROM accounts WHERE id=?");
        $stAccount->execute([(int)($account['id'] ?? 0)]);
        $fresh = $stAccount->fetch();
        if (!$fresh || !account_email_verified($fresh)) {
            throw new RuntimeException('Email pelanggan belum terverifikasi, VPN tidak bisa diaktifkan.');
        }
    }
    $allocation = vpn_allocation((int)$account['id']);
    if (!$allocation) return;
    $db = vpn_schema();
    $db->prepare('UPDATE vpn_allocations SET status=?, frozen_reason=?, updated_at=? WHERE account_id=?')
        ->execute([$status, $status === 'frozen' ? $reason : null, date('c'), (int)$account['id']]);
    $db->prepare("UPDATE vpn_peers SET status=?, updated_at=? WHERE account_id=? AND status IN ('active','frozen')")
        ->execute([$status, date('c'), (int)$account['id']]);
    vpn_apply_snapshot($status === 'frozen' ? 'freeze' : 'unfreeze', (int)$account['id']);
    audit((int)$account['id'], $status === 'frozen' ? 'vpn_freeze' : 'vpn_unfreeze', $reason);
}

/**
 * Sidik kunci publik WireGuard untuk ditampilkan dan diaudit.
 * Bentuknya SHA-256 dari byte kunci, dikelompokkan agar mudah
 * dibandingkan mata. Kunci publik sendiri tidak rahasia, tetapi audit
 * cukup menyimpan sidiknya.
 */
function vpn_public_key_fingerprint(string $publicKey): string {
    $raw = base64_decode(trim($publicKey), true);
    if ($raw === false || strlen($raw) !== 32) return '';
    return implode(':', str_split(hash('sha256', $raw), 4));
}
function vpn_god_fingerprint(): string {
    $god = vpn_peer(0, 'god');
    return $god ? vpn_public_key_fingerprint((string)($god['public_key'] ?? '')) : '';
}

/**
 * Rotasi kunci publik god. Pemanggil wajib sudah mengonfirmasi kata
 * sandi admin segar dan persetujuan eksplisit Bagus di formulir.
 * Audit mencatat sidik kunci lama dan baru beserta generasi dan admin
 * yang melakukan, termasuk bila agent belum mengonfirmasi penerapan.
 */
function vpn_set_god_public_key(string $publicKey, int $actorId = 0): array {
    return vpn_with_mutation_lock(
        static fn(): array => vpn_set_god_public_key_locked($publicKey, $actorId));
}

function vpn_set_god_public_key_locked(string $publicKey, int $actorId = 0): array {
    $publicKey = trim($publicKey);
    $raw = base64_decode($publicKey, true);
    if ($raw === false || strlen($raw) !== 32) throw new InvalidArgumentException('Kunci publik WireGuard god tidak valid.');
    $newFingerprint = vpn_public_key_fingerprint($publicKey);
    $db = vpn_schema();
    $old = vpn_peer(0, 'god');
    $oldFingerprint = $old ? vpn_public_key_fingerprint((string)($old['public_key'] ?? '')) : '';
    if ($old && hash_equals((string)$old['public_key'], $publicKey)) {
        throw new InvalidArgumentException('Kunci publik god itu sudah aktif, sidiknya ' . $newFingerprint . '.');
    }
    $generation = 1;
    $db->exec('BEGIN IMMEDIATE');
    try {
        // Generation god juga dihitung dari riwayat revoked di dalam
        // transaksi tulis, bukan hanya peer aktif yang terlihat.
        $st = $db->prepare("SELECT COALESCE(MAX(generation),0)+1 AS generation
            FROM vpn_peers WHERE account_id=0 AND kind='god'");
        $st->execute();
        $generation = (int)$st->fetch()['generation'];
        $st->closeCursor();
        if ($old) {
            $db->prepare("UPDATE vpn_peers SET status='revoked', revoked_at=?, updated_at=? WHERE id=?")
                ->execute([date('c'), date('c'), (int)$old['id']]);
        }
        $db->prepare("INSERT INTO vpn_peers(account_id,kind,protocol,address,public_key,generation,status,created_at,updated_at)
            VALUES(0,'god','wireguard','10.77.0.2',?,?, 'active',?,?)")
            ->execute([$publicKey, $generation, date('c'), date('c')]);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    $auditDetail = 'admin ' . $actorId . ' generasi ' . $generation
        . ' sidik lama ' . ($oldFingerprint !== '' ? $oldFingerprint : 'belum ada')
        . ' sidik baru ' . $newFingerprint;
    try {
        vpn_apply_snapshot('god_rotate', 0);
    } catch (Throwable $ex) {
        audit(null, 'vpn_god_rotate_pending', $auditDetail . ' agent belum mengonfirmasi');
        throw $ex;
    }
    audit(null, 'vpn_god_rotate', $auditDetail);
    return ['generation' => $generation, 'old_fingerprint' => $oldFingerprint,
        'new_fingerprint' => $newFingerprint];
}

function vpn_reconcile_all(): array {
    return vpn_with_mutation_lock(
        static fn(): array => vpn_reconcile_all_locked());
}

function vpn_reconcile_all_locked(): array {
    central_db()->exec("UPDATE accounts SET plan=pending_plan, pending_plan=NULL, pending_plan_at=NULL
        WHERE pending_plan IS NOT NULL AND pending_plan_at IS NOT NULL
          AND pending_plan_at < date('now','localtime')");
    $db = vpn_schema();
    $changed = 0;
    $rows = $db->query("SELECT a.*, acc.plan, acc.sub_until, acc.status account_status, acc.role, acc.email_verified_at
        FROM vpn_allocations a JOIN accounts acc ON acc.id=a.account_id")->fetchAll();
    foreach ($rows as $r) {
        $account = ['id' => (int)$r['account_id'], 'plan' => $r['plan'], 'sub_until' => $r['sub_until'],
            'role' => $r['role'], 'email_verified_at' => $r['email_verified_at']];
        $shouldActive = $r['account_status'] === 'active' && vpn_subscription_active($account)
            && ($r['frozen_reason'] ?? '') !== 'admin'
            && vpn_peer((int)$r['account_id'], 'router') !== null;
        $target = $shouldActive ? 'active' : 'frozen';
        if ($r['status'] !== 'revoked' && $r['status'] !== $target) {
            if (!(($r['frozen_reason'] ?? '') === 'admin' && $target === 'active')) {
                $db->prepare('UPDATE vpn_allocations SET status=?, frozen_reason=?, updated_at=? WHERE account_id=?')
                    ->execute([$target, $target === 'frozen' ? 'langganan' : null, date('c'), (int)$r['account_id']]);
            }
            $db->prepare("UPDATE vpn_peers SET status=?, updated_at=? WHERE account_id=? AND status IN ('active','frozen')")
                ->execute([$target, date('c'), (int)$r['account_id']]);
            audit((int)$r['account_id'], $target === 'frozen' ? 'vpn_freeze' : 'vpn_unfreeze', 'rekonsiliasi langganan');
            $changed++;
        }
        if ($r['plan'] !== 'plus') {
            $owner = vpn_peer((int)$r['account_id'], 'owner');
            if ($owner && $owner['status'] !== 'revoked') {
                $db->prepare("UPDATE vpn_peers SET status='revoked', secret_enc=NULL, revoked_at=?, updated_at=? WHERE id=?")
                    ->execute([date('c'), date('c'), (int)$owner['id']]);
                audit((int)$r['account_id'], 'vpn_revoke', 'owner downgrade');
                $changed++;
            }
        }
    }
    $pendingSt = $db->prepare("SELECT COUNT(*) c FROM vpn_jobs WHERE status='pending' AND available_at<=?");
    $pendingSt->execute([time()]);
    $pending = (int)$pendingSt->fetch()['c'];
    if ($changed > 0 || $pending > 0) {
        vpn_apply_snapshot('reconcile', 0);
        $db->exec("UPDATE vpn_jobs SET status='done', finished_at='" . date('c') . "', updated_at='" . date('c') . "' WHERE status='pending'");
    }
    $status = vpn_pull_status();
    return ['changed' => $changed, 'pending' => $pending, 'status' => $status];
}

function vpn_pull_status(): array {
    try {
        $response = vpn_agent_request('/v1/status', ['snapshot_version' =>
            (int)vpn_schema()->query('SELECT desired_version FROM vpn_agent_state WHERE id=1')->fetch()['desired_version']]);
        vpn_record_agent_success($response);
        $db = vpn_schema();
        foreach (($response['peers'] ?? []) as $peer) {
            if (empty($peer['last_handshake_at'])) continue;
            $db->prepare('UPDATE vpn_peers SET last_handshake_at=?, updated_at=? WHERE account_id=? AND kind=? AND generation=?')
                ->execute([$peer['last_handshake_at'], date('c'), (int)$peer['account_id'], $peer['kind'], (int)$peer['generation']]);
        }
        return $response;
    } catch (Throwable $ex) {
        vpn_schema()->prepare("UPDATE vpn_agent_state SET status='error', last_error=? WHERE id=1")
            ->execute([mb_substr($ex->getMessage(), 0, 500)]);
        return ['ok' => false, 'error' => $ex->getMessage()];
    }
}

function vpn_material(array $peer): array {
    if (empty($peer['secret_enc'])) return [];
    $decoded = json_decode(decrypt_secret((string)$peer['secret_enc']), true);
    return is_array($decoded) ? $decoded : [];
}

function vpn_router_script(array $account): string {
    // Script memuat private key router. Tenant kedaluwarsa tidak boleh
    // mengambilnya lagi, pemanggil HTTP juga wajib kata sandi segar.
    if (!vpn_subscription_active($account)) return '';
    $allocation = vpn_allocation((int)$account['id']);
    $peer = vpn_peer((int)$account['id'], 'router');
    if (!$allocation || ($allocation['status'] ?? '') !== 'active'
        || ($allocation['frozen_reason'] ?? '') === 'admin'
        || !$peer || $peer['status'] !== 'active') return '';
    $material = vpn_material($peer);
    $cfg = vpn_config();
    $apiPort = (int)$allocation['api_port'];
    $ownerIp = $allocation['owner_ip'];
    if ($peer['protocol'] === 'wireguard') {
        $private = (string)($material['private_key'] ?? '');
        $preshared = (string)($material['preshared_key'] ?? '');
        $hubPublic = (string)($material['hub_public_key'] ?? '');
        return <<<ROS
# Vandiza Mikhmon VPN RouterOS 7
# Jalankan di Terminal Winbox. Aman dijalankan ulang.
/interface wireguard
:if ([:len [find name="vandiza-mikhmon"]] = 0) do={ add name="vandiza-mikhmon" private-key="$private" comment="Vandiza Mikhmon" }
:if ([:len [find name="vandiza-mikhmon"]] > 0) do={ set [find name="vandiza-mikhmon"] private-key="$private" disabled=no comment="Vandiza Mikhmon" }
/ip address
:if ([:len [find interface="vandiza-mikhmon" address="{$allocation['router_ip']}/32"]] = 0) do={ add address="{$allocation['router_ip']}/32" interface="vandiza-mikhmon" comment="Vandiza Mikhmon" }
/interface wireguard peers
:if ([:len [find interface="vandiza-mikhmon" comment="Vandiza Mikhmon Hub"]] = 0) do={ add interface="vandiza-mikhmon" public-key="$hubPublic" preshared-key="$preshared" endpoint-address="{$cfg['endpoint']}" endpoint-port={$cfg['wireguard_port']} allowed-address="10.77.0.1/32,10.77.0.2/32,10.77.0.3/32,$ownerIp/32" persistent-keepalive=25s comment="Vandiza Mikhmon Hub" }
:if ([:len [find interface="vandiza-mikhmon" comment="Vandiza Mikhmon Hub"]] > 0) do={ set [find interface="vandiza-mikhmon" comment="Vandiza Mikhmon Hub"] public-key="$hubPublic" preshared-key="$preshared" endpoint-address="{$cfg['endpoint']}" endpoint-port={$cfg['wireguard_port']} allowed-address="10.77.0.1/32,10.77.0.2/32,10.77.0.3/32,$ownerIp/32" persistent-keepalive=25s disabled=no }
/ip route
:if ([:len [find dst-address="10.77.0.0/16" comment="Vandiza Mikhmon"]] = 0) do={ add dst-address="10.77.0.0/16" gateway="vandiza-mikhmon" comment="Vandiza Mikhmon" }
/ip route
:if ([:len [find dst-address="10.77.0.0/16" comment="Vandiza Mikhmon Blackhole"]] = 0) do={ add dst-address="10.77.0.0/16" type=blackhole distance=2 comment="Vandiza Mikhmon Blackhole" }
# Service api dipastikan hidup pada port tenant yang terdaftar.
# Winbox hanya diaktifkan, port kustom tenant tidak diubah atau
# ditimpa port bawaan. Port Winbox yang sedang dipakai router
# dideteksi di sini dan dipakai aturan firewall di bawah. Batasan
# address pada service tidak diubah script ini, bila pernah
# dibatasi manual tambahkan 10.77.0.2, 10.77.0.3, dan
# $ownerIp ke batasan itu supaya jalur VPN tidak ditolak service.
:local winboxPort 8291
:foreach svc in=[/ip service find name="winbox"] do={ :set winboxPort [/ip service get \$svc port] }
/ip service
set [find name="api"] port=$apiPort disabled=no
set [find name="winbox"] disabled=no
/ip firewall filter
:if ([:len [find comment="Vandiza Mikhmon Established"]] = 0) do={ add chain=input action=accept connection-state=established,related in-interface="vandiza-mikhmon" place-before=0 comment="Vandiza Mikhmon Established" }
:if ([:len [find comment="Vandiza Mikhmon Established"]] > 0) do={ set [find comment="Vandiza Mikhmon Established"] chain=input action=accept connection-state=established,related in-interface="vandiza-mikhmon" disabled=no }
/ip firewall address-list
:if ([:len [find list="vandiza-mikhmon-api" address="10.77.0.2"]] = 0) do={ add list="vandiza-mikhmon-api" address="10.77.0.2" comment="Vandiza Mikhmon" }
:if ([:len [find list="vandiza-mikhmon-api" address="10.77.0.2"]] > 0) do={ set [find list="vandiza-mikhmon-api" address="10.77.0.2"] disabled=no }
:if ([:len [find list="vandiza-mikhmon-api" address="10.77.0.3"]] = 0) do={ add list="vandiza-mikhmon-api" address="10.77.0.3" comment="Vandiza Mikhmon" }
:if ([:len [find list="vandiza-mikhmon-api" address="10.77.0.3"]] > 0) do={ set [find list="vandiza-mikhmon-api" address="10.77.0.3"] disabled=no }
:if ([:len [find list="vandiza-mikhmon-api" address="$ownerIp"]] = 0) do={ add list="vandiza-mikhmon-api" address="$ownerIp" comment="Vandiza Mikhmon" }
:if ([:len [find list="vandiza-mikhmon-api" address="$ownerIp"]] > 0) do={ set [find list="vandiza-mikhmon-api" address="$ownerIp"] disabled=no }
:if ([:len [find list="vandiza-mikhmon-winbox" address="10.77.0.2"]] = 0) do={ add list="vandiza-mikhmon-winbox" address="10.77.0.2" comment="Vandiza Mikhmon" }
:if ([:len [find list="vandiza-mikhmon-winbox" address="10.77.0.2"]] > 0) do={ set [find list="vandiza-mikhmon-winbox" address="10.77.0.2"] disabled=no }
:if ([:len [find list="vandiza-mikhmon-winbox" address="$ownerIp"]] = 0) do={ add list="vandiza-mikhmon-winbox" address="$ownerIp" comment="Vandiza Mikhmon" }
:if ([:len [find list="vandiza-mikhmon-winbox" address="$ownerIp"]] > 0) do={ set [find list="vandiza-mikhmon-winbox" address="$ownerIp"] disabled=no }
/ip firewall filter
:if ([:len [find comment="Vandiza Mikhmon API"]] = 0) do={ add chain=input action=accept protocol=tcp dst-port=$apiPort src-address-list="vandiza-mikhmon-api" in-interface="vandiza-mikhmon" place-before=0 comment="Vandiza Mikhmon API" }
:if ([:len [find comment="Vandiza Mikhmon API"]] > 0) do={ set [find comment="Vandiza Mikhmon API"] chain=input action=accept protocol=tcp dst-port=$apiPort src-address-list="vandiza-mikhmon-api" in-interface="vandiza-mikhmon" disabled=no }
:if ([:len [find comment="Vandiza Mikhmon Winbox"]] = 0) do={ add chain=input action=accept protocol=tcp dst-port=\$winboxPort src-address-list="vandiza-mikhmon-winbox" in-interface="vandiza-mikhmon" place-before=0 comment="Vandiza Mikhmon Winbox" }
:if ([:len [find comment="Vandiza Mikhmon Winbox"]] > 0) do={ set [find comment="Vandiza Mikhmon Winbox"] chain=input action=accept protocol=tcp dst-port=\$winboxPort src-address-list="vandiza-mikhmon-winbox" in-interface="vandiza-mikhmon" disabled=no }
:if ([:len [find comment="Vandiza Mikhmon Drop"]] = 0) do={ add chain=input action=drop in-interface="vandiza-mikhmon" place-before=3 comment="Vandiza Mikhmon Drop" }
:if ([:len [find comment="Vandiza Mikhmon Drop"]] > 0) do={ set [find comment="Vandiza Mikhmon Drop"] chain=input action=drop in-interface="vandiza-mikhmon" disabled=no }
:if ([:len [find comment="Vandiza Mikhmon Forward In"]] = 0) do={ add chain=forward action=drop in-interface="vandiza-mikhmon" place-before=0 comment="Vandiza Mikhmon Forward In" }
:if ([:len [find comment="Vandiza Mikhmon Forward In"]] > 0) do={ set [find comment="Vandiza Mikhmon Forward In"] chain=forward action=drop in-interface="vandiza-mikhmon" disabled=no }
:if ([:len [find comment="Vandiza Mikhmon Forward Out"]] = 0) do={ add chain=forward action=drop out-interface="vandiza-mikhmon" place-before=0 comment="Vandiza Mikhmon Forward Out" }
:if ([:len [find comment="Vandiza Mikhmon Forward Out"]] > 0) do={ set [find comment="Vandiza Mikhmon Forward Out"] chain=forward action=drop out-interface="vandiza-mikhmon" disabled=no }
# Urutan dipaksa tiap script dijalankan ulang, dari aturan terbawah
# ke teratas, supaya accept established, API, dan Winbox selalu di
# atas drop input walau aturan pernah dipindah manual. Semua aturan
# ini hanya menyentuh interface vandiza-mikhmon.
move [find comment="Vandiza Mikhmon Drop"] destination=0
move [find comment="Vandiza Mikhmon Winbox"] destination=0
move [find comment="Vandiza Mikhmon API"] destination=0
move [find comment="Vandiza Mikhmon Established"] destination=0
move [find comment="Vandiza Mikhmon Forward In"] destination=0
move [find comment="Vandiza Mikhmon Forward Out"] destination=0
ROS;
    }

    $username = (string)($material['username'] ?? '');
    $password = (string)($material['password'] ?? '');
    $caName = 'vandiza-mikhmon-ca-' . (int)$account['id'] . '-' . (int)$peer['generation'];
    $certName = 'vandiza-mikhmon-client-' . (int)$account['id'] . '-' . (int)$peer['generation'];
    $caPem = trim((string)($material['ca_pem'] ?? ''));
    $certPem = trim((string)($material['cert_pem'] ?? ''));
    $keyPem = trim((string)($material['key_pem'] ?? ''));
    return <<<ROS
# Vandiza Mikhmon VPN RouterOS 6
# Impor tiga berkas sertifikat di bawah lewat Files lalu Certificate, sesudah itu jalankan bagian OpenVPN.
# Berkas CA: $caName.crt
$caPem
# Berkas sertifikat: $certName.crt
$certPem
# Berkas kunci: $certName.key
$keyPem
/interface ovpn-client
:if ([:len [find name="vandiza-mikhmon"]] = 0) do={ add name="vandiza-mikhmon" connect-to="{$cfg['endpoint']}" port={$cfg['openvpn_port']} mode=ip protocol=tcp user="$username" password="$password" certificate="$certName" auth=sha1 cipher=aes256 add-default-route=no comment="Vandiza Mikhmon" }
:if ([:len [find name="vandiza-mikhmon"]] > 0) do={ set [find name="vandiza-mikhmon"] connect-to="{$cfg['endpoint']}" port={$cfg['openvpn_port']} mode=ip protocol=tcp user="$username" password="$password" certificate="$certName" auth=sha1 cipher=aes256 add-default-route=no disabled=no }
/ip route
:if ([:len [find dst-address="10.77.0.0/16" comment="Vandiza Mikhmon"]] = 0) do={ add dst-address="10.77.0.0/16" gateway="vandiza-mikhmon" comment="Vandiza Mikhmon" }
/ip route
:if ([:len [find dst-address="10.77.0.0/16" comment="Vandiza Mikhmon Blackhole"]] = 0) do={ add dst-address="10.77.0.0/16" type=blackhole distance=2 comment="Vandiza Mikhmon Blackhole" }
# Service api dipastikan hidup pada port tenant yang terdaftar.
# Winbox hanya diaktifkan, port kustom tenant tidak diubah atau
# ditimpa port bawaan. Port Winbox yang sedang dipakai router
# dideteksi di sini dan dipakai aturan firewall di bawah. Batasan
# address pada service tidak diubah script ini, bila pernah
# dibatasi manual tambahkan 10.77.0.2, 10.77.0.3, dan
# $ownerIp ke batasan itu supaya jalur VPN tidak ditolak service.
:local winboxPort 8291
:foreach svc in=[/ip service find name="winbox"] do={ :set winboxPort [/ip service get \$svc port] }
/ip service
set [find name="api"] port=$apiPort disabled=no
set [find name="winbox"] disabled=no
/ip firewall filter
:if ([:len [find comment="Vandiza Mikhmon Established"]] = 0) do={ add chain=input action=accept connection-state=established,related in-interface="vandiza-mikhmon" place-before=0 comment="Vandiza Mikhmon Established" }
:if ([:len [find comment="Vandiza Mikhmon Established"]] > 0) do={ set [find comment="Vandiza Mikhmon Established"] chain=input action=accept connection-state=established,related in-interface="vandiza-mikhmon" disabled=no }
/ip firewall address-list
:if ([:len [find list="vandiza-mikhmon-api" address="10.77.0.2"]] = 0) do={ add list="vandiza-mikhmon-api" address="10.77.0.2" comment="Vandiza Mikhmon" }
:if ([:len [find list="vandiza-mikhmon-api" address="10.77.0.2"]] > 0) do={ set [find list="vandiza-mikhmon-api" address="10.77.0.2"] disabled=no }
:if ([:len [find list="vandiza-mikhmon-api" address="10.77.0.3"]] = 0) do={ add list="vandiza-mikhmon-api" address="10.77.0.3" comment="Vandiza Mikhmon" }
:if ([:len [find list="vandiza-mikhmon-api" address="10.77.0.3"]] > 0) do={ set [find list="vandiza-mikhmon-api" address="10.77.0.3"] disabled=no }
:if ([:len [find list="vandiza-mikhmon-api" address="$ownerIp"]] = 0) do={ add list="vandiza-mikhmon-api" address="$ownerIp" comment="Vandiza Mikhmon" }
:if ([:len [find list="vandiza-mikhmon-api" address="$ownerIp"]] > 0) do={ set [find list="vandiza-mikhmon-api" address="$ownerIp"] disabled=no }
:if ([:len [find list="vandiza-mikhmon-winbox" address="10.77.0.2"]] = 0) do={ add list="vandiza-mikhmon-winbox" address="10.77.0.2" comment="Vandiza Mikhmon" }
:if ([:len [find list="vandiza-mikhmon-winbox" address="10.77.0.2"]] > 0) do={ set [find list="vandiza-mikhmon-winbox" address="10.77.0.2"] disabled=no }
:if ([:len [find list="vandiza-mikhmon-winbox" address="$ownerIp"]] = 0) do={ add list="vandiza-mikhmon-winbox" address="$ownerIp" comment="Vandiza Mikhmon" }
:if ([:len [find list="vandiza-mikhmon-winbox" address="$ownerIp"]] > 0) do={ set [find list="vandiza-mikhmon-winbox" address="$ownerIp"] disabled=no }
/ip firewall filter
:if ([:len [find comment="Vandiza Mikhmon API"]] = 0) do={ add chain=input action=accept protocol=tcp dst-port=$apiPort src-address-list="vandiza-mikhmon-api" in-interface="vandiza-mikhmon" place-before=0 comment="Vandiza Mikhmon API" }
:if ([:len [find comment="Vandiza Mikhmon API"]] > 0) do={ set [find comment="Vandiza Mikhmon API"] chain=input action=accept protocol=tcp dst-port=$apiPort src-address-list="vandiza-mikhmon-api" in-interface="vandiza-mikhmon" disabled=no }
:if ([:len [find comment="Vandiza Mikhmon Winbox"]] = 0) do={ add chain=input action=accept protocol=tcp dst-port=\$winboxPort src-address-list="vandiza-mikhmon-winbox" in-interface="vandiza-mikhmon" place-before=0 comment="Vandiza Mikhmon Winbox" }
:if ([:len [find comment="Vandiza Mikhmon Winbox"]] > 0) do={ set [find comment="Vandiza Mikhmon Winbox"] chain=input action=accept protocol=tcp dst-port=\$winboxPort src-address-list="vandiza-mikhmon-winbox" in-interface="vandiza-mikhmon" disabled=no }
:if ([:len [find comment="Vandiza Mikhmon Drop"]] = 0) do={ add chain=input action=drop in-interface="vandiza-mikhmon" place-before=3 comment="Vandiza Mikhmon Drop" }
:if ([:len [find comment="Vandiza Mikhmon Drop"]] > 0) do={ set [find comment="Vandiza Mikhmon Drop"] chain=input action=drop in-interface="vandiza-mikhmon" disabled=no }
:if ([:len [find comment="Vandiza Mikhmon Forward In"]] = 0) do={ add chain=forward action=drop in-interface="vandiza-mikhmon" place-before=0 comment="Vandiza Mikhmon Forward In" }
:if ([:len [find comment="Vandiza Mikhmon Forward In"]] > 0) do={ set [find comment="Vandiza Mikhmon Forward In"] chain=forward action=drop in-interface="vandiza-mikhmon" disabled=no }
:if ([:len [find comment="Vandiza Mikhmon Forward Out"]] = 0) do={ add chain=forward action=drop out-interface="vandiza-mikhmon" place-before=0 comment="Vandiza Mikhmon Forward Out" }
:if ([:len [find comment="Vandiza Mikhmon Forward Out"]] > 0) do={ set [find comment="Vandiza Mikhmon Forward Out"] chain=forward action=drop out-interface="vandiza-mikhmon" disabled=no }
# Urutan dipaksa tiap script dijalankan ulang, dari aturan terbawah
# ke teratas, supaya accept established, API, dan Winbox selalu di
# atas drop input walau aturan pernah dipindah manual. Semua aturan
# ini hanya menyentuh interface vandiza-mikhmon.
move [find comment="Vandiza Mikhmon Drop"] destination=0
move [find comment="Vandiza Mikhmon Winbox"] destination=0
move [find comment="Vandiza Mikhmon API"] destination=0
move [find comment="Vandiza Mikhmon Established"] destination=0
move [find comment="Vandiza Mikhmon Forward In"] destination=0
move [find comment="Vandiza Mikhmon Forward Out"] destination=0
ROS;
}

function vpn_owner_config(array $account): string {
    // Konfigurasi memuat private key owner. Tenant kedaluwarsa tidak
    // boleh mengunduhnya lagi, pemanggil HTTP wajib kata sandi segar.
    if (!vpn_subscription_active($account)) return '';
    $allocation = vpn_allocation((int)$account['id']);
    $peer = vpn_peer((int)$account['id'], 'owner');
    if (($account['plan'] ?? '') !== 'plus') return '';
    if (!$allocation || ($allocation['status'] ?? '') !== 'active'
        || ($allocation['frozen_reason'] ?? '') === 'admin'
        || !$peer || $peer['status'] !== 'active'
        || !vpn_peer((int)$account['id'], 'router')) return '';
    $material = vpn_material($peer);
    $cfg = vpn_config();
    return "[Interface]\n"
        . 'PrivateKey = ' . ($material['private_key'] ?? '') . "\n"
        . 'Address = ' . $allocation['owner_ip'] . "/32\n"
        . "DNS = 10.77.0.1\n\n"
        . "[Peer]\n"
        . 'PublicKey = ' . ($material['hub_public_key'] ?? '') . "\n"
        . 'PresharedKey = ' . ($material['preshared_key'] ?? '') . "\n"
        . 'Endpoint = ' . $cfg['endpoint'] . ':' . $cfg['wireguard_port'] . "\n"
        . 'AllowedIPs = ' . $allocation['router_ip'] . "/32\n"
        . "PersistentKeepalive = 25\n";
}
