<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
require dirname(__DIR__) . '/src/mailer.php';
require dirname(__DIR__) . '/src/payments.php';
require dirname(__DIR__) . '/src/sync.php';
require dirname(__DIR__) . '/src/vpn.php';
if (file_exists(dirname(__DIR__) . '/src/qrcode.php')) require dirname(__DIR__) . '/src/qrcode.php';
require dirname(__DIR__) . '/src/operator.php';
require dirname(__DIR__) . '/src/admin_customers.php';
require dirname(__DIR__) . '/src/public_pages.php';
if (file_exists(dirname(__DIR__) . '/src/voucher_themes.php')) require dirname(__DIR__) . '/src/voucher_themes.php';
if (file_exists(dirname(__DIR__) . '/src/hotspot_themes.php')) require dirname(__DIR__) . '/src/hotspot_themes.php';

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' && envv('MIKHMON_TRUST_PROXY') === '1');
session_name('mikhmon_sesi');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $isHttps]);
session_start();
if ((!empty($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > 43200) || (!empty($_SESSION['created_at']) && time() - (int)$_SESSION['created_at'] > 604800)) { $_SESSION = []; session_destroy(); session_start(); }
if (empty($_SESSION['created_at'])) $_SESSION['created_at'] = time();
$_SESSION['last_seen'] = time();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
if ($isHttps) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function csrf(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf()) . '">'; }
function check_csrf(): void {
    if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Permintaan ditolak. Muat ulang halaman lalu coba lagi.'); }
}
function flash(string $msg, string $kind = 'ok'): void { $_SESSION['flash'] = [$msg, $kind]; }
function redirect(string $to): never { header('Location: ' . $to); exit; }
function account(): ?array {
    if (empty($_SESSION['account_id'])) return null;
    $st = central_db()->prepare("SELECT * FROM accounts WHERE id=?");
    $st->execute([(int)$_SESSION['account_id']]);
    $row = $st->fetch() ?: null;
    if ($row && $row['role'] === 'tenant' && ($row['status'] ?? 'active') !== 'active') return null;
    return $row;
}
function subscription_active(array $acc): bool {
    return $acc['role'] === 'admin' || strtotime($acc['sub_until']) >= strtotime(date('Y-m-d'));
}
function nav_icon(string $href): string {
    $paths = [
        '/app' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        '/app/active' => '<circle cx="12" cy="8" r="3"/><path d="M5 20c1.5-3 4-4.5 7-4.5S17.5 17 19 20"/>',
        '/app/host' => '<rect x="3" y="5" width="18" height="12" rx="2"/><path d="M8 21h8M12 17v4"/>',
        '/app/traffic' => '<path d="M4 19V9M10 19V5M16 19v-8M22 19H2"/>',
        '/app/user' => '<circle cx="9" cy="8" r="3"/><path d="M3 20c1-3.5 3.2-5 6-5s5 1.5 6 5M16 5.5a3 3 0 0 1 0 5.5M18 15.5c1.7.7 2.7 2.2 3 4.5"/>',
        '/app/profil' => '<rect x="4" y="4" width="16" height="16" rx="3"/><path d="M8 10h8M8 14h5"/>',
        '/app/voucher' => '<path d="M4 8a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4z"/><path d="M13 6v2M13 11v2M13 16v2"/>',
        '/app/batch' => '<path d="m12 3 9 5-9 5-9-5z"/><path d="m3 13 9 5 9-5"/>',
        '/app/tema-voucher' => '<circle cx="12" cy="12" r="9"/><circle cx="8.5" cy="10" r="1"/><circle cx="12" cy="7.5" r="1"/><circle cx="15.5" cy="10" r="1"/><path d="M12 21c4 0 3-3 6-3"/>',
        '/app/tema-login' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M7 6.5h.01M10 6.5h.01"/>',
        '/app/laporan' => '<path d="M6 3h9l4 4v14H6z"/><path d="M15 3v5h5M9 16v-4M12 16V9M15 16v-6"/>',
        '/app/log-hotspot' => '<path d="M5 4h14v16H5z"/><path d="M8 8h8M8 12h8M8 16h5"/>',
        '/app/log-aktivitas' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        '/app/router' => '<rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 17h.01M11 17h.01M7 10a7 7 0 0 1 10 0M9.5 12.5a3.5 3.5 0 0 1 5 0"/>',
        '/app/remote' => '<path d="M12 3l7 3v5c0 5-3 8-7 10-4-2-7-5-7-10V6z"/><path d="m9 12 2 2 4-4"/>',
        '/app/dhcp' => '<rect x="4" y="4" width="16" height="6" rx="2"/><rect x="4" y="14" width="16" height="6" rx="2"/><path d="M8 7h.01M8 17h.01"/>',
        '/app/ip-binding' => '<path d="M10 14a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1.5 1.5"/><path d="M14 10a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7L12.5 18.5"/>',
        '/app/backup-router' => '<path d="M12 3v12M7 10l5 5 5-5"/><path d="M4 19h16"/>',
        '/app/langganan' => '<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/>',
        '/app/akun' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>',
        '/app/bantuan' => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 3.4 2.3c-.8.3-.9 1-.9 1.7M12 17h.01"/>',
        '/app/lainnya' => '<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>',
    ];
    return '<svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($paths[$href] ?? $paths['/app/lainnya']) . '</svg>';
}
function layout(string $title, string $body, ?array $acc = null, string $active = ''): void {
    $flash = '';
    if (!empty($_SESSION['flash'])) {
        [$m, $k] = $_SESSION['flash']; unset($_SESSION['flash']);
        $flash = '<div class="alert ' . e($k) . '">' . e($m) . '</div>';
    }
    $nav = '';
    if ($acc && $acc['role'] === 'tenant') {
        $groups = [
            'Operasional' => ['/app' => 'Dashboard', '/app/active' => 'Hotspot Active',
                '/app/host' => 'Host', '/app/traffic' => 'Traffic'],
            'Hotspot' => ['/app/user' => 'User Hotspot', '/app/profil' => 'Profil User',
                '/app/voucher' => 'Generate Voucher', '/app/batch' => 'Batch Voucher',
                '/app/tema-voucher' => 'Tema Voucher', '/app/tema-login' => 'Tema Login Hotspot'],
            'Laporan' => ['/app/laporan' => 'Laporan Penjualan', '/app/log-hotspot' => 'Log Hotspot',
                '/app/log-aktivitas' => 'Log Aktivitas'],
            'Router' => ['/app/router' => 'Router Saya', '/app/remote' => 'VPN Remote',
                '/app/dhcp' => 'DHCP Leases', '/app/ip-binding' => 'IP Binding',
                '/app/backup-router' => 'Backup Router'],
            'Akun' => ['/app/langganan' => 'Langganan', '/app/akun' => 'Akun', '/app/bantuan' => 'Bantuan'],
        ];
        $nav = '<aside class="side" aria-label="Menu operator">';
        foreach ($groups as $group => $items) {
            $nav .= '<div class="side-group">' . e($group) . '</div>';
            foreach ($items as $href => $label) {
                $isActive = $active === $href
                    || ($href === '/app/batch' && $active === '/app/voucher/cetak')
                    || ($href === '/app/voucher' && $active === '/app/generate');
                $nav .= '<a href="' . $href . '"' . ($isActive ? ' class="active" aria-current="page"' : '') . '>'
                    . nav_icon($href) . '<span>' . e($label) . '</span></a>';
            }
        }
        $bottom = [
            '/app' => 'Dashboard', '/app/active' => 'Active', '/app/voucher' => 'Voucher',
            '/app/laporan' => 'Laporan', '/app/lainnya' => 'Lainnya',
        ];
        $nav .= '</aside><nav class="bottom-nav" aria-label="Menu utama">';
        foreach ($bottom as $href => $label) {
            $isActive = $active === $href
                || ($href === '/app/voucher' && in_array($active, ['/app/batch', '/app/voucher/cetak'], true));
            $nav .= '<a href="' . $href . '"' . ($isActive ? ' class="active" aria-current="page"' : '') . '>'
                . nav_icon($href) . '<span>' . e($label) . '</span></a>';
        }
        $nav .= '</nav>';
    }
    $authLinks = $acc
        ? '<span class="account-chip" title="' . e($acc['business']) . '">' . e($acc['business']) . '</span>'
            . '<form method="post" action="/keluar" class="logout-form">' . csrf_field() . '<button class="btn ghost small">Keluar</button></form>'
        : '<a class="top-link" href="/masuk">Masuk</a> <a class="btn small" href="/daftar">Daftar</a>';
    $main = $nav ? '<div class="layout">' . $nav . '<main class="main">' . $flash . $body . '</main></div>'
                 : '<main class="wrap">' . $flash . $body . '</main>';
    $footer = $nav ? '' : '<footer class="site-footer"><div class="wrap footer-inner">'
        . '<span>Mikhmon oleh Vandiza Tech. Bantuan dan verifikasi pembayaran pukul 08.00 sampai 21.00 WIB.</span>'
        . '<nav aria-label="Halaman publik"><a href="/panduan">Panduan</a> <a href="/syarat-layanan">Syarat layanan</a> '
        . '<a href="/privasi">Privasi</a> <a href="/refund">Pengembalian dana</a> <a href="/kontak">Kontak</a></nav>'
        . '</div></footer>';
    echo '<!doctype html><html lang="id"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . ' | Mikhmon</title>'
        . '<link rel="stylesheet" href="/assets/app.css?v=' . e(app_version()) . '">'
        . '<script src="/assets/app.js?v=' . e(app_version()) . '"></script></head><body>'
        . '<header class="topbar"><a class="brand" href="/"><span class="brand-mark" aria-hidden="true">M</span>'
        . '<span class="brand-text">MIKHMON<small>Online untuk operator hotspot</small></span></a>'
        . '<div class="spacer"></div>' . $authLinks . '</header>'
        . $main . $footer . '</body></html>';
}
function require_login(): array {
    $acc = account();
    if (!$acc) redirect('/masuk');
    return $acc;
}
function require_tenant(bool $allowExpired = false): array {
    $acc = require_login();
    if ($acc['role'] === 'admin') redirect('/admin');
    if (!$allowExpired && !subscription_active($acc)) redirect('/app/langganan');
    return $acc;
}
function brand_for(array $acc, PDO $db): array {
    return ['name' => setting_get($db, 'brand_name', $acc['business']),
        'phone' => setting_get($db, 'brand_phone', ''),
        'tagline' => setting_get($db, 'brand_tagline', 'Internet hotspot untuk semua')];
}

try {

if ($path === '/healthz' && $method === 'GET') {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'version' => app_version()]);
    exit;
}
if ($path === '/readyz' && $method === 'GET') {
    try {
        central_db()->query('SELECT 1');
        if (!is_writable(storage_dir())) throw new RuntimeException('Storage tidak bisa ditulis.');
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'version' => app_version(), 'database' => 'ok', 'storage' => 'ok']);
    } catch (Throwable $ex) {
        http_response_code(503);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false]);
    }
    exit;
}

// ---------- Halaman publik ----------
if ($path === '/' && in_array($method, ['GET','HEAD'], true)) {
    $body = '<section class="hero"><h1>Kelola voucher hotspot dari mana saja</h1>'
        . '<p>Mikhmon online untuk operator RT RW Net dan usaha hotspot. Setiap pelanggan punya akses dan data sendiri, '
        . 'tema voucher dan halaman login bisa dipilih, tampilan terang dan gelap tersedia.</p>'
        . '<p class="row"><a class="btn" href="/daftar">Coba gratis 7 hari</a> <a class="btn ghost" href="/panduan">Baca panduan mulai</a></p>'
        . '<p class="small muted">Masa coba mencakup satu router. Uji router nyata Anda selama masa coba sebelum membayar.</p></section>'
        . '<div class="grid">'
        . '<div class="card"><h2>Standar</h2><div class="price">Rp10.000<span class="small muted"> per bulan</span></div>'
        . '<p class="muted">Satu router, voucher dan user hotspot, laporan penjualan, tema voucher dan login hotspot, VPN router untuk API.</p></div>'
        . '<div class="card"><h2>Plus Remote</h2><div class="price">Rp15.000<span class="small muted"> per bulan</span></div>'
        . '<p class="muted">Semua fitur Standar, ditambah akses owner untuk membuka Winbox router Anda sendiri melalui VPN Remote.</p></div>'
        . '<div class="card"><h2>Pembayaran jelas</h2><p class="muted">Kode QRIS diterbitkan admin dan berlaku 20 menit. Wajib unggah bukti bayar, lalu masa aktif bertambah sesudah pembayaran terverifikasi.</p></div>'
        . '<div class="card"><h2>Bantuan pada jam layanan</h2><p class="muted">Verifikasi pembayaran dan bantuan tersedia pukul 08.00 sampai 21.00 WIB melalui support@vandiza.com.</p></div>'
        . '</div>'
        . '<div class="card"><h2>Data terpisah per pelanggan</h2><p class="muted">Data tiap pelanggan disimpan pada database tersendiri. '
        . 'Pelanggan lain tidak bisa melihat router, voucher, dan laporan Anda. Hasil koneksi router bergantung pada konfigurasi jaringan Anda, jadi masa coba memang untuk membuktikannya di tempat Anda.</p>'
        . '<p class="row"><a href="/syarat-layanan">Syarat layanan</a> <a href="/privasi">Privasi</a> <a href="/refund">Pengembalian dana</a> <a href="/kontak">Kontak</a></p></div>';
    layout('Mikhmon Online', $body, account());
    exit;
}

if (in_array($method, ['GET','HEAD'], true) && ($publicPage = public_page($path)) !== null) {
    layout($publicPage[0], $publicPage[1], account());
    exit;
}

if ($path === '/daftar') {
    if ($method === 'POST') {
        check_csrf();
        $ipKey = 'daftar:' . ($_SERVER['REMOTE_ADDR'] ?? '');
        $stR = central_db()->prepare("SELECT COUNT(*) c FROM login_attempts WHERE email=? AND at>?");
        $stR->execute([$ipKey, time() - 3600]);
        if ((int)$stR->fetch()['c'] >= 5) { flash('Pendaftaran dari alamat ini sedang dibatasi. Coba lagi nanti.', 'err'); redirect('/daftar'); }
        central_db()->prepare("INSERT INTO login_attempts(email,ip,at) VALUES(?,?,?)")->execute([$ipKey, $_SERVER['REMOTE_ADDR'] ?? '', time()]);
        $name = trim((string)($_POST['name'] ?? ''));
        $business = trim((string)($_POST['business'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');
        $plan = ($_POST['plan'] ?? 'standar') === 'plus' ? 'plus' : 'standar';
        if (mb_strlen($name) < 2 || mb_strlen($business) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($pass) < 8) {
            flash('Periksa kembali isian. Kata sandi minimal 8 karakter.', 'err'); redirect('/daftar');
        }
        $db = central_db();
        $st = $db->prepare("SELECT id FROM accounts WHERE email=?"); $st->execute([$email]);
        if ($st->fetch()) { flash('Pendaftaran belum bisa diproses. Bila email ini sudah punya akun, silakan masuk atau reset kata sandi.', 'err'); redirect('/daftar'); }
        $db->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at,status,trial_started_at) VALUES(?,?,?,?,?,?,?,?,?,?)")
            ->execute([$name, $business, $email, password_hash($pass, PASSWORD_DEFAULT), 'tenant', $plan,
                date('Y-m-d', strtotime('+7 days')), date('c'), 'active', date('c')]);
        $id = (int)$db->lastInsertId();
        $tdb = tenant_db($id);
        setting_set($tdb, 'brand_name', $business);
        setting_set($tdb, 'voucher_theme', 'klasik-rapi');
        setting_set($tdb, 'hotspot_theme', 'terang-bersih');
        audit($id, 'daftar', $plan);
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        $_SESSION['created_at'] = time();
        $_SESSION['account_id'] = $id;
        flash('Selamat datang. Masa coba gratis 7 hari sudah aktif.');
        redirect('/app');
    }
    $body = '<div class="card form-narrow"><h1>Daftar Mikhmon Online</h1>'
        . '<p class="muted">Gratis 7 hari untuk satu router, tanpa kartu kredit. Setelah masa coba, Standar Rp10.000 per bulan dan Plus Remote Rp15.000 per bulan.</p>'
        . '<form method="post">' . csrf_field()
        . '<label>Nama Anda</label><input name="name" required maxlength="80" autocomplete="name">'
        . '<label>Nama usaha atau jaringan</label><input name="business" required maxlength="80">'
        . '<label>Email</label><input name="email" type="email" required autocomplete="email">'
        . '<label>Kata sandi</label><input name="password" type="password" required minlength="8" autocomplete="new-password">'
        . '<label>Paket</label><select name="plan"><option value="standar">Standar, Rp10.000 per bulan</option>'
        . '<option value="plus">Plus Remote, Rp15.000 per bulan</option></select>'
        . '<p><button class="btn" type="submit">Buat akun saya</button></p></form>'
        . '<p class="small muted">Dengan membuat akun, Anda menyetujui <a href="/syarat-layanan">syarat layanan</a> dan <a href="/privasi">kebijakan privasi</a> Mikhmon.</p>'
        . '<p class="small muted">Sudah punya akun? <a href="/masuk">Masuk di sini</a></p></div>';
    layout('Daftar', $body, account());
    exit;
}

if ($path === '/masuk') {
    if ($method === 'POST') {
        check_csrf();
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');
        $db = central_db();
        $since = time() - 900;
        $st = $db->prepare("SELECT COUNT(*) c FROM login_attempts WHERE email=? AND at>?");
        $st->execute([$email, $since]);
        $ipCount = (int)$st->fetch()['c'];
        $stIp = $db->prepare("SELECT COUNT(*) c FROM login_attempts WHERE ip=? AND at>?");
        $stIp->execute([$_SERVER['REMOTE_ADDR'] ?? '', $since]);
        if ($ipCount >= 5 || (int)$stIp->fetch()['c'] >= 20) {
            flash('Terlalu banyak percobaan masuk. Tunggu 15 menit lalu coba lagi.', 'err'); redirect('/masuk');
        }
        $st = $db->prepare("SELECT * FROM accounts WHERE email=?"); $st->execute([$email]);
        $acc = $st->fetch();
        $hash = $acc['pass_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        if (!$acc || !password_verify($pass, $hash) || ($acc['status'] ?? 'active') !== 'active') {
            $db->prepare("INSERT INTO login_attempts(email,ip,at) VALUES(?,?,?)")
                ->execute([$email, $_SERVER['REMOTE_ADDR'] ?? '', time()]);
            audit($acc['id'] ?? null, 'login_gagal', $email);
            flash('Email atau kata sandi salah.', 'err'); redirect('/masuk');
        }
        $db->prepare("DELETE FROM login_attempts WHERE email=?")->execute([$email]);
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        $_SESSION['created_at'] = time();
        $_SESSION['account_id'] = (int)$acc['id'];
        central_db()->prepare("UPDATE accounts SET last_login_at=? WHERE id=?")->execute([date('c'), (int)$acc['id']]);
        audit((int)$acc['id'], 'login');
        redirect($acc['role'] === 'admin' ? '/admin' : '/app');
    }
    $body = '<div class="card form-narrow"><h1>Masuk</h1>'
        . '<form method="post">' . csrf_field()
        . '<label>Email</label><input name="email" type="email" required autocomplete="email">'
        . '<label>Kata sandi</label><input name="password" type="password" required autocomplete="current-password">'
        . '<p><button class="btn" type="submit">Masuk</button></p></form>'
        . '<p class="small muted"><a href="/lupa-kata-sandi">Lupa kata sandi?</a></p>'
        . '<p class="small muted">Belum punya akun? <a href="/daftar">Daftar gratis 7 hari</a></p></div>';
    layout('Masuk', $body, account());
    exit;
}


if ($path === '/lupa-kata-sandi') {
    if ($method === 'POST') {
        check_csrf();
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $key = 'reset:' . $ip;
        $st = central_db()->prepare("SELECT COUNT(*) c FROM login_attempts WHERE email=? AND at>?");
        $st->execute([$key, time() - 3600]);
        if ((int)$st->fetch()['c'] < 5) {
            central_db()->prepare("INSERT INTO login_attempts(email,ip,at) VALUES(?,?,?)")->execute([$key, $ip, time()]);
            $st = central_db()->prepare("SELECT * FROM accounts WHERE email=? AND status='active'");
            $st->execute([$email]);
            $acc = $st->fetch();
            if ($acc) {
                central_db()->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
                    ->execute([time(), (int)$acc['id']]);
                $token = bin2hex(random_bytes(32));
                central_db()->prepare("INSERT INTO password_resets(account_id,token_hash,expires_at,created_at) VALUES(?,?,?,?)")
                    ->execute([(int)$acc['id'], hash('sha256', $token), time() + 1800, date('c')]);
                $link = public_base_url() . '/reset-kata-sandi?token=' . $token;
                queue_email($email, 'Reset kata sandi Mikhmon',
                    "Halo {$acc['name']},\n\nBuka tautan ini untuk membuat kata sandi baru. Tautan berlaku 30 menit dan hanya bisa dipakai sekali.\n\n$link\n\nBila Anda tidak meminta reset, abaikan email ini.\n\nVandiza Tech");
                audit((int)$acc['id'], 'password_reset_request');
            }
        }
        flash('Bila email terdaftar, tautan reset sudah dikirim. Periksa kotak masuk dan folder spam.');
        redirect('/lupa-kata-sandi');
    }
    $body = '<div class="card form-narrow"><h1>Lupa kata sandi</h1>'
        . '<p class="muted">Masukkan email akun. Bila terdaftar, kami kirim tautan reset yang berlaku 30 menit.</p>'
        . '<form method="post">' . csrf_field()
        . '<label>Email</label><input name="email" type="email" required autocomplete="email">'
        . '<p><button class="btn" type="submit">Kirim tautan reset</button></p></form>'
        . '<p class="small muted"><a href="/masuk">Kembali masuk</a></p></div>';
    layout('Lupa kata sandi', $body, account());
    exit;
}

if ($path === '/reset-kata-sandi') {
    header('Referrer-Policy: no-referrer');
    $token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
    if ($method === 'POST') {
        check_csrf();
        $pass = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['password_confirm'] ?? '');
        if (mb_strlen($pass) < 10 || $pass !== $confirm) {
            flash('Kata sandi baru minimal 10 karakter dan harus sama pada kedua kolom.', 'err');
            redirect('/reset-kata-sandi?token=' . urlencode($token));
        }
        $db = central_db();
        $db->beginTransaction();
        $st = $db->prepare("SELECT * FROM password_resets WHERE token_hash=? AND used_at IS NULL AND expires_at>?");
        $st->execute([hash('sha256', $token), time()]);
        $reset = $st->fetch();
        if (!$reset) {
            $db->rollBack();
            flash('Tautan reset tidak berlaku atau sudah dipakai. Minta tautan baru.', 'err');
            redirect('/lupa-kata-sandi');
        }
        $db->prepare("UPDATE accounts SET pass_hash=?, password_changed_at=? WHERE id=?")
            ->execute([password_hash($pass, PASSWORD_DEFAULT), date('c'), (int)$reset['account_id']]);
        $db->prepare("UPDATE password_resets SET used_at=? WHERE id=?")->execute([time(), (int)$reset['id']]);
        $db->commit();
        audit((int)$reset['account_id'], 'password_reset_done');
        $_SESSION = [];
        session_regenerate_id(true);
        flash('Kata sandi sudah diganti. Silakan masuk dengan kata sandi baru.');
        redirect('/masuk');
    }
    $body = '<div class="card form-narrow"><h1>Buat kata sandi baru</h1>'
        . '<form method="post">' . csrf_field()
        . '<input type="hidden" name="token" value="' . e($token) . '">'
        . '<label>Kata sandi baru</label><input name="password" type="password" required minlength="10" autocomplete="new-password">'
        . '<label>Ulangi kata sandi baru</label><input name="password_confirm" type="password" required minlength="10" autocomplete="new-password">'
        . '<p><button class="btn" type="submit">Simpan kata sandi baru</button></p></form></div>';
    layout('Reset kata sandi', $body, account());
    exit;
}

if (($path === '/webhook/tripay' || $path === '/webhook/duitku') && $method === 'POST') {
    $raw = file_get_contents('php://input') ?: '';
    header('Content-Type: application/json');
    if ($path === '/webhook/tripay') {
        $privateKey = envv('MIKHMON_TRIPAY_PRIVATE_KEY');
        $signature = $_SERVER['HTTP_X_CALLBACK_SIGNATURE'] ?? '';
        $expected = hash_hmac('sha256', $raw, $privateKey);
        if ($privateKey === '' || !hash_equals($expected, (string)$signature)) {
            http_response_code(403); echo json_encode(['success' => false]); exit;
        }
        $data = json_decode($raw, true) ?: [];
        $reference = (string)($data['merchant_ref'] ?? '');
        $status = strtoupper((string)($data['status'] ?? ''));
        $amount = (int)($data['amount'] ?? 0);
        $order = payment_order_by_reference($reference);
        if (!$order || $amount !== (int)$order['amount']) {
            http_response_code(422); echo json_encode(['success' => false]); exit;
        }
        record_payment_event('tripay', 'tripay:' . ($data['reference'] ?? $reference) . ':' . $status, $reference, $raw, $status);
        if ($status === 'PAID') mark_payment_paid($reference, 'tripay', (string)($data['reference'] ?? ''));
        echo json_encode(['success' => true]); exit;
    }
    $merchantCode = envv('MIKHMON_DUITKU_MERCHANT_CODE');
    $apiKey = envv('MIKHMON_DUITKU_API_KEY');
    $data = $_POST;
    if (!$data) $data = json_decode($raw, true) ?: [];
    $reference = (string)($data['merchantOrderId'] ?? '');
    $amount = (int)($data['amount'] ?? 0);
    $resultCode = (string)($data['resultCode'] ?? '');
    $signature = (string)($data['signature'] ?? '');
    $expectedHmac = hash_hmac('sha256', $merchantCode . $amount . $reference, $apiKey);
    $expectedMd5 = md5($merchantCode . $amount . $reference . $apiKey);
    if ($merchantCode === '' || $apiKey === '' || (!hash_equals($expectedHmac, $signature) && !hash_equals($expectedMd5, $signature))) {
        http_response_code(403); echo json_encode(['success' => false]); exit;
    }
    $order = payment_order_by_reference($reference);
    if (!$order || $amount !== (int)$order['amount']) {
        http_response_code(422); echo json_encode(['success' => false]); exit;
    }
    record_payment_event('duitku', 'duitku:' . ($data['reference'] ?? $reference) . ':' . $resultCode, $reference, $raw !== '' ? $raw : json_encode($data), $resultCode);
    if ($resultCode === '00') mark_payment_paid($reference, 'duitku', (string)($data['reference'] ?? ''));
    echo json_encode(['success' => true]); exit;
}

if ($path === '/keluar') {
    if ($method !== 'POST') { http_response_code(405); exit('Gunakan tombol Keluar.'); }
    check_csrf();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    redirect('/');
}

if (($path === '/admin/payment-file' || $path === '/app/langganan/file') && $method === 'GET') {
    $acc = require_login();
    $reference = (string)($_GET['reference'] ?? '');
    $kind = (string)($_GET['kind'] ?? '');
    $order = payment_order_by_reference($reference);
    $allowed = $order && ($acc['role'] === 'admin' || (int)$order['account_id'] === (int)$acc['id']);
    if (!$allowed || !in_array($kind, ['qr','proof'], true)) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
    $file = $kind === 'qr' ? ($order['qr_file'] ?? '') : ($order['proof_file'] ?? '');
    $mime = $kind === 'qr' ? ($order['qr_mime'] ?? '') : ($order['proof_mime'] ?? '');
    $full = payment_file_dir($kind) . '/' . basename((string)$file);
    if (!$file || !is_file($full)) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
    header('Content-Type: ' . ($mime ?: 'application/octet-stream'));
    header('Content-Disposition: inline; filename="pembayaran-' . preg_replace('/[^A-Za-z0-9-]/', '', $reference) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($full);
    exit;
}

// ---------- Panel admin Vandiza ----------
if ($path === '/admin' || $path === '/admin/pelanggan') {
    $acc = require_login();
    if ($acc['role'] !== 'admin') { http_response_code(403); exit('Halaman ini khusus admin Vandiza.'); }
    if ($method === 'POST') {
        check_csrf();
        $id = (int)($_POST['account_id'] ?? 0);
        $action = (string)($_POST['action'] ?? '');
        if (in_array($action, ['payment_qr','payment_approve','payment_reject'], true)) {
            $reference = (string)($_POST['reference'] ?? '');
            if ($action === 'payment_qr') $r = issue_manual_qris($reference, $_FILES['qr'] ?? [], (int)$acc['id']);
            elseif ($action === 'payment_approve') $r = approve_manual_qris($reference, (int)$acc['id']);
            else $r = reject_payment($reference, (int)$acc['id'], (string)($_POST['reason'] ?? ''));
            flash($r['message'], $r['ok'] ? 'ok' : 'err');
            try { vpn_reconcile_all(); } catch (Throwable $ex) { error_log('vpn reconcile: ' . $ex->getMessage()); }
            redirect('/admin');
        }
        if ($action === 'payment_paid') {
            $reference = (string)($_POST['reference'] ?? '');
            $r = mark_payment_paid($reference, 'manual', 'admin:' . (int)$acc['id']);
            flash($r['message'], $r['ok'] ? 'ok' : 'err');
            try { vpn_reconcile_all(); } catch (Throwable $ex) { error_log('vpn reconcile: ' . $ex->getMessage()); }
            redirect('/admin');
        }
        if ($action === 'vpn_god') {
            try {
                vpn_set_god_public_key((string)($_POST['god_public_key'] ?? ''));
                flash('Kunci publik god VPN aktif.');
            } catch (Throwable $ex) {
                flash('God VPN belum aktif: ' . $ex->getMessage(), 'err');
            }
            redirect('/admin');
        }
        if (in_array($action, ['vpn_freeze','vpn_unfreeze','vpn_revoke_router','vpn_revoke_owner'], true)) {
            $st = central_db()->prepare("SELECT * FROM accounts WHERE id=? AND role='tenant'");
            $st->execute([$id]);
            $target = $st->fetch();
            if ($target) {
                try {
                    if ($action === 'vpn_freeze') vpn_set_allocation_status($target, 'frozen', 'admin');
                    elseif ($action === 'vpn_unfreeze') vpn_set_allocation_status($target, 'active', 'admin');
                    elseif ($action === 'vpn_revoke_router') vpn_revoke($target, 'router');
                    else vpn_revoke($target, 'owner');
                    flash('VPN pelanggan diperbarui dan agent mengonfirmasi.');
                } catch (Throwable $ex) {
                    flash('VPN belum terkonfirmasi agent: ' . $ex->getMessage(), 'err');
                }
            }
            redirect('/admin');
        }
        $back = (($_POST['back'] ?? '') === 'detail' && $id > 0) ? '/admin/pelanggan?id=' . $id : '/admin';
        $r = null;
        if ($action === 'perpanjang') {
            $r = admin_extend_customer($id, 30, 'Perpanjang 30 hari oleh admin.', (int)$acc['id']);
        } elseif ($action === 'perpanjang_bebas') {
            $r = admin_extend_customer($id, (int)($_POST['days'] ?? 0), (string)($_POST['note'] ?? ''), (int)$acc['id']);
        } elseif ($action === 'kedaluwarsa') {
            $r = admin_expire_customer($id, (int)$acc['id']);
        } elseif ($action === 'paket') {
            $r = admin_change_customer_plan($id, (string)($_POST['plan'] ?? 'standar'), (int)$acc['id']);
        } elseif ($action === 'suspend') {
            $r = admin_set_customer_suspend($id, true, (int)$acc['id']);
        } elseif ($action === 'aktifkan') {
            $r = admin_set_customer_suspend($id, false, (int)$acc['id']);
        } elseif ($action === 'kirim_reset') {
            $r = admin_send_customer_reset($id, (int)$acc['id']);
        }
        if ($r) {
            flash($r['message'], $r['ok'] ? 'ok' : 'err');
            try { vpn_reconcile_all(); } catch (Throwable $ex) { error_log('vpn reconcile: ' . $ex->getMessage()); }
        }
        redirect($back);
    }
    if ($path === '/admin/pelanggan') {
        $customer = customer_by_id((int)($_GET['id'] ?? 0));
        if (!$customer) { http_response_code(404); exit('Pelanggan tidak ditemukan.'); }
        layout('Detail Pelanggan', admin_customer_detail_section($customer), $acc);
        exit;
    }
    $payments = central_db()->query("SELECT p.*, a.business, a.email FROM payment_orders p JOIN accounts a ON a.id=p.account_id ORDER BY p.id DESC LIMIT 50")->fetchAll();
    $payRows = '';
    expire_payment_orders();
    $payments = central_db()->query("SELECT p.*, a.business, a.email FROM payment_orders p JOIN accounts a ON a.id=p.account_id ORDER BY CASE p.status WHEN 'awaiting_verification' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END, p.id DESC LIMIT 50")->fetchAll();
    foreach ($payments as $pay) {
        $actions = '';
        if (in_array($pay['status'], ['pending','awaiting_verification'], true)) {
            $actions .= '<form method="post" enctype="multipart/form-data">' . csrf_field()
                . '<input type="hidden" name="reference" value="' . e($pay['reference']) . '">'
                . '<label>QRIS dinamis ShopeePay Merchant</label><input type="file" name="qr" accept="image/jpeg,image/png,image/webp" required>'
                . '<button class="btn small" name="action" value="payment_qr">Kirim QR, aktif 20 menit</button></form>';
            if (!empty($pay['proof_file'])) {
                $actions .= '<p><a class="btn ghost small" target="_blank" href="/admin/payment-file?kind=proof&reference=' . e(urlencode($pay['reference'])) . '">Lihat bukti</a></p>'
                    . '<form method="post">' . csrf_field() . '<input type="hidden" name="reference" value="' . e($pay['reference']) . '">'
                    . '<button class="btn small" name="action" value="payment_approve">Sudah cocok, setujui</button></form>';
            }
            $actions .= '<form method="post">' . csrf_field() . '<input type="hidden" name="reference" value="' . e($pay['reference']) . '">'
                . '<input name="reason" placeholder="Alasan penolakan"><button class="btn ghost small" name="action" value="payment_reject">Tolak</button></form>';
        } else {
            $actions = e($pay['paid_at'] ?: ($pay['review_note'] ?? ''));
        }
        $payRows .= '<tr><td><strong>' . e($pay['reference']) . '</strong><br><span class="muted small">' . e($pay['business']) . ' · ' . e($pay['email']) . '</span></td>'
            . '<td>' . e(plan_label($pay['plan'])) . '<br>' . rupiah((int)$pay['amount']) . '</td>'
            . '<td>' . e(payment_provider_label($pay['provider'])) . '<br><span class="badge">' . e(payment_status_label($pay['status'])) . '</span>'
            . (!empty($pay['qr_expires_at']) ? '<br><span class="muted small">QR sampai ' . e(date('d M Y H:i', strtotime($pay['qr_expires_at']))) . ' WIB</span>' : '') . '</td>'
            . '<td>' . $actions . '</td></tr>';
    }
    if (!$payRows) $payRows = '<tr><td colspan="4" class="muted">Belum ada order pembayaran.</td></tr>';
    vpn_schema();
    $godPeer = vpn_peer(0, 'god');
    $agentState = central_db()->query('SELECT * FROM vpn_agent_state WHERE id=1')->fetch();
    $vpnRows = '';
    $vpnTenants = central_db()->query("SELECT a.*, acc.business, acc.email, acc.plan, acc.sub_until FROM vpn_allocations a JOIN accounts acc ON acc.id=a.account_id ORDER BY a.block_index")->fetchAll();
    foreach ($vpnTenants as $vpn) {
        $vpnRows .= '<tr><td><strong>' . e($vpn['business']) . '</strong><br><span class="muted small">' . e($vpn['email']) . ' · ' . e(plan_label($vpn['plan'])) . ' · sampai ' . e($vpn['sub_until']) . '</span></td>'
            . '<td><span class="badge">' . e($vpn['status']) . '</span><br><span class="small muted">Router ' . e($vpn['router_ip']) . ':' . (int)$vpn['api_port'] . '<br>Owner ' . e($vpn['owner_ip']) . '</span></td>'
            . '<td><form method="post" class="row">' . csrf_field() . '<input type="hidden" name="account_id" value="' . (int)$vpn['account_id'] . '">'
            . '<button class="btn small" name="action" value="vpn_freeze">Freeze</button>'
            . '<button class="btn ghost small" name="action" value="vpn_unfreeze">Unfreeze</button>'
            . '<button class="btn ghost small" name="action" value="vpn_revoke_owner">Cabut owner</button>'
            . '<button class="btn ghost small" name="action" value="vpn_revoke_router">Cabut router</button></form></td></tr>';
    }
    if (!$vpnRows) $vpnRows = '<tr><td colspan="3" class="muted">Belum ada VPN tenant.</td></tr>';
    $body = '<h1>Panel Admin Vandiza</h1><p class="muted">Kelola pelanggan, pembayaran, dan VPN tenant Mikhmon Online.</p>'
        . admin_customers_section($_GET)
        . '<div class="card"><h2>Order pembayaran</h2><table><tr><th>Referensi</th><th>Paket</th><th>Status</th><th>Aksi</th></tr>' . $payRows . '</table></div>'
        . '<div class="card"><h2>God VPN Vandiza</h2><p class="muted">God hanya Bagus, alamat 10.77.0.2, hanya Winbox dan API tiap router. Private key god tidak pernah masuk aplikasi. Status agent: ' . e($agentState['status'] ?? 'unknown') . ', versi terpasang ' . (int)($agentState['applied_version'] ?? 0) . '.</p>'
        . '<form method="post" class="row">' . csrf_field() . '<input name="god_public_key" placeholder="Kunci publik WireGuard god" value="' . e($godPeer['public_key'] ?? '') . '" style="min-width:320px"><button class="btn" name="action" value="vpn_god">Aktifkan god</button></form></div>'
        . '<div class="card"><h2>VPN tenant</h2><table><tr><th>Pelanggan</th><th>Status dan alamat</th><th>Aksi</th></tr>' . $vpnRows . '</table></div>';
    layout('Panel Admin', $body, $acc);
    exit;
}

// ---------- Area pelanggan ----------
if (str_starts_with($path, '/app')) {
    $allowExpired = in_array($path, ['/app/langganan', '/app/akun', '/app/remote', '/app/bantuan'], true);
    $acc = require_tenant($allowExpired);
    $db = tenant_db((int)$acc['id']);
    if (operator_route($path, $acc, $db)) exit;

    if ($path === '/app') {
        $routers = $db->query("SELECT * FROM routers ORDER BY id")->fetchAll();
        $users = (int)$db->query("SELECT COUNT(*) c FROM hotspot_users")->fetch()['c'];
        $vTotal = (int)$db->query("SELECT COUNT(*) c FROM vouchers")->fetch()['c'];
        $vSold = (int)$db->query("SELECT COUNT(*) c FROM vouchers WHERE status='terjual'")->fetch()['c'];
        $income = (int)$db->query("SELECT COALESCE(SUM(price),0) s FROM vouchers WHERE status='terjual'")->fetch()['s'];
        $routerRows = '';
        foreach ($routers as $r) {
            $routerRows .= '<tr><td><strong>' . e($r['name']) . '</strong></td><td>' . e($r['host']) . '</td>'
                . '<td><span class="badge">' . e($r['mode'] === 'simulasi' ? 'Simulasi' : ($r['mode'] === 'vpn' ? 'VPN Vandiza' : ($r['mode'] === 'nyata-ssl' ? 'Router nyata SSL' : 'Router nyata'))) . '</span></td>'
                . '<td>' . e($r['last_status'] ?: 'Belum diuji') . '</td></tr>';
        }
        if (!$routerRows) $routerRows = '<tr><td colspan="4" class="muted">Belum ada router. Tambahkan di menu Router.</td></tr>';
        $days = (int)floor((strtotime($acc['sub_until']) - strtotime(date('Y-m-d'))) / 86400);
        $body = '<h1>Dashboard</h1><p class="muted">Selamat datang, ' . e($acc['name']) . '. Langganan aktif sampai '
            . e($acc['sub_until']) . ' (' . $days . ' hari lagi).</p>'
            . '<div class="grid">'
            . '<div class="card stat"><div class="num">' . count($routers) . '</div><div class="lbl">Router terdaftar</div></div>'
            . '<div class="card stat"><div class="num">' . $users . '</div><div class="lbl">User hotspot</div></div>'
            . '<div class="card stat"><div class="num">' . $vSold . ' / ' . $vTotal . '</div><div class="lbl">Voucher terjual dari total</div></div>'
            . '<div class="card stat"><div class="num">' . rupiah($income) . '</div><div class="lbl">Pendapatan voucher tercatat</div></div>'
            . '</div>'
            . '<div class="card"><h2>Router saya</h2><table><tr><th>Nama</th><th>Alamat</th><th>Mode</th><th>Status terakhir</th></tr>' . $routerRows . '</table></div>'
            . '<div class="card"><h2>Langkah cepat</h2><p class="row"><a class="btn" href="/app/voucher">Buat voucher</a>'
            . '<a class="btn ghost" href="/app/tema-voucher">Pilih tema voucher</a>'
            . '<a class="btn ghost" href="/app/tema-login">Pilih tema login hotspot</a></p></div>';
        layout('Dashboard', $body, $acc, '/app');
        exit;
    }

    if ($path === '/app/router') {
        if ($method === 'POST') {
            check_csrf();
            $action = (string)($_POST['action'] ?? 'tambah');
            if ($action === 'tambah') {
                $name = trim((string)($_POST['name'] ?? ''));
                $host = trim((string)($_POST['host'] ?? ''));
                $port = max(1, min(65535, (int)($_POST['api_port'] ?? 8728)));
                $user = trim((string)($_POST['username'] ?? ''));
                $pass = (string)($_POST['password'] ?? '');
                $mode = in_array($_POST['mode'] ?? 'simulasi', ['nyata', 'nyata-ssl', 'vpn'], true) ? $_POST['mode'] : 'simulasi';
                if ($mode === 'vpn') {
                    $allocation = vpn_allocation((int)$acc['id']);
                    if (!$allocation || $allocation['status'] !== 'active') { flash('Buat VPN router dulu di menu VPN Remote.', 'err'); redirect('/app/remote'); }
                    $host = $allocation['router_ip'];
                    $port = (int)$allocation['api_port'];
                }
                if ($name === '' || $host === '' || $user === '' || $pass === '') {
                    flash('Semua isian router wajib diisi.', 'err'); redirect('/app/router');
                }
                if (!in_array($mode, ['simulasi','vpn'], true) && (!preg_match('/^[A-Za-z0-9.\-]+$/', $host) || !host_is_public($host))) {
                    flash('Alamat router harus alamat publik yang valid. Alamat lokal dan privat ditolak demi keamanan server.', 'err'); redirect('/app/router');
                }
                if ((int)$db->query("SELECT COUNT(*) c FROM routers")->fetch()['c'] >= 1) {
                    flash('Paket Anda mencakup satu router. Hapus router lama dulu atau hubungi Vandiza untuk tambahan router.', 'err'); redirect('/app/router');
                }
                $db->prepare("INSERT INTO routers(name,host,api_port,username,pass_enc,mode,created_at) VALUES(?,?,?,?,?,?,?)")
                    ->execute([$name, $host, $port, $user, encrypt_secret($pass), $mode, date('c')]);
                audit((int)$acc['id'], 'router_tambah', $name . ' ' . $mode);
                flash('Router ' . $name . ' tersimpan. Kata sandi API disimpan terenkripsi.');
            } elseif ($action === 'uji' || $action === 'hapus') {
                $id = (int)($_POST['id'] ?? 0);
                $st = $db->prepare("SELECT * FROM routers WHERE id=?"); $st->execute([$id]);
                $router = $st->fetch();
                if (!$router) { flash('Router tidak ditemukan di akun Anda.', 'err'); redirect('/app/router'); }
                if ($action === 'hapus') {
                    $db->prepare("DELETE FROM routers WHERE id=?")->execute([$id]);
                    flash('Router dihapus dari akun Anda.');
                } else {
                    $rateKey = 'router-test:' . (int)$acc['id'];
                    $stRate = central_db()->prepare("SELECT COUNT(*) c FROM login_attempts WHERE email=? AND at>?");
                    $stRate->execute([$rateKey, time() - 900]);
                    if ((int)$stRate->fetch()['c'] >= 10) { flash('Uji koneksi router dibatasi. Tunggu 15 menit.', 'err'); redirect('/app/router'); }
                    central_db()->prepare("INSERT INTO login_attempts(email,ip,at) VALUES(?,?,?)")->execute([$rateKey, $_SERVER['REMOTE_ADDR'] ?? '', time()]);
                    $r = router_action($router, 'test', []);
                    $info = $r['info'] ?? [];
                    $status = $r['message'] . (!empty($info['version']) ? ' RouterOS ' . $info['version'] . '.' : '');
                    $db->prepare("UPDATE routers SET last_status=?, routeros_version=?, identity=?, last_seen_at=? WHERE id=?")
                        ->execute([$status, $info['version'] ?? null, $info['name'] ?? null, $r['ok'] ? date('c') : null, $id]);
                    flash($r['message'], $r['ok'] ? 'ok' : 'err');
                }
            }
            redirect('/app/router');
        }
        $rows = '';
        foreach ($db->query("SELECT * FROM routers ORDER BY id")->fetchAll() as $r) {
            $rows .= '<tr><td><strong>' . e($r['name']) . '</strong></td><td>' . e($r['host']) . ':' . (int)$r['api_port'] . '</td>'
                . '<td>' . e($r['username']) . '</td><td><span class="badge">' . e($r['mode'] === 'simulasi' ? 'Simulasi' : ($r['mode'] === 'vpn' ? 'VPN Vandiza' : ($r['mode'] === 'nyata-ssl' ? 'Router nyata SSL' : 'Router nyata'))) . '</span></td>'
                . '<td>' . e($r['last_status'] ?: 'Belum diuji') . '</td>'
                . '<td><form method="post" class="row">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                . '<button class="btn small" name="action" value="uji">Uji koneksi</button>'
                . '<button class="btn ghost small" name="action" value="hapus">Hapus</button></form></td></tr>';
        }
        if (!$rows) $rows = '<tr><td colspan="6" class="muted">Belum ada router.</td></tr>';
        $body = '<h1>Router</h1><p class="muted">Mode simulasi untuk mencoba aplikasi tanpa router. '
            . 'Mode router nyata memakai API MikroTik port 8728. Pastikan API aktif dan hanya bisa dijangkau dari alamat yang aman.</p>'
            . '<div class="card"><h2>Router saya</h2><table><tr><th>Nama</th><th>Alamat</th><th>User API</th><th>Mode</th><th>Status</th><th>Aksi</th></tr>' . $rows . '</table></div>'
            . '<div class="card"><h2>Tambah router</h2><form method="post">' . csrf_field()
            . '<label>Nama router</label><input name="name" required maxlength="60" placeholder="Router utama">'
            . '<label>Alamat IP atau domain</label><input name="host" required maxlength="120" placeholder="192.168.88.1">'
            . '<label>Port API</label><input name="api_port" type="number" value="8728" min="1" max="65535">'
            . '<label>Username API</label><input name="username" required maxlength="60">'
            . '<label>Kata sandi API</label><input name="password" type="password" required>'
            . '<label>Mode</label><select name="mode"><option value="simulasi">Simulasi, untuk mencoba</option>'
            . '<option value="nyata">Router nyata lewat API 8728</option>'
            .  '<option value="nyata-ssl">Router nyata lewat API SSL 8729</option><option value="vpn">Router lewat VPN Vandiza</option></select>'
            . '<p class="small muted">Untuk API SSL, ubah port menjadi 8729 dan pasang sertifikat yang valid di router. API biasa hanya aman lewat VPN atau firewall yang membatasi sumber.</p>'
            . '<p><button class="btn" name="action" value="tambah">Simpan router</button></p></form></div>';
        layout('Router', $body, $acc, '/app/router');
        exit;
    }

    if ($path === '/app/profil') {
        if ($method === 'POST') {
            check_csrf();
            $action = (string)($_POST['action'] ?? 'tambah');
            if ($action === 'hapus') {
                $st = $db->prepare("SELECT name FROM profiles WHERE id=?"); $st->execute([(int)($_POST['id'] ?? 0)]);
                $row = $st->fetch();
                $db->prepare("DELETE FROM profiles WHERE id=?")->execute([(int)($_POST['id'] ?? 0)]);
                $note = '';
                $router = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
                if ($row && $router) { $r = router_action($router, 'remove_profile', ['name' => $row['name']]); $note = ' ' . $r['message']; }
                flash('Profil dihapus.' . $note);
            } else {
                $name = trim((string)($_POST['name'] ?? ''));
                $rate = trim((string)($_POST['rate_limit'] ?? ''));
                $validityMinutes = max(1, min(525600, (int)($_POST['validity_minutes'] ?? 1440)));
                $validity = validity_label($validityMinutes);
                $price = max(0, (int)($_POST['price'] ?? 0));
                $shared = max(1, min(50, (int)($_POST['shared_users'] ?? 1)));
                if (!preg_match('/^[A-Za-z0-9 _.\-]+$/', $name) || !preg_match('/^\d+[kKmM]\/\d+[kKmM]$/', $rate)) {
                    flash('Periksa nama profil dan batas kecepatan, contoh 2M/2M.', 'err'); redirect('/app/profil');
                }
                try {
                    $db->prepare("INSERT INTO profiles(name,rate_limit,validity,price,shared_users,created_at,validity_minutes,sync_status) VALUES(?,?,?,?,?,?,?,'pending')")
                        ->execute([$name, $rate, $validity, $price, $shared, date('c'), $validityMinutes]);
                } catch (PDOException $ex) { flash('Nama profil sudah dipakai.', 'err'); redirect('/app/profil'); }
                $router = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
                $note = '';
                if ($router) {
                    $r = router_action($router, 'add_profile', ['name' => $name, 'rate_limit' => $rate, 'shared_users' => $shared, 'validity_minutes' => $validityMinutes]);
                    $db->prepare("UPDATE profiles SET sync_status=?, sync_error=?, synced_at=? WHERE name=?")
                        ->execute([$r['ok'] ? (($router['mode'] ?? '') === 'simulasi' ? 'simulasi' : 'synced') : 'failed', $r['ok'] ? null : $r['message'], $r['ok'] ? date('c') : null, $name]);
                    $note = ' ' . $r['message'];
                }
                flash('Profil ' . $name . ' tersimpan.' . $note);
            }
            redirect('/app/profil');
        }
        $rows = '';
        foreach ($db->query("SELECT * FROM profiles ORDER BY price, name")->fetchAll() as $r) {
            $rows .= '<tr><td><strong>' . e($r['name']) . '</strong></td><td>' . e($r['rate_limit']) . '</td><td>' . e($r['validity']) . '</td>'
                . '<td>' . rupiah((int)$r['price']) . '</td><td>' . (int)$r['shared_users'] . '</td>'
                . '<td><form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                . '<button class="btn ghost small" name="action" value="hapus">Hapus</button></form></td></tr>';
        }
        if (!$rows) $rows = '<tr><td colspan="6" class="muted">Belum ada profil. Contoh: Harian 2M/2M harga Rp5.000 masa aktif 1 hari.</td></tr>';
        $body = '<h1>Profil User</h1><p class="muted">Profil menentukan kecepatan, masa aktif, dan harga voucher.</p>'
            . '<div class="card"><table><tr><th>Nama</th><th>Kecepatan</th><th>Masa aktif</th><th>Harga</th><th>Perangkat</th><th>Aksi</th></tr>' . $rows . '</table></div>'
            . '<div class="card"><h2>Tambah profil</h2><form method="post">' . csrf_field()
            . '<label>Nama profil</label><input name="name" required maxlength="60" placeholder="Harian">'
            . '<label>Batas kecepatan</label><input name="rate_limit" required placeholder="2M/2M">'
            . '<label>Masa aktif</label><select name="validity_minutes"><option value="60">1 jam</option><option value="180">3 jam</option><option value="360">6 jam</option><option value="720">12 jam</option><option value="1440" selected>1 hari</option><option value="4320">3 hari</option><option value="10080">1 minggu</option><option value="43200">30 hari</option></select>'
            . '<label>Harga rupiah</label><input name="price" type="number" min="0" value="5000">'
            . '<label>Jumlah perangkat bersamaan</label><input name="shared_users" type="number" min="1" max="50" value="1">'
            . '<p><button class="btn">Simpan profil</button></p></form></div>';
        layout('Profil User', $body, $acc, '/app/profil');
        exit;
    }

    if ($path === '/app/user') {
        if ($method === 'POST') {
            check_csrf();
            $action = (string)($_POST['action'] ?? 'tambah');
            if ($action === 'hapus') {
                $st = $db->prepare("SELECT username FROM hotspot_users WHERE id=?"); $st->execute([(int)($_POST['id'] ?? 0)]);
                $row = $st->fetch();
                $db->prepare("DELETE FROM hotspot_users WHERE id=?")->execute([(int)($_POST['id'] ?? 0)]);
                $note = '';
                $router = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
                if ($row && $router) { $r = router_action($router, 'remove_user', ['username' => $row['username']]); $note = ' ' . $r['message']; }
                flash('User dihapus dari aplikasi.' . $note);
            } else {
                $username = trim((string)($_POST['username'] ?? ''));
                $password = (string)($_POST['password'] ?? '');
                $profile = trim((string)($_POST['profile'] ?? ''));
                $comment = trim((string)($_POST['comment'] ?? ''));
                if (!preg_match('/^[A-Za-z0-9_.\-]{2,40}$/', $username) || $password === '' || $profile === '') {
                    flash('Periksa username, kata sandi, dan profil.', 'err'); redirect('/app/user');
                }
                try {
                    $db->prepare("INSERT INTO hotspot_users(username,password,profile,comment,created_at,sync_status) VALUES(?,?,?,?,?,'pending')")
                        ->execute([$username, encrypt_secret($password), $profile, $comment, date('c')]);
                } catch (PDOException $ex) { flash('Username sudah dipakai.', 'err'); redirect('/app/user'); }
                $router = $db->query("SELECT * FROM routers ORDER BY id LIMIT 1")->fetch();
                $note = ' Belum ada router, user baru tersimpan di aplikasi.';
                if ($router) {
                    $r = router_action($router, 'add_user', ['username' => $username, 'password' => $password, 'profile' => $profile, 'comment' => $comment]);
                    $db->prepare("UPDATE hotspot_users SET sync_status=?, sync_error=?, synced_at=? WHERE username=?")
                        ->execute([$r['ok'] ? (($router['mode'] ?? '') === 'simulasi' ? 'simulasi' : 'synced') : 'failed', $r['ok'] ? null : $r['message'], $r['ok'] ? date('c') : null, $username]);
                    $note = ' ' . $r['message'];
                }
                flash('User ' . $username . ' tersimpan.' . $note);
            }
            redirect('/app/user');
        }
        $profiles = $db->query("SELECT name FROM profiles ORDER BY name")->fetchAll();
        $options = '';
        foreach ($profiles as $p) $options .= '<option>' . e($p['name']) . '</option>';
        if (!$options) $options = '<option>default</option>';
        $rows = '';
        foreach ($db->query("SELECT * FROM hotspot_users ORDER BY id DESC LIMIT 200")->fetchAll() as $r) {
            $rows .= '<tr><td><strong>' . e($r['username']) . '</strong></td><td>' . e($r['profile']) . '</td><td>' . e($r['comment']) . '</td>'
                . '<td><form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                . '<button class="btn ghost small" name="action" value="hapus">Hapus</button></form></td></tr>';
        }
        if (!$rows) $rows = '<tr><td colspan="4" class="muted">Belum ada user hotspot.</td></tr>';
        $body = '<h1>User Hotspot</h1><p class="muted">User tetap untuk pelanggan langganan. Untuk jualan cepat pakai menu Voucher.</p>'
            . '<div class="card"><table><tr><th>Username</th><th>Profil</th><th>Catatan</th><th>Aksi</th></tr>' . $rows . '</table></div>'
            . '<div class="card"><h2>Tambah user</h2><form method="post">' . csrf_field()
            . '<label>Username</label><input name="username" required maxlength="40">'
            . '<label>Kata sandi</label><input name="password" required maxlength="60">'
            . '<label>Profil</label><select name="profile">' . $options . '</select>'
            . '<label>Catatan</label><input name="comment" maxlength="120" placeholder="Nama pelanggan atau lokasi">'
            . '<p><button class="btn">Simpan user</button></p></form></div>';
        layout('User Hotspot', $body, $acc, '/app/user');
        exit;
    }

    if ($path === '/app/voucher') {
        if ($method === 'POST') {
            check_csrf();
            $action = (string)($_POST['action'] ?? 'buat');
            if ($action === 'sync_retry') {
                $batch = (string)($_POST['batch'] ?? '');
                enqueue_sync_job($db, 'voucher_batch', ['batch' => $batch]);
                $sync = sync_voucher_batch($db, $batch);
                flash($sync['message'], !empty($sync['ok']) ? 'ok' : 'err');
                redirect('/app/voucher');
            }
            if ($action === 'terjual') {
                $db->prepare("UPDATE vouchers SET status='terjual', sold_at=? WHERE id=?")
                    ->execute([date('c'), (int)($_POST['id'] ?? 0)]);
                flash('Voucher ditandai terjual dan masuk laporan.');
                redirect('/app/voucher');
            }
            $profileName = trim((string)($_POST['profile'] ?? ''));
            $qty = max(1, min(5000, (int)($_POST['qty'] ?? 10)));
            $st = $db->prepare("SELECT * FROM profiles WHERE name=?"); $st->execute([$profileName]);
            $profile = $st->fetch();
            if (!$profile) { flash('Pilih profil dulu. Buat profil di menu Profil User.', 'err'); redirect('/app/voucher'); }
            $quota = subscription_active($acc) && strtotime($acc['sub_until']) > strtotime('+7 days') ? 50000 : 1000;
            $existingCount = (int)$db->query("SELECT COUNT(*) c FROM vouchers")->fetch()['c'];
            if ($existingCount + $qty > $quota) {
                flash('Kuota voucher akun ini ' . number_format($quota, 0, ',', '.') . '. Hapus voucher lama atau perpanjang langganan.', 'err');
                redirect('/app/voucher');
            }
            $batch = date('YmdHis') . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
            $existing = [];
            foreach ($db->query("SELECT code FROM vouchers")->fetchAll() as $row) $existing[$row['code']] = true;
            $codes = [];
            while (count($codes) < $qty) {
                $code = voucher_code(8);
                if (!isset($existing[$code])) { $existing[$code] = true; $codes[] = $code; }
            }
            $db->beginTransaction();
            try {
                $ins = $db->prepare("INSERT INTO vouchers(code,username,password,profile,price,validity,batch,created_at,validity_minutes,sync_status) VALUES(?,?,?,?,?,?,?,?,?,'pending')");
                foreach ($codes as $code) {
                    $ins->execute([$code, $code, encrypt_secret($code), $profile['name'], (int)$profile['price'], $profile['validity'], $batch, date('c'), (int)($profile['validity_minutes'] ?? 1440)]);
                }
                enqueue_sync_job($db, 'voucher_batch', ['batch' => $batch]);
                $db->commit();
            } catch (Throwable $ex) {
                if ($db->inTransaction()) $db->rollBack();
                throw $ex;
            }
            $sync = sync_voucher_batch($db, $batch);
            if (!empty($sync['ok'])) {
                $db->prepare("UPDATE sync_jobs SET status='done', finished_at=?, updated_at=? WHERE kind='voucher_batch' AND payload LIKE ?")
                    ->execute([date('c'), date('c'), '%"' . $batch . '"%']);
            }
            audit((int)$acc['id'], 'voucher_buat', "$qty voucher batch $batch");
            flash($qty . ' voucher dibuat. ' . $sync['message'], !empty($sync['ok']) ? 'ok' : 'err');
            redirect('/app/voucher/cetak?batch=' . urlencode($batch));
        }
        $profiles = $db->query("SELECT * FROM profiles ORDER BY price")->fetchAll();
        $options = '';
        foreach ($profiles as $p) $options .= '<option value="' . e($p['name']) . '">' . e($p['name']) . ' · ' . rupiah((int)$p['price']) . ' · ' . e($p['validity']) . '</option>';
        $rows = '';
        foreach ($db->query("SELECT * FROM vouchers ORDER BY id DESC LIMIT 100")->fetchAll() as $r) {
            $rows .= '<tr><td><strong>' . e($r['code']) . '</strong></td><td>' . e($r['profile']) . '</td><td>' . rupiah((int)$r['price']) . '</td>'
                . '<td><span class="badge ' . ($r['status'] === 'terjual' ? 'good' : 'warn') . '">' . e($r['status']) . '</span><br><span class="small muted">Router: ' . e($r['sync_status'] ?? 'pending') . '</span></td>'
                . '<td class="row"><a class="btn ghost small" href="/app/voucher/cetak?batch=' . e($r['batch']) . '">Cetak batch</a>'
                . ($r['status'] !== 'terjual'
                    ? '<form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn small" name="action" value="terjual">Tandai terjual</button></form>' : '')
                . '</td></tr>';
        }
        if (!$rows) $rows = '<tr><td colspan="5" class="muted">Belum ada voucher.</td></tr>';
        $body = '<h1>Voucher</h1><p class="muted">Buat voucher sekali pakai, cetak dengan tema pilihan, lalu tandai terjual supaya masuk laporan.</p>'
            . '<div class="card"><h2>Buat voucher</h2>'
            . ($options ? '<form method="post">' . csrf_field()
                . '<label>Profil</label><select name="profile">' . $options . '</select>'
                . '<label>Jumlah</label><input name="qty" type="number" min="1" max="5000" value="20"><p class="small muted">Maksimal 5.000 voucher sekali buat. Sinkronisasi router memakai satu koneksi dan antrean ulang otomatis bila gagal.</p>'
                . '<p><button class="btn">Buat dan lihat hasil cetak</button></p></form>'
                : '<p class="muted">Buat profil dulu di <a href="/app/profil">Profil User</a>, lalu kembali ke sini.</p>')
            . '</div>'
            . '<div class="card"><h2>Voucher terakhir</h2><table><tr><th>Kode</th><th>Profil</th><th>Harga</th><th>Status</th><th>Aksi</th></tr>' . $rows . '</table></div>';
        layout('Voucher', $body, $acc, '/app/voucher');
        exit;
    }

    if ($path === '/app/voucher/cetak') {
        $batch = (string)($_GET['batch'] ?? '');
        $st = $db->prepare("SELECT * FROM vouchers WHERE batch=? ORDER BY id"); $st->execute([$batch]);
        $vouchers = $st->fetchAll();
        if (!$vouchers) { http_response_code(404); layout('Tidak ditemukan', '<div class="card"><h1>Batch tidak ditemukan</h1><p class="muted">Batch ini tidak ada di akun Anda.</p></div>', $acc, '/app/voucher'); exit; }
        $theme = setting_get($db, 'voucher_theme', 'klasik-rapi');
        $brand = brand_for($acc, $db);
        $cards = '';
        foreach ($vouchers as $v) {
            if (str_starts_with((string)$v['password'], 'gcm:')) $v['password'] = decrypt_secret((string)$v['password']);
            $cards .= function_exists('render_voucher')
                ? render_voucher($theme, $v, $brand)
                : '<div class="card"><strong>' . e($v['code']) . '</strong></div>';
        }
        $body = '<div class="no-print row"><h1 style="margin-right:auto">Cetak voucher</h1>'
            . '<a class="btn ghost" href="/app/tema-voucher">Ganti tema</a>'
            . '<button class="btn" id="print-vouchers" type="button">Cetak sekarang</button></div>'
            . '<p class="muted no-print">' . count($vouchers) . ' voucher siap cetak.</p>'
            . '<div class="print-grid">' . $cards . '</div>';
        layout('Cetak Voucher', $body, $acc, '/app/voucher');
        exit;
    }

    if ($path === '/app/laporan') {
        $byProfile = $db->query("SELECT profile, COUNT(*) qty, SUM(price) total FROM vouchers WHERE status='terjual' GROUP BY profile ORDER BY total DESC")->fetchAll();
        $byDay = $db->query("SELECT substr(sold_at,1,10) day, COUNT(*) qty, SUM(price) total FROM vouchers WHERE status='terjual' GROUP BY day ORDER BY day DESC LIMIT 31")->fetchAll();
        $total = (int)$db->query("SELECT COALESCE(SUM(price),0) s FROM vouchers WHERE status='terjual'")->fetch()['s'];
        $rowsP = ''; foreach ($byProfile as $r) $rowsP .= '<tr><td>' . e($r['profile']) . '</td><td>' . (int)$r['qty'] . '</td><td>' . rupiah((int)$r['total']) . '</td></tr>';
        $rowsD = ''; foreach ($byDay as $r) $rowsD .= '<tr><td>' . e($r['day']) . '</td><td>' . (int)$r['qty'] . '</td><td>' . rupiah((int)$r['total']) . '</td></tr>';
        if (!$rowsP) $rowsP = '<tr><td colspan="3" class="muted">Belum ada voucher terjual tercatat.</td></tr>';
        if (!$rowsD) $rowsD = '<tr><td colspan="3" class="muted">Belum ada penjualan harian.</td></tr>';
        $body = '<h1>Laporan Penjualan</h1><div class="grid"><div class="card stat"><div class="num">' . rupiah($total) . '</div><div class="lbl">Total pendapatan voucher tercatat</div></div></div>'
            . '<div class="card"><h2>Per profil</h2><table><tr><th>Profil</th><th>Terjual</th><th>Pendapatan</th></tr>' . $rowsP . '</table></div>'
            . '<div class="card"><h2>Per hari</h2><table><tr><th>Tanggal</th><th>Terjual</th><th>Pendapatan</th></tr>' . $rowsD . '</table></div>';
        layout('Laporan', $body, $acc, '/app/laporan');
        exit;
    }

    if ($path === '/app/tema-voucher') {
        if ($method === 'POST') {
            check_csrf();
            $slug = (string)($_POST['theme'] ?? '');
            $valid = function_exists('voucher_themes') ? array_column(voucher_themes(), 'slug') : [];
            if (!in_array($slug, $valid, true)) { flash('Tema tidak dikenal.', 'err'); redirect('/app/tema-voucher'); }
            setting_set($db, 'voucher_theme', $slug);
            setting_set($db, 'brand_name', trim((string)($_POST['brand_name'] ?? $acc['business'])));
            setting_set($db, 'brand_phone', trim((string)($_POST['brand_phone'] ?? '')));
            flash('Tema voucher disimpan. Hasil cetak berikutnya memakai tema ini.');
            redirect('/app/tema-voucher');
        }
        $current = setting_get($db, 'voucher_theme', 'klasik-rapi');
        $brand = brand_for($acc, $db);
        $sample = ['code' => 'AB3K9XYZ', 'username' => 'AB3K9XYZ', 'password' => 'AB3K9XYZ',
            'profile' => 'Harian', 'price' => 5000, 'validity' => '1 hari'];
        $cards = '';
        if (function_exists('voucher_themes')) {
            foreach (voucher_themes() as $t) {
                $cards .= '<div class="card"><h3>' . e($t['nama']) . ($t['slug'] === $current ? ' <span class="badge good">Dipakai</span>' : '') . '</h3>'
                    . '<p class="muted small">' . e($t['deskripsi']) . '</p>'
                    . '<div class="preview">' . render_voucher($t['slug'], $sample, $brand) . '</div>'
                    . '<form method="post" style="margin-top:12px">' . csrf_field()
                    . '<input type="hidden" name="theme" value="' . e($t['slug']) . '">'
                    . '<input type="hidden" name="brand_name" value="' . e($brand['name']) . '">'
                    . '<input type="hidden" name="brand_phone" value="' . e($brand['phone']) . '">'
                    . '<button class="btn small">Pakai tema ini</button></form></div>';
            }
        }
        $body = '<h1>Tema Voucher Cetak</h1><p class="muted">Enam gaya berbeda untuk voucher yang Anda cetak dan jual. Nama usaha dan nomor kontak tampil pada voucher.</p>'
            . '<div class="card"><h2>Identitas pada voucher</h2><form method="post">' . csrf_field()
            . '<input type="hidden" name="theme" value="' . e($current) . '">'
            . '<label>Nama usaha</label><input name="brand_name" value="' . e($brand['name']) . '" maxlength="60">'
            . '<label>Nomor kontak</label><input name="brand_phone" value="' . e($brand['phone']) . '" maxlength="30" placeholder="08xxxxxxxxxx">'
            . '<p><button class="btn">Simpan identitas</button></p></form></div>'
            . '<div class="theme-grid">' . $cards . '</div>';
        layout('Tema Voucher', $body, $acc, '/app/tema-voucher');
        exit;
    }

    if ($path === '/app/tema-login') {
        if ($method === 'POST') {
            check_csrf();
            $slug = (string)($_POST['theme'] ?? '');
            $valid = function_exists('hotspot_themes') ? array_column(hotspot_themes(), 'slug') : [];
            if (!in_array($slug, $valid, true)) { flash('Tema tidak dikenal.', 'err'); redirect('/app/tema-login'); }
            setting_set($db, 'hotspot_theme', $slug);
            setting_set($db, 'brand_tagline', trim((string)($_POST['brand_tagline'] ?? '')));
            flash('Tema login hotspot disimpan. Unduh berkasnya lalu pasang di router.');
            redirect('/app/tema-login');
        }
        $current = setting_get($db, 'hotspot_theme', 'terang-bersih');
        $brand = brand_for($acc, $db);
        $cards = '';
        if (function_exists('hotspot_themes')) {
            foreach (hotspot_themes() as $t) {
                $cards .= '<div class="card"><h3>' . e($t['nama']) . ($t['slug'] === $current ? ' <span class="badge good">Dipakai</span>' : '') . '</h3>'
                    . '<p class="muted small">' . e($t['deskripsi']) . '</p>'
                    . '<div class="preview"><iframe sandbox title="Pratinjau ' . e($t['nama']) . '" src="/app/tema-login/pratinjau?tema=' . e($t['slug']) . '"></iframe></div>'
                    . '<div class="row" style="margin-top:12px"><form method="post">' . csrf_field()
                    . '<input type="hidden" name="theme" value="' . e($t['slug']) . '">'
                    . '<input type="hidden" name="brand_tagline" value="' . e($brand['tagline']) . '">'
                    . '<button class="btn small">Pakai tema ini</button></form>'
                    . '<a class="btn ghost small" href="/app/tema-login/unduh?tema=' . e($t['slug']) . '">Unduh login.html</a></div></div>';
            }
        }
        $body = '<h1>Tema Login Hotspot</h1><p class="muted">Enam gaya halaman login yang dilihat pelanggan saat menyambung ke hotspot Anda. '
            . 'Unduh berkas login.html lalu unggah ke folder hotspot di router lewat Winbox atau FTP.</p>'
            . '<div class="card"><h2>Kalimat pembuka</h2><form method="post">' . csrf_field()
            . '<input type="hidden" name="theme" value="' . e($current) . '">'
            . '<label>Tagline usaha</label><input name="brand_tagline" value="' . e($brand['tagline']) . '" maxlength="90">'
            . '<p><button class="btn">Simpan tagline</button></p></form></div>'
            . '<div class="theme-grid">' . $cards . '</div>';
        layout('Tema Login Hotspot', $body, $acc, '/app/tema-login');
        exit;
    }

    if ($path === '/app/tema-login/pratinjau' || $path === '/app/tema-login/unduh') {
        $slug = (string)($_GET['tema'] ?? '');
        $valid = function_exists('hotspot_themes') ? array_column(hotspot_themes(), 'slug') : [];
        if (!in_array($slug, $valid, true) || !function_exists('render_hotspot_login')) {
            http_response_code(404); exit('Tema tidak ditemukan.');
        }
        $html = render_hotspot_login($slug, brand_for($acc, $db));
        if ($path === '/app/tema-login/unduh') {
            header('Content-Type: text/html; charset=utf-8');
            header('Content-Disposition: attachment; filename="login.html"');
        } else {
            // Pratinjau: variabel MikroTik diganti contoh supaya tampil di browser.
            $html = str_replace(['$(link-login-only)', '$(link-orig)', '$(link-status)', '$(mac-esc)', '$(link-orig-esc)'],
                ['#', '#', '#', 'AA:BB:CC:DD:EE:FF', '#'], $html);
            $html = preg_replace('/\$\(if chap-id\).*?\$\(endif\)/s', '', $html);
            $html = preg_replace('/\$\(if error\).*?\$\(endif\)/s', '', $html);
            $html = preg_replace('/\$\(if[^)]*\)/', '', $html);
            $html = str_replace(['$(endif)', '$(error)'], ['', ''], $html);
            header('Content-Type: text/html; charset=utf-8');
        }
        echo $html;
        exit;
    }


    if ($path === '/app/remote') {
        vpn_schema();
        if ($method === 'POST') {
            check_csrf();
            $action = (string)($_POST['action'] ?? '');
            try {
                if ($action === 'buat_router' || $action === 'rotasi_router') {
                    $protocol = (($_POST['routeros'] ?? '7') === '6') ? 'openvpn' : 'wireguard';
                    $apiPort = max(1, min(65535, (int)($_POST['api_port'] ?? 8728)));
                    vpn_provision($acc, 'router', $protocol, $apiPort);
                    flash('VPN router aktif. Salin script di bawah ke Terminal Winbox.');
                } elseif ($action === 'buat_owner' || $action === 'rotasi_owner') {
                    $allocation = vpn_allocation((int)$acc['id']);
                    vpn_provision($acc, 'owner', 'wireguard', (int)($allocation['api_port'] ?? 8728));
                    flash('VPN owner aktif. Unduh konfigurasinya dan jaga seperti kata sandi.');
                } elseif ($action === 'cabut_router') {
                    vpn_revoke($acc, 'router');
                    flash('VPN router dicabut dan sesi aktif diputus.');
                } elseif ($action === 'cabut_owner') {
                    vpn_revoke($acc, 'owner');
                    flash('VPN owner dicabut dan sesi aktif diputus.');
                } else {
                    flash('Aksi VPN tidak dikenal.', 'err');
                }
            } catch (Throwable $ex) {
                flash('VPN belum aktif: ' . $ex->getMessage(), 'err');
            }
            redirect('/app/remote');
        }
        if (($_GET['unduh'] ?? '') === 'owner') {
            $config = vpn_owner_config($acc);
            if ($config === '') { http_response_code(404); exit('Konfigurasi owner belum ada.'); }
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: attachment; filename="vandiza-mikhmon-owner.conf"');
            echo $config;
            exit;
        }
        $allocation = vpn_allocation((int)$acc['id']);
        $routerPeer = vpn_peer((int)$acc['id'], 'router');
        $ownerPeer = vpn_peer((int)$acc['id'], 'owner');
        $routerRow = $db->query('SELECT * FROM routers ORDER BY id LIMIT 1')->fetch();
        $apiPort = (int)($allocation['api_port'] ?? $routerRow['api_port'] ?? 8728);
        $statusLabel = !$allocation ? 'Belum dibuat' : ($allocation['status'] === 'active' ? 'Aktif' : ($allocation['status'] === 'frozen' ? 'Dibekukan' : 'Dicabut'));
        $body = '<h1>VPN Remote</h1><p class="muted">RouterOS 7 memakai WireGuard, RouterOS 6 memakai OpenVPN. '
            . 'Akses tiap pelanggan dipisah, aplikasi hanya boleh ke port API router Anda, dan VPN dibekukan saat langganan berakhir. Uji pada router Anda selama masa coba sebelum mengandalkannya untuk operasional.</p>'
            . '<div class="card"><h2>Status VPN</h2><table><tr><th>Bagian</th><th>Status</th><th>Alamat</th><th>Handshake terakhir</th></tr>'
            . '<tr><td>Router</td><td><span class="badge">' . e($statusLabel) . '</span></td><td>' . e($allocation['router_ip'] ?? '-') . '</td><td>' . e($routerPeer['last_handshake_at'] ?? 'Belum terlihat') . '</td></tr>'
            . '<tr><td>Owner Plus Remote</td><td><span class="badge">' . e($ownerPeer ? $ownerPeer['status'] : 'Belum dibuat') . '</span></td><td>' . e($allocation['owner_ip'] ?? '-') . '</td><td>' . e($ownerPeer['last_handshake_at'] ?? 'Belum terlihat') . '</td></tr>'
            . '</table>' . (!empty($allocation['last_error']) ? '<p class="small muted">Catatan agent: ' . e($allocation['last_error']) . '</p>' : '') . '</div>'
            . '<div class="card"><h2>' . ($routerPeer ? 'Rotasi VPN router' : 'Buat VPN router') . '</h2>'
            . '<form method="post">' . csrf_field()
            . '<label>Versi RouterOS</label><select name="routeros"><option value="7">RouterOS 7, WireGuard</option><option value="6">RouterOS 6, OpenVPN</option></select>'
            . '<label>Port API MikroTik Anda</label><input name="api_port" type="number" min="1" max="65535" value="' . $apiPort . '">'
            . '<p class="small muted">Port custom Anda dipertahankan. Klik ini langsung membuat peer dan firewall di hub, script muncul sesudah agent mengonfirmasi.</p>'
            . '<p class="row"><button class="btn" name="action" value="' . ($routerPeer ? 'rotasi_router' : 'buat_router') . '">' . ($routerPeer ? 'Rotasi VPN router' : 'Buat VPN') . '</button>'
            . ($routerPeer ? '<button class="btn ghost" name="action" value="cabut_router">Cabut VPN router</button>' : '') . '</p></form></div>';
        $script = vpn_router_script($acc);
        if ($script !== '') {
            $body .= '<div class="card"><h2>Script router Anda</h2><p class="muted">Salin ke Terminal Winbox. Script ini hanya untuk akun Anda dan aman dijalankan ulang.</p>'
                . '<textarea readonly rows="18" style="width:100%;font-family:monospace">' . e($script) . '</textarea></div>';
        }
        if (($acc['plan'] ?? '') === 'plus') {
            $body .= '<div class="card"><h2>VPN owner untuk Winbox</h2><p class="muted">Owner hanya boleh membuka Winbox dan API router Anda sendiri.</p>'
                . '<form method="post" class="row">' . csrf_field()
                . '<button class="btn" name="action" value="' . ($ownerPeer ? 'rotasi_owner' : 'buat_owner') . '">' . ($ownerPeer ? 'Rotasi VPN owner' : 'Buat VPN owner') . '</button>'
                . ($ownerPeer ? '<a class="btn ghost" href="/app/remote?unduh=owner">Unduh konfigurasi WireGuard</a><button class="btn ghost" name="action" value="cabut_owner">Cabut VPN owner</button>' : '')
                . '</form></div>';
        } else {
            $body .= '<div class="card"><h2>Plus Remote</h2><p class="muted">Paket Standar mendapat VPN router untuk API. VPN owner untuk Winbox tersedia di paket Plus Remote.</p></div>';
        }
        layout('VPN Remote', $body, $acc, '/app/remote');
        exit;
    }

    if ($path === '/app/akun') {
        if ($method === 'POST') {
            check_csrf();
            $current = (string)($_POST['current_password'] ?? '');
            $new = (string)($_POST['new_password'] ?? '');
            $confirm = (string)($_POST['new_password_confirm'] ?? '');
            if (!password_verify($current, $acc['pass_hash']) || mb_strlen($new) < 10 || $new !== $confirm) {
                flash('Kata sandi sekarang salah, atau kata sandi baru kurang dari 10 karakter dan tidak sama.', 'err');
                redirect('/app/akun');
            }
            central_db()->prepare("UPDATE accounts SET pass_hash=?, password_changed_at=? WHERE id=?")
                ->execute([password_hash($new, PASSWORD_DEFAULT), date('c'), (int)$acc['id']]);
            session_regenerate_id(true);
            audit((int)$acc['id'], 'password_change');
            flash('Kata sandi akun sudah diganti.');
            redirect('/app/akun');
        }
        $body = '<h1>Akun</h1><div class="card"><h2>' . e($acc['business']) . '</h2>'
            . '<p class="muted">' . e($acc['name']) . ' · ' . e($acc['email']) . '<br>Paket ' . e(plan_label($acc['plan'])) . ', aktif sampai ' . e($acc['sub_until']) . '.</p></div>'
            . '<div class="card form-narrow"><h2>Ganti kata sandi</h2><form method="post">' . csrf_field()
            . '<label>Kata sandi sekarang</label><input name="current_password" type="password" required autocomplete="current-password">'
            . '<label>Kata sandi baru</label><input name="new_password" type="password" required minlength="10" autocomplete="new-password">'
            . '<label>Ulangi kata sandi baru</label><input name="new_password_confirm" type="password" required minlength="10" autocomplete="new-password">'
            . '<p><button class="btn">Simpan kata sandi baru</button></p></form></div>';
        layout('Akun', $body, $acc, '/app/akun');
        exit;
    }

    if ($path === '/app/langganan') {
        if ($method === 'POST') {
            check_csrf();
            if (($_POST['action'] ?? '') === 'upload_proof') {
                $r = upload_payment_proof((string)($_POST['reference'] ?? ''), (int)$acc['id'], $_FILES['proof'] ?? []);
                flash($r['message'], $r['ok'] ? 'ok' : 'err');
                redirect('/app/langganan');
            }
            $plan = ($_POST['plan'] ?? 'standar') === 'plus' ? 'plus' : 'standar';
            $months = max(1, min(12, (int)($_POST['months'] ?? 1)));
            $order = create_payment_order($acc, $plan, $months);
            if (!empty($order['checkout_url'])) redirect($order['checkout_url']);
            flash('Order ' . $order['reference'] . ' sebesar ' . rupiah((int)$order['amount']) . ' diterima. Kode pembayaran sedang disiapkan dan muncul di halaman ini. Pembayaran berlaku 20 menit dan wajib kirim bukti bayar untuk verifikasi.');
            redirect('/app/langganan');
        }
        expire_payment_orders();
        $active = subscription_active($acc);
        $price = $acc['plan'] === 'plus' ? 15000 : 10000;
        $st = central_db()->prepare("SELECT * FROM payment_orders WHERE account_id=? ORDER BY id DESC LIMIT 10");
        $st->execute([(int)$acc['id']]);
        $orderRows = '';
        foreach ($st->fetchAll() as $o) {
            $detail = '';
            if (!empty($o['checkout_url']) && $o['status'] === 'pending') {
                $detail = '<a class="btn small" href="' . e($o['checkout_url']) . '">Bayar</a>';
            } elseif (in_array($o['status'], ['pending','awaiting_verification'], true)) {
                if (!empty($o['qr_file']) && strtotime((string)$o['qr_expires_at']) >= time()) {
                    $detail .= '<p><strong>Pembayaran</strong><br><span class="muted small">Nominal persis ' . rupiah((int)$o['amount']) . ', berlaku sampai ' . e(date('H:i', strtotime($o['qr_expires_at']))) . ' WIB. Wajib kirim bukti bayar untuk verifikasi.</span></p>'
                        . '<img alt="Kode pembayaran" style="width:240px;max-width:100%;background:#fff;padding:8px;border-radius:12px" src="/app/langganan/file?kind=qr&reference=' . e(urlencode($o['reference'])) . '">';
                } elseif (!empty($o['qr_file'])) {
                    $detail .= '<p class="muted">Pembayaran sudah kedaluwarsa. Buat order baru.</p>';
                } else {
                    $detail .= '<p><strong>Kode pembayaran sedang disiapkan.</strong><br><span class="muted small">Order sudah diterima. Kode pembayaran muncul di halaman ini, muat ulang beberapa saat lagi. Pembayaran berlaku 20 menit dan wajib kirim bukti bayar untuk verifikasi.</span></p>';
                }
                if (!empty($o['proof_file'])) {
                    $detail .= '<p><a target="_blank" href="/app/langganan/file?kind=proof&reference=' . e(urlencode($o['reference'])) . '">Lihat bukti yang diunggah</a></p>';
                }
                if ((!empty($o['qr_file']) && strtotime((string)$o['qr_expires_at']) >= time()) || !empty($o['proof_file'])) {
                    $detail .= '<form method="post" enctype="multipart/form-data">' . csrf_field()
                        . '<input type="hidden" name="action" value="upload_proof"><input type="hidden" name="reference" value="' . e($o['reference']) . '">'
                        . '<label>Wajib kirim bukti bayar untuk verifikasi, JPG PNG WebP atau PDF maksimal 5 MB</label><input type="file" name="proof" accept="image/jpeg,image/png,image/webp,application/pdf" required>'
                        . '<button class="btn small">Kirim bukti bayar</button></form>';
                }
            } elseif ($o['status'] === 'rejected') {
                $detail = e($o['review_note'] ?? 'Pembayaran ditolak.');
            } else {
                $detail = e($o['paid_at'] ?: '-');
            }
            $orderRows .= '<tr><td><strong>' . e($o['reference']) . '</strong><br><span class="muted small">' . e(payment_provider_label_customer($o['provider'])) . '</span></td><td>' . e(plan_label($o['plan'])) . ' ' . (int)$o['months'] . ' bulan</td>'
                . '<td>' . rupiah((int)$o['amount']) . '</td><td><span class="badge">' . e(payment_status_label($o['status'])) . '</span></td>'
                . '<td>' . $detail . '</td></tr>';
        }
        if (!$orderRows) $orderRows = '<tr><td colspan="5" class="muted">Belum ada order pembayaran.</td></tr>';
        $orderTable = '<div class="card"><h2>Order terakhir</h2><table><tr><th>Referensi</th><th>Paket</th><th>Nominal</th><th>Status</th><th>Aksi</th></tr>' . $orderRows . '</table></div>';
        $body = '<h1>Langganan</h1>'
            . ($active
                ? '<div class="alert ok">Langganan Anda aktif sampai ' . e($acc['sub_until']) . '.</div>'
                : '<div class="alert err">Masa aktif Anda sudah berakhir pada ' . e($acc['sub_until']) . '. Akses aplikasi dikunci sampai langganan diperpanjang. Data Anda tetap aman dan tidak dihapus.</div>')
            . '<div class="grid">'
            . '<div class="card"><h2>Standar</h2><div class="price">Rp10.000<span class="small muted"> per bulan</span></div><p class="muted">Satu router, voucher, user hotspot, laporan, semua tema.</p></div>'
            . '<div class="card"><h2>Plus Remote</h2><div class="price">Rp15.000<span class="small muted"> per bulan</span></div><p class="muted">Semua fitur Standar, VPN router dan remote Winbox terisolasi per pelanggan.</p></div>'
            . '</div>'
            . '<div class="card"><h2>Perpanjang atau ganti paket</h2><form method="post">' . csrf_field()
            . '<label>Paket</label><select name="plan"><option value="standar"' . ($acc['plan'] === 'standar' ? ' selected' : '') . '>Standar, Rp10.000 per bulan</option>'
            . '<option value="plus"' . ($acc['plan'] === 'plus' ? ' selected' : '') . '>Plus Remote, Rp15.000 per bulan</option></select>'
            . '<label>Durasi</label><select name="months"><option value="1">1 bulan</option><option value="3">3 bulan</option><option value="6">6 bulan</option><option value="12">12 bulan</option></select>'
            . '<p><button class="btn">Buat order pembayaran</button></p></form>'
            . '<p class="muted">Pembayaran berlaku 20 menit dan wajib kirim bukti bayar untuk verifikasi.</p></div>'
            . $orderTable;
        layout('Langganan', $body, $acc, '/app/langganan');
        exit;
    }
}

http_response_code(404);
layout('Halaman tidak ditemukan', '<div class="card form-narrow"><h1>Halaman tidak ditemukan</h1>'
    . '<p class="muted">Alamat yang Anda buka tidak ada. Kembali ke <a href="/">halaman utama</a>.</p></div>', account());

} catch (Throwable $ex) {
    error_log('mikhmon error: ' . $ex->getMessage() . ' @ ' . $ex->getFile() . ':' . $ex->getLine());
    http_response_code(500);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Terjadi gangguan</title>'
        . '<body style="font-family:system-ui;padding:40px"><h1>Terjadi gangguan</h1>'
        . '<p>Maaf, ada masalah di sisi kami. Coba muat ulang beberapa saat lagi. Bila tetap terjadi, hubungi Vandiza Tech.</p></body></html>';
}
