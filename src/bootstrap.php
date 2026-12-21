<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Jakarta');

function envv(string $k, string $d = ''): string {
    $v = getenv($k);
    return $v === false || $v === '' ? $d : $v;
}
function app_env(): string { return envv('MIKHMON_ENV', 'production'); }
function app_version(): string {
    $f = dirname(__DIR__) . '/VERSION';
    return is_file($f) ? trim((string)file_get_contents($f)) : '0.0.0';
}
function storage_dir(): string {
    $d = envv('MIKHMON_STORAGE', dirname(__DIR__) . '/storage');
    if (!is_dir($d . '/tenants')) mkdir($d . '/tenants', 0770, true);
    return $d;
}
function sqlite_connect(string $path): PDO {
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA synchronous=NORMAL');
    $pdo->exec('PRAGMA busy_timeout=10000');
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec('PRAGMA temp_store=MEMORY');
    return $pdo;
}
function ensure_column(PDO $pdo, string $table, string $column, string $definition): void {
    $cols = $pdo->query("PRAGMA table_info($table)")->fetchAll();
    foreach ($cols as $c) if (($c['name'] ?? '') === $column) return;
    $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
}
function central_db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = sqlite_connect(storage_dir() . '/central.sqlite');
    $pdo->exec("CREATE TABLE IF NOT EXISTS accounts(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL, business TEXT NOT NULL, email TEXT NOT NULL UNIQUE,
        pass_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'tenant',
        plan TEXT NOT NULL DEFAULT 'standar', sub_until TEXT NOT NULL,
        created_at TEXT NOT NULL)");
    ensure_column($pdo, 'accounts', 'email_verified_at', 'TEXT');
    ensure_column($pdo, 'accounts', 'status', "TEXT NOT NULL DEFAULT 'active'");
    ensure_column($pdo, 'accounts', 'trial_started_at', 'TEXT');
    ensure_column($pdo, 'accounts', 'last_login_at', 'TEXT');
    ensure_column($pdo, 'accounts', 'password_changed_at', 'TEXT');
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts(
        id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, ip TEXT NOT NULL, at INTEGER NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_login_attempts_email_at ON login_attempts(email, at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_login_attempts_ip_at ON login_attempts(ip, at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_log(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER, action TEXT NOT NULL, detail TEXT, at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_audit_account_at ON audit_log(account_id, at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS password_resets(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL UNIQUE, expires_at INTEGER NOT NULL,
        used_at INTEGER, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_password_resets_account ON password_resets(account_id, expires_at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_outbox(
        id INTEGER PRIMARY KEY AUTOINCREMENT, recipient TEXT NOT NULL, subject TEXT NOT NULL,
        body TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0,
        last_error TEXT, available_at INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL, sent_at TEXT)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_email_outbox_status ON email_outbox(status, available_at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS payment_orders(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL,
        reference TEXT NOT NULL UNIQUE, plan TEXT NOT NULL, amount INTEGER NOT NULL,
        months INTEGER NOT NULL DEFAULT 1, provider TEXT NOT NULL DEFAULT 'manual',
        provider_reference TEXT, checkout_url TEXT, status TEXT NOT NULL DEFAULT 'pending',
        paid_at TEXT, expires_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_payment_orders_account ON payment_orders(account_id, created_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_payment_orders_status ON payment_orders(status, created_at)");
    ensure_column($pdo, 'payment_orders', 'qr_file', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'qr_mime', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'qr_issued_at', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'qr_expires_at', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'proof_file', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'proof_mime', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'proof_uploaded_at', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'review_note', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'reviewed_by', 'INTEGER');
    ensure_column($pdo, 'payment_orders', 'reviewed_at', 'TEXT');
    $pdo->exec("UPDATE payment_orders SET status='expired', updated_at=datetime('now') WHERE status IN ('pending','awaiting_verification') AND id NOT IN (SELECT MAX(id) FROM payment_orders WHERE status IN ('pending','awaiting_verification') GROUP BY account_id, plan, months)");
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_payment_one_pending ON payment_orders(account_id, plan, months) WHERE status IN ('pending','awaiting_verification')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS payment_events(
        id INTEGER PRIMARY KEY AUTOINCREMENT, provider TEXT NOT NULL,
        event_key TEXT NOT NULL UNIQUE, reference TEXT, payload_hash TEXT NOT NULL,
        status TEXT NOT NULL, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS remote_requests(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL,
        router_name TEXT NOT NULL, routeros_version TEXT, status TEXT NOT NULL DEFAULT 'pending',
        endpoint TEXT, assigned_address TEXT, public_key TEXT, script TEXT,
        note TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, activated_at TEXT)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_remote_requests_account ON remote_requests(account_id, status)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS subscription_events(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL,
        kind TEXT NOT NULL, days INTEGER, until_date TEXT, note TEXT,
        actor_id INTEGER, at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_subscription_events_account ON subscription_events(account_id, id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations(
        version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)");
    $pdo->prepare("INSERT OR IGNORE INTO schema_migrations(version, applied_at) VALUES(?,?)")
        ->execute(['2026.12.21.1', date('c')]);

    $adminEmail = strtolower(envv('MIKHMON_ADMIN_EMAIL'));
    $adminPass = envv('MIKHMON_ADMIN_PASSWORD');
    if ($adminEmail !== '' && $adminPass !== '') {
        if (strlen($adminPass) < 14 && app_env() === 'production') {
            throw new RuntimeException('MIKHMON_ADMIN_PASSWORD production minimal 14 karakter.');
        }
        $st = $pdo->prepare("SELECT id FROM accounts WHERE email=?");
        $st->execute([$adminEmail]);
        if (!$st->fetch()) {
            $pdo->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at,email_verified_at,status) VALUES(?,?,?,?,?,?,?,?,?,?)")
                ->execute(['Admin Vandiza', 'Vandiza Tech', $adminEmail, password_hash($adminPass, PASSWORD_DEFAULT),
                    'admin', 'admin', '2999-12-31', date('c'), date('c'), 'active']);
        }
    }
    return $pdo;
}
function tenant_db(int $tenantId): PDO {
    if ($tenantId <= 0) throw new InvalidArgumentException('Tenant tidak valid.');
    $path = storage_dir() . '/tenants/tenant_' . $tenantId . '.sqlite';
    $pdo = sqlite_connect($path);
    $pdo->exec("CREATE TABLE IF NOT EXISTS routers(
        id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, host TEXT NOT NULL,
        api_port INTEGER NOT NULL DEFAULT 8728, username TEXT NOT NULL, pass_enc TEXT NOT NULL,
        mode TEXT NOT NULL DEFAULT 'simulasi', last_status TEXT, created_at TEXT NOT NULL)");
    ensure_column($pdo, 'routers', 'routeros_version', 'TEXT');
    ensure_column($pdo, 'routers', 'identity', 'TEXT');
    ensure_column($pdo, 'routers', 'last_seen_at', 'TEXT');
    ensure_column($pdo, 'routers', 'tls_verify', 'INTEGER NOT NULL DEFAULT 1');
    ensure_column($pdo, 'routers', 'hotspot_name', "TEXT NOT NULL DEFAULT 'hotspot'");
    ensure_column($pdo, 'routers', 'dns_name', "TEXT NOT NULL DEFAULT 'hotspot.local'");
    ensure_column($pdo, 'routers', 'auto_refresh', 'INTEGER NOT NULL DEFAULT 30');
    $pdo->exec("CREATE TABLE IF NOT EXISTS profiles(
        id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, rate_limit TEXT NOT NULL,
        validity TEXT NOT NULL, price INTEGER NOT NULL DEFAULT 0, shared_users INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL)");
    ensure_column($pdo, 'profiles', 'validity_minutes', 'INTEGER NOT NULL DEFAULT 1440');
    ensure_column($pdo, 'profiles', 'sync_status', "TEXT NOT NULL DEFAULT 'pending'");
    ensure_column($pdo, 'profiles', 'sync_error', 'TEXT');
    ensure_column($pdo, 'profiles', 'synced_at', 'TEXT');
    ensure_column($pdo, 'profiles', 'selling_price', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column($pdo, 'profiles', 'expired_mode', "TEXT NOT NULL DEFAULT 'remove_record'");
    ensure_column($pdo, 'profiles', 'burst_limit', "TEXT NOT NULL DEFAULT ''");
    ensure_column($pdo, 'profiles', 'burst_threshold', "TEXT NOT NULL DEFAULT ''");
    ensure_column($pdo, 'profiles', 'burst_time', "TEXT NOT NULL DEFAULT ''");
    ensure_column($pdo, 'profiles', 'quota_bytes', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column($pdo, 'profiles', 'quota_minutes', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column($pdo, 'profiles', 'lock_server', "TEXT NOT NULL DEFAULT ''");
    ensure_column($pdo, 'profiles', 'address_pool', "TEXT NOT NULL DEFAULT ''");
    ensure_column($pdo, 'profiles', 'mac_cookie_timeout', "TEXT NOT NULL DEFAULT ''");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hotspot_users(
        id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE, password TEXT NOT NULL,
        profile TEXT NOT NULL, comment TEXT, created_at TEXT NOT NULL)");
    ensure_column($pdo, 'hotspot_users', 'sync_status', "TEXT NOT NULL DEFAULT 'pending'");
    ensure_column($pdo, 'hotspot_users', 'sync_error', 'TEXT');
    ensure_column($pdo, 'hotspot_users', 'synced_at', 'TEXT');
    ensure_column($pdo, 'hotspot_users', 'server', "TEXT NOT NULL DEFAULT 'all'");
    ensure_column($pdo, 'hotspot_users', 'disabled', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column($pdo, 'hotspot_users', 'limit_uptime_minutes', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column($pdo, 'hotspot_users', 'limit_bytes', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column($pdo, 'hotspot_users', 'mac_address', "TEXT NOT NULL DEFAULT ''");
    ensure_column($pdo, 'hotspot_users', 'batch', "TEXT NOT NULL DEFAULT ''");
    ensure_column($pdo, 'hotspot_users', 'price', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column($pdo, 'hotspot_users', 'first_login_at', 'TEXT');
    ensure_column($pdo, 'hotspot_users', 'expired_at', 'TEXT');
    $pdo->exec("CREATE TABLE IF NOT EXISTS vouchers(
        id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, username TEXT NOT NULL,
        password TEXT NOT NULL, profile TEXT NOT NULL, price INTEGER NOT NULL, validity TEXT NOT NULL,
        batch TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'baru', created_at TEXT NOT NULL, sold_at TEXT)");
    ensure_column($pdo, 'vouchers', 'validity_minutes', 'INTEGER NOT NULL DEFAULT 1440');
    ensure_column($pdo, 'vouchers', 'sync_status', "TEXT NOT NULL DEFAULT 'pending'");
    ensure_column($pdo, 'vouchers', 'sync_error', 'TEXT');
    ensure_column($pdo, 'vouchers', 'synced_at', 'TEXT');
    ensure_column($pdo, 'vouchers', 'server', "TEXT NOT NULL DEFAULT 'all'");
    ensure_column($pdo, 'vouchers', 'comment', "TEXT NOT NULL DEFAULT ''");
    ensure_column($pdo, 'vouchers', 'selling_price', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column($pdo, 'vouchers', 'disabled', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column($pdo, 'vouchers', 'first_login_at', 'TEXT');
    ensure_column($pdo, 'vouchers', 'expired_at', 'TEXT');
    ensure_column($pdo, 'vouchers', 'used_at', 'TEXT');
    ensure_column($pdo, 'vouchers', 'limit_bytes', 'INTEGER NOT NULL DEFAULT 0');
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_vouchers_batch ON vouchers(batch, id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_vouchers_status_sold ON vouchers(status, sold_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_vouchers_sync ON vouchers(sync_status, id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_vouchers_profile_status ON vouchers(profile, status)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sync_jobs(
        id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, payload TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0,
        last_error TEXT, available_at INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL, updated_at TEXT NOT NULL, finished_at TEXT)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sync_jobs_status ON sync_jobs(status, available_at, id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS activity_log(
        id INTEGER PRIMARY KEY AUTOINCREMENT, action TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '',
        at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_activity_log_at ON activity_log(at DESC, id DESC)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sim_bindings(
        id INTEGER PRIMARY KEY AUTOINCREMENT, mac_address TEXT NOT NULL, address TEXT NOT NULL DEFAULT '',
        server TEXT NOT NULL DEFAULT 'all', type TEXT NOT NULL DEFAULT 'regular',
        comment TEXT NOT NULL DEFAULT '', disabled INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sim_sessions(
        id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE, address TEXT NOT NULL,
        mac_address TEXT NOT NULL, server TEXT NOT NULL DEFAULT 'hotspot', uptime_seconds INTEGER NOT NULL DEFAULT 0,
        bytes_in INTEGER NOT NULL DEFAULT 0, bytes_out INTEGER NOT NULL DEFAULT 0,
        login_at TEXT NOT NULL, disconnected_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS router_backups(
        id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, status TEXT NOT NULL,
        detail TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT NOT NULL)");
    return $pdo;
}
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function rupiah(int $n): string { return 'Rp' . number_format($n, 0, ',', '.'); }
function plan_price(string $plan): int { return $plan === 'plus' ? 15000 : 10000; }
function plan_label(string $plan): string { return $plan === 'plus' ? 'Plus Remote' : 'Standar'; }
function app_key(): string {
    $k = envv('MIKHMON_APP_KEY');
    if ($k === '') {
        if (app_env() === 'production') {
            throw new RuntimeException('MIKHMON_APP_KEY wajib diisi pada production.');
        }
        $f = storage_dir() . '/app_key.txt';
        if (!file_exists($f)) {
            file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);
            @chmod($f, 0600);
        }
        $k = trim((string)file_get_contents($f));
    }
    if (strlen($k) < 32 && app_env() === 'production') {
        throw new RuntimeException('MIKHMON_APP_KEY production minimal 32 karakter.');
    }
    return hash('sha256', $k, true);
}
function encrypt_secret(string $plain): string {
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('Enkripsi secret gagal.');
    return 'gcm:' . base64_encode($iv . $tag . $ct);
}
function decrypt_secret(string $enc): string {
    if (str_starts_with($enc, 'gcm:')) {
        $raw = base64_decode(substr($enc, 4), true);
        if ($raw === false || strlen($raw) < 29) return '';
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16));
        return $pt === false ? '' : $pt;
    }
    $raw = base64_decode($enc, true);
    if ($raw === false || strlen($raw) < 17) return '';
    $pt = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', app_key(), OPENSSL_RAW_DATA, substr($raw, 0, 16));
    return $pt === false ? '' : $pt;
}
function resolve_public_ips(string $host): array {
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) $ips = [$host];
    else {
        $records = dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
        foreach ($records as $r) {
            if (!empty($r['ip'])) $ips[] = $r['ip'];
            if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
        }
        if (!$ips) {
            $ip = gethostbyname($host);
            if ($ip !== $host) $ips = [$ip];
        }
    }
    $ips = array_values(array_unique($ips));
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return [];
    }
    return $ips;
}
function host_is_public(string $host): bool { return resolve_public_ips($host) !== []; }
function audit(?int $accountId, string $action, string $detail = ''): void {
    try {
        central_db()->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
            ->execute([$accountId, $action, mb_substr($detail, 0, 500), date('c')]);
    } catch (Throwable $ex) { error_log('audit gagal: ' . $ex->getMessage()); }
}
function setting_get(PDO $db, string $k, string $d = ''): string {
    $st = $db->prepare("SELECT v FROM settings WHERE k=?"); $st->execute([$k]);
    $r = $st->fetch(); return $r ? (string)$r['v'] : $d;
}
function setting_set(PDO $db, string $k, string $v): void {
    $db->prepare("INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v")->execute([$k, $v]);
}
function voucher_code(int $len = 8): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $s = '';
    for ($i = 0; $i < $len; $i++) $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    return $s;
}
function validity_label(int $minutes): string {
    if ($minutes % 10080 === 0) return intdiv($minutes, 10080) . ' minggu';
    if ($minutes % 1440 === 0) return intdiv($minutes, 1440) . ' hari';
    if ($minutes % 60 === 0) return intdiv($minutes, 60) . ' jam';
    return $minutes . ' menit';
}
function routeros_duration(int $minutes): string {
    $days = intdiv($minutes, 1440);
    $hours = intdiv($minutes % 1440, 60);
    $mins = $minutes % 60;
    return sprintf('%dd %02d:%02d:00', $days, $hours, $mins);
}
function queue_email(string $recipient, string $subject, string $body): void {
    central_db()->prepare("INSERT INTO email_outbox(recipient,subject,body,status,available_at,created_at) VALUES(?,?,?,'pending',?,?)")
        ->execute([$recipient, $subject, $body, time(), date('c')]);
}
function public_base_url(): string {
    $configured = rtrim(envv('MIKHMON_BASE_URL'), '/');
    if ($configured !== '') return $configured;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' && envv('MIKHMON_TRUST_PROXY') === '1');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
}
