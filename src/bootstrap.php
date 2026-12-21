<?php
declare(strict_types=1);

function envv(string $k, string $d = ''): string {
    $v = getenv($k);
    return $v === false || $v === '' ? $d : $v;
}
function storage_dir(): string {
    $d = envv('MIKHMON_STORAGE', dirname(__DIR__) . '/storage');
    if (!is_dir($d . '/tenants')) mkdir($d . '/tenants', 0775, true);
    return $d;
}
function central_db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . storage_dir() . '/central.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec("CREATE TABLE IF NOT EXISTS accounts(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL, business TEXT NOT NULL, email TEXT NOT NULL UNIQUE,
        pass_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'tenant',
        plan TEXT NOT NULL DEFAULT 'standar', sub_until TEXT NOT NULL,
        created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts(
        id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, ip TEXT NOT NULL, at INTEGER NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_log(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER, action TEXT NOT NULL, detail TEXT, at TEXT NOT NULL)");
    // Admin awal dari environment, hanya dibuat sekali bila belum ada.
    $adminEmail = envv('MIKHMON_ADMIN_EMAIL');
    $adminPass = envv('MIKHMON_ADMIN_PASSWORD');
    if ($adminEmail !== '' && $adminPass !== '') {
        $st = $pdo->prepare("SELECT id FROM accounts WHERE email=?");
        $st->execute([$adminEmail]);
        if (!$st->fetch()) {
            $pdo->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at) VALUES(?,?,?,?,?,?,?,?)")
                ->execute(['Admin Vandiza', 'Vandiza Tech', $adminEmail, password_hash($adminPass, PASSWORD_DEFAULT),
                    'admin', 'admin', '2999-12-31', date('c')]);
        }
    }
    return $pdo;
}
function tenant_db(int $tenantId): PDO {
    $path = storage_dir() . '/tenants/tenant_' . $tenantId . '.sqlite';
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec("CREATE TABLE IF NOT EXISTS routers(
        id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, host TEXT NOT NULL,
        api_port INTEGER NOT NULL DEFAULT 8728, username TEXT NOT NULL, pass_enc TEXT NOT NULL,
        mode TEXT NOT NULL DEFAULT 'simulasi', last_status TEXT, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS profiles(
        id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, rate_limit TEXT NOT NULL,
        validity TEXT NOT NULL, price INTEGER NOT NULL DEFAULT 0, shared_users INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hotspot_users(
        id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE, password TEXT NOT NULL,
        profile TEXT NOT NULL, comment TEXT, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS vouchers(
        id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, username TEXT NOT NULL,
        password TEXT NOT NULL, profile TEXT NOT NULL, price INTEGER NOT NULL, validity TEXT NOT NULL,
        batch TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'baru', created_at TEXT NOT NULL, sold_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT NOT NULL)");
    return $pdo;
}
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function rupiah(int $n): string { return 'Rp' . number_format($n, 0, ',', '.'); }
function app_key(): string {
    $k = envv('MIKHMON_APP_KEY');
    if ($k === '') {
        $f = storage_dir() . '/app_key.txt';
        if (!file_exists($f)) file_put_contents($f, bin2hex(random_bytes(32)));
        $k = trim((string)file_get_contents($f));
    }
    return hash('sha256', $k, true);
}
function encrypt_secret(string $plain): string {
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, $iv, $tag);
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
function host_is_public(string $host): bool {
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) $ips = [$host];
    else {
        $records = dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
        foreach ($records as $r) { if (!empty($r['ip'])) $ips[] = $r['ip']; if (!empty($r['ipv6'])) $ips[] = $r['ipv6']; }
        if (!$ips) { $ip = gethostbyname($host); if ($ip !== $host) $ips = [$ip]; }
    }
    if (!$ips) return false;
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    }
    return true;
}
function audit(?int $accountId, string $action, string $detail = ''): void {
    try {
        central_db()->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
            ->execute([$accountId, $action, $detail, date('c')]);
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
