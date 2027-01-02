<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/routeros.php';
require dirname(__DIR__) . '/src/mailer.php';
require dirname(__DIR__) . '/src/auth.php';
require dirname(__DIR__) . '/src/google_auth.php';
require dirname(__DIR__) . '/src/payments.php';
require dirname(__DIR__) . '/src/sync.php';
require dirname(__DIR__) . '/src/vpn.php';
if (file_exists(dirname(__DIR__) . '/src/qrcode.php')) require dirname(__DIR__) . '/src/qrcode.php';
require dirname(__DIR__) . '/src/operator.php';
require dirname(__DIR__) . '/src/admin_customers.php';
require dirname(__DIR__) . '/src/public_pages.php';
if (file_exists(dirname(__DIR__) . '/src/voucher_themes.php')) require dirname(__DIR__) . '/src/voucher_themes.php';
if (file_exists(dirname(__DIR__) . '/src/hotspot_themes.php')) require dirname(__DIR__) . '/src/hotspot_themes.php';

$isHttps = request_is_https();
// Production selalu HTTPS di depan proxy. Cookie sesi Secure dan HSTS
// dipaksa pada production, tidak bergantung pada deteksi skema
// permintaan, agar header proxy yang hilang tidak menurunkan keamanan.
$isProduction = app_env() === 'production';
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('mikhmon_sesi');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax',
    'secure' => $isHttps || $isProduction]);
session_start();
if ((!empty($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > 43200) || (!empty($_SESSION['created_at']) && time() - (int)$_SESSION['created_at'] > 604800)) {
    $_SESSION = [];
    session_destroy();
    session_start();
    session_regenerate_id(true);
}
if (empty($_SESSION['created_at'])) $_SESSION['created_at'] = time();
$_SESSION['last_seen'] = time();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-src 'self'; base-uri 'self'; form-action 'self' https://accounts.google.com; frame-ancestors 'self'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
if ($isHttps || $isProduction) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');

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
function clear_account_session_keys(): void {
    unset($_SESSION['account_id'], $_SESSION['session_version'],
        $_SESSION['admin_step_up_account'], $_SESSION['admin_step_up_version'],
        $_SESSION['admin_step_up_until'], $_SESSION['auth_at'],
        $_SESSION['google_reauth_grant_purpose'],
        $_SESSION['google_reauth_grant_account'],
        $_SESSION['google_reauth_grant_version'],
        $_SESSION['google_reauth_grant_until']);
    admin_totp_clear_session_verified();
}
function account(): ?array {
    if (empty($_SESSION['account_id'])) return null;
    $st = central_db()->prepare("SELECT * FROM accounts WHERE id=?");
    $st->execute([(int)$_SESSION['account_id']]);
    $row = $st->fetch() ?: null;
    $st->closeCursor();
    if ($row && ($row['role'] ?? '') === 'tenant'
        && !empty($row['pending_plan_at']) && (string)$row['pending_plan_at'] < date('Y-m-d')
        && function_exists('sync_account_plan_projection')) {
        $db = central_db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            sync_account_plan_projection($db, (int)$row['id'], date('Y-m-d'));
            $db->exec('COMMIT');
        } catch (Throwable $ex) {
            try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        }
        $st = $db->prepare("SELECT * FROM accounts WHERE id=?");
        $st->execute([(int)$row['id']]);
        $row = $st->fetch() ?: null;
        $st->closeCursor();
    }
    if (!$row) {
        clear_account_session_keys();
        return null;
    }
    // Sesi yang versinya tertinggal berarti kata sandi sudah diganti atau
    // direset dari tempat lain. Sesi seperti itu dikeluarkan.
    if (!isset($_SESSION['session_version'])
        || (int)$_SESSION['session_version'] !== (int)($row['session_version'] ?? 1)) {
        clear_account_session_keys();
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        return null;
    }
    // Akun suspend, tenant maupun admin, sesinya dicabut pada permintaan
    // berikutnya. Suspend juga menaikkan versi sesi, ini lapisan kedua.
    if (($row['status'] ?? 'active') !== 'active') {
        clear_account_session_keys();
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        return null;
    }
    // Sesi admin maksimal 12 jam sejak masuk, sesudah itu masuk lagi.
    // Sesi admin lama dari sebelum aturan ini tidak punya auth_at dan
    // diminta masuk lagi satu kali.
    if ($row['role'] === 'admin'
        && (empty($_SESSION['auth_at']) || time() - (int)$_SESSION['auth_at'] > 43200)) {
        clear_account_session_keys();
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        return null;
    }
    // Sesi admin penuh hanya sah bila faktor kedua terpenuhi untuk akun
    // dan versi sesi ini. Sesi lama dari mode off yang bertemu mode totp,
    // mode tidak valid, reset darurat, atau TOTP yang sudah dihapus
    // dikeluarkan dan wajib masuk lagi dari kata sandi. Sesi terbatas
    // aktivasi dan verifikasi tidak memakai account_id, jadi tidak
    // pernah lolos dari sini sebagai sesi penuh.
    if ($row['role'] === 'admin' && !admin_second_factor_satisfied($row)) {
        clear_account_session_keys();
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        return null;
    }
    return $row;
}
function start_account_session(array $acc): void {
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
    $_SESSION['created_at'] = time();
    $_SESSION['last_seen'] = time();
    $_SESSION['account_id'] = (int)$acc['id'];
    $_SESSION['session_version'] = (int)($acc['session_version'] ?? 1);
    $_SESSION['auth_at'] = time();
    unset($_SESSION['admin_step_up_account'], $_SESSION['admin_step_up_version'],
        $_SESSION['admin_step_up_until'],
        $_SESSION['google_reauth_grant_purpose'],
        $_SESSION['google_reauth_grant_account'],
        $_SESSION['google_reauth_grant_version'],
        $_SESSION['google_reauth_grant_until']);
    admin_pending_session_clear();
    admin_totp_clear_session_verified();
}
function promote_admin_full_session(array $acc, ?int $totpVerifiedAt = null,
        ?int $authAt = null): void {
    start_account_session($acc);
    if ($authAt !== null && $authAt > time() - 43200) {
        $_SESSION['auth_at'] = $authAt;
    }
    if (admin_access_mode() === 'totp') {
        admin_totp_mark_session_verified($acc, $totpVerifiedAt ?? time());
    }
    central_db()->prepare("UPDATE accounts SET last_login_at=? WHERE id=?")
        ->execute([date('c'), (int)$acc['id']]);
}
function admin_no_store_headers(): void {
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
}
function google_g_logo(): string {
    return '<svg class="google-g" viewBox="0 0 48 48" aria-hidden="true" focusable="false">'
        . '<path fill="#FFC107" d="M43.6 20.1H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.8 1.2 8 3l5.7-5.7C34.3 6.1 29.3 4 24 4 13 4 4 13 4 24s9 20 20 20 20-9 20-20c0-1.3-.1-2.7-.4-3.9z"/>'
        . '<path fill="#FF3D00" d="m6.3 14.7 6.6 4.8C14.7 15.1 19 12 24 12c3.1 0 5.8 1.2 8 3l5.7-5.7C34.3 6.1 29.3 4 24 4 16.3 4 9.7 8.3 6.3 14.7z"/>'
        . '<path fill="#4CAF50" d="M24 44c5.2 0 9.9-2 13.4-5.2l-6.2-5.2C29.2 35.1 26.7 36 24 36c-5.2 0-9.6-3.3-11.3-8l-6.5 5C9.5 39.6 16.2 44 24 44z"/>'
        . '<path fill="#1976D2" d="M43.6 20.1H42V20H24v8h11.3c-.8 2.2-2.2 4.2-4.1 5.6l6.2 5.2C36.9 39.2 44 34 44 24c0-1.3-.1-2.7-.4-3.9z"/></svg>';
}
function google_button_form(string $label, string $action = '/auth/google/mulai'): string {
    if (!google_login_enabled()) return '';
    return '<form method="post" action="' . e($action) . '" class="google-form">' . csrf_field()
        . '<button class="btn-google" type="submit">' . google_g_logo()
        . '<span>' . e($label) . '</span></button></form>';
}
function auth_divider(): string {
    return google_login_enabled() ? '<div class="auth-divider" role="separator"><span>atau dengan email</span></div>' : '';
}
function google_link_section(array $acc, bool $isAdmin = false): string {
    $identity = google_identity_for_account((int)$acc['id']);
    $title = $isAdmin ? 'Login Google admin' : 'Login Google';
    if ($identity) {
        $last = !empty($identity['last_login_at'])
            ? date('d M Y H:i', strtotime((string)$identity['last_login_at'])) . ' WIB'
            : 'belum pernah dipakai masuk';
        return '<div class="card"><h2>' . e($title) . '</h2>'
            . '<p class="muted">Sudah tertaut ke <strong>' . e($identity['email_snapshot'])
            . '</strong>. Terakhir dipakai: ' . e($last) . '. '
            . ($isAdmin
                ? 'Masuk Google tetap wajib verifikasi TOTP sebelum panel dibuka.'
                : (account_password_is_set($acc)
                    ? 'Masuk email dan kata sandi tetap bisa dipakai sebagai cadangan.'
                    : 'Akun ini belum punya kata sandi Mikhmon. Buat kata sandi pada kartu di bawah agar bisa masuk email dan melihat script router.'))
            . '</p></div>';
    }
    if (!google_login_enabled()) {
        if (!$isAdmin) return '';
        return '<div class="card"><h2>' . e($title) . '</h2>'
            . '<p class="muted">Belum aktif. Client ID dan client secret Google belum lengkap '
            . 'pada environment server, jadi tombol Google tidak tampil dan route Google menolak aman. '
            . 'Login kata sandi dan TOTP tetap berjalan.</p></div>';
    }
    return '<div class="card"><h2>' . e($title) . '</h2>'
        . '<p class="muted">Tautkan akun Google yang emailnya sama persis dengan '
        . '<strong>' . e($acc['email']) . '</strong>. Sesudah tertaut, Anda bisa masuk dengan Google. '
        . ($isAdmin
            ? 'Panel tetap hanya terbuka sesudah verifikasi TOTP.'
            : 'Masuk email dan kata sandi tetap bisa dipakai sebagai cadangan.')
        . '</p>'
        . google_button_form('Tautkan akun Google', '/auth/google/tautkan')
        . '</div>';
}
function google_reauth_purposes(): array {
    return ['buat_sandi', 'reveal_script', 'reveal_owner'];
}
function google_reauth_button(string $label, string $purpose): string {
    if (!google_login_enabled() || !in_array($purpose, google_reauth_purposes(), true)) return '';
    return '<form method="post" action="/auth/google/verifikasi-ulang" class="google-form">'
        . csrf_field()
        . '<input type="hidden" name="purpose" value="' . e($purpose) . '">'
        . '<button class="btn-google" type="submit">' . google_g_logo()
        . '<span>' . e($label) . '</span></button></form>';
}
function google_reauth_grant_set(array $acc, string $purpose): void {
    $_SESSION['google_reauth_grant_purpose'] = $purpose;
    $_SESSION['google_reauth_grant_account'] = (int)$acc['id'];
    $_SESSION['google_reauth_grant_version'] = (int)($acc['session_version'] ?? 1);
    $_SESSION['google_reauth_grant_until'] = time() + 300;
}
function google_reauth_grant_valid(array $acc, string $purpose): bool {
    return in_array($purpose, google_reauth_purposes(), true)
        && ($_SESSION['google_reauth_grant_purpose'] ?? '') === $purpose
        && (int)($_SESSION['google_reauth_grant_account'] ?? 0) === (int)$acc['id']
        && (int)($_SESSION['google_reauth_grant_version'] ?? -1)
            === (int)($acc['session_version'] ?? 1)
        && (int)($_SESSION['google_reauth_grant_until'] ?? 0) > time();
}
function google_reauth_grant_consume(array $acc, string $purpose): bool {
    $ok = google_reauth_grant_valid($acc, $purpose);
    unset($_SESSION['google_reauth_grant_purpose'],
        $_SESSION['google_reauth_grant_account'],
        $_SESSION['google_reauth_grant_version'],
        $_SESSION['google_reauth_grant_until']);
    return $ok;
}
function google_unavailable(): never {
    http_response_code(503);
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    layout('Login Google belum aktif',
        '<div class="card form-narrow"><h1>Login Google belum aktif</h1>'
        . '<p class="muted">Login Google belum diaktifkan pada server ini. '
        . 'Silakan masuk dengan email dan kata sandi.</p>'
        . '<p><a class="btn" href="/masuk">Masuk dengan email</a></p></div>',
        account());
    exit;
}
function require_admin_full(): array {
    $preflight = admin_access_preflight_error();
    if ($preflight !== null) {
        http_response_code(503);
        exit($preflight);
    }
    $acc = account();
    if (!$acc) {
        $pending = admin_pending_session();
        if ($pending) redirect(admin_pending_redirect_path($pending[1]));
        redirect('/masuk');
    }
    if ($acc['role'] !== 'admin') {
        http_response_code(403);
        exit('Halaman ini khusus admin Vandiza.');
    }
    return $acc;
}
function subscription_active(array $acc): bool {
    return $acc['role'] === 'admin'
        || (account_email_verified($acc)
            && strtotime((string)$acc['sub_until']) >= strtotime(date('Y-m-d')));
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
        $flash = '<div class="alert no-print ' . e($k) . '">' . e($m) . '</div>';
    }
    $nav = '';
    if ($acc && $acc['role'] === 'tenant' && account_email_verified($acc)) {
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
        ? '<a class="account-chip" href="/app/akun" title="Nama usaha Anda. Ubah di halaman Akun.">' . e($acc['business']) . '</a>'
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
        . '<link rel="icon" href="/favicon.ico" sizes="any">'
        . '<link rel="icon" href="/favicon-32.png" sizes="32x32" type="image/png">'
        . '<link rel="icon" href="/favicon-16.png" sizes="16x16" type="image/png">'
        . '<link rel="apple-touch-icon" href="/apple-touch-icon.png">'
        . '<link rel="manifest" href="/manifest.webmanifest">'
        . '<meta name="theme-color" content="#087ea4">'
        . '<link rel="stylesheet" href="/assets/app.css?v=' . e(app_version()) . '">'
        . '<script src="/assets/app.js?v=' . e(app_version()) . '"></script></head><body>'
        . '<header class="topbar"><a class="brand" href="/"><img class="brand-logo" src="/logo-mikhmon.png" alt="" width="38" height="38">'
        . '<span class="brand-text">MIKHMON<small>Online untuk operator hotspot</small></span></a>'
        . '<div class="spacer"></div>' . $authLinks . '</header>'
        . $main . $footer . '</body></html>';
}
function admin_step_up_section(array $acc, string $back = '', int $accountId = 0): string {
    if (admin_step_up_fresh($acc)) {
        return '<div class="alert ok">Konfirmasi kata sandi admin aktif sampai '
            . e(date('H:i', (int)$_SESSION['admin_step_up_until'])) . ' WIB. '
            . 'Aksi sensitif terbuka pada jendela ini. Rotasi god tetap meminta kata sandi segar'
            . (admin_access_mode() === 'totp' ? ' dan kode TOTP segar' : '') . '.</div>';
    }
    return '<div class="card"><h2>Konfirmasi kata sandi admin</h2>'
        . '<p class="muted">Aksi sensitif seperti menyetujui pembayaran, mengubah langganan, '
        . 'suspend, dan mengubah VPN pelanggan hanya bisa dilakukan sesudah konfirmasi kata sandi. '
        . 'Konfirmasi berlaku ' . (int)(admin_step_up_ttl_seconds() / 60) . ' menit untuk sesi ini.</p>'
        . '<form method="post" class="row">' . csrf_field()
        . ($back === 'detail' && $accountId > 0
            ? '<input type="hidden" name="back" value="detail">'
                . '<input type="hidden" name="account_id" value="' . $accountId . '">' : '')
        . '<input type="password" name="admin_password" required autocomplete="current-password" '
        . 'placeholder="Kata sandi admin" style="min-width:260px">'
        . '<button class="btn" name="action" value="admin_step_up">Konfirmasi</button></form></div>';
}
function require_login(): array {
    $acc = account();
    if (!$acc) redirect('/masuk');
    return $acc;
}
function require_tenant(bool $allowExpired = false): array {
    global $path;
    $acc = require_login();
    if ($acc['role'] === 'admin') redirect('/admin');
    // Akun belum terverifikasi hanya boleh membuka halaman akun dan
    // bantuan. Trial, router, VPN, dan pembayaran tetap terkunci.
    if (!account_email_verified($acc)
        && !in_array($path, ['/app/akun', '/app/bantuan'], true)) {
        redirect('/verifikasi-email');
    }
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
        $preflight = admin_access_preflight_error();
        if ($preflight !== null) throw new RuntimeException($preflight);
        $ready = ['ok' => true, 'version' => app_version(), 'database' => 'ok', 'storage' => 'ok'];
        if (app_env() === 'production' && configured_own_ips() === []) {
            // Peringatan saja, bukan kegagalan readiness, agar deploy
            // lama yang sehat tidak langsung ditolak smoke. Isi
            // MIKHMON_OWN_IPS dengan IP publik dan internal host agar
            // tujuan router ke host sendiri ditolak. Nilai IP tidak
            // pernah ditampilkan di sini.
            $ready['warnings'] = ['MIKHMON_OWN_IPS kosong atau tidak valid pada production, isi IP publik dan internal host sendiri.'];
        }
        header('Content-Type: application/json');
        echo json_encode($ready);
    } catch (Throwable $ex) {
        http_response_code(503);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false]);
    }
    exit;
}

// ---------- Halaman publik ----------
if ($path === '/' && in_array($method, ['GET','HEAD'], true)) {
    $body = '<section class="landing-hero"><div class="landing-copy">'
        . '<p class="landing-kicker"><img src="/logo-mikhmon.png" alt="" width="28" height="28"> Mikhmon Online oleh Vandiza Tech</p>'
        . '<h1>Voucher hotspot beres dari HP, tanpa PC menyala terus</h1>'
        . '<p class="landing-lead">Buat voucher, atur profil dan user hotspot, cetak kartu, lalu baca laporan penjualan dari satu panel yang familiar untuk operator Mikhmon.</p>'
        . '<p class="landing-actions"><a class="btn landing-cta" href="/daftar">Coba gratis full 1 bulan</a> <a class="btn ghost landing-cta" href="/panduan">Lihat cara mulai</a></p>'
        . '<ul class="landing-points"><li>Satu router pada masa coba</li><li>Masuk dengan Google atau email</li><li>Tanpa kartu kredit</li></ul>'
        . '</div><div class="operator-panel" aria-label="Contoh tampilan panel operator">'
        . '<div class="operator-head"><span><img src="/logo-mikhmon.png" alt="" width="24" height="24"> Panel operator</span><span class="status-pill">Contoh tampilan</span></div>'
        . '<div class="operator-menu"><span class="active">Dashboard</span><span>Hotspot Active</span><span>Generate Voucher</span><span>Laporan Penjualan</span></div>'
        . '<div class="voucher-preview"><div><small>Voucher hotspot</small><strong>Profil 1 hari</strong><span>Harga dan masa aktif mengikuti profil Anda</span></div><div class="voucher-code">KODE<br>VOUCHER</div></div>'
        . '<div class="operator-rows"><div><span>User hotspot</span><strong>Terhubung ke router Anda</strong></div><div><span>Laporan</span><strong>Penjualan tercatat per batch</strong></div><div><span>Tema</span><strong>Voucher dan login bisa dipilih</strong></div></div>'
        . '</div></section>'
        . '<section class="landing-section"><div class="section-head"><h2>Pekerjaan harian operator, tetap familiar</h2><p>Menu dan alurnya mengikuti kebiasaan Mikhmon, lalu dirapikan untuk dipakai online dari mana saja.</p></div>'
        . '<div class="work-grid">'
        . '<article><h3>Generate dan cetak voucher</h3><p>Buat voucher per profil dan batch, pilih tema kartu, lalu cetak untuk dijual di loket atau dibagikan ke pelanggan.</p></article>'
        . '<article><h3>Pantau user yang aktif</h3><p>Lihat hotspot active, host, traffic, dan log dari panel yang sama, tanpa membuka banyak alat.</p></article>'
        . '<article><h3>Laporan penjualan jelas</h3><p>Penjualan voucher tercatat sehingga Anda tahu batch mana yang sudah laku dan berapa hasilnya.</p></article>'
        . '<article><h3>Data Anda terpisah</h3><p>Setiap pelanggan punya akses dan database sendiri. Pelanggan lain tidak bisa melihat router, voucher, dan laporan Anda.</p></article>'
        . '</div></section>'
        . '<section class="landing-section steps-section"><div class="section-head"><h2>Mulai dari satu router dulu</h2><p>Masa coba memang untuk membuktikan koneksi di jaringan Anda sendiri sebelum membayar.</p></div>'
        . '<ol class="start-steps"><li><strong>Daftar akun</strong><span>Masuk dengan Google atau email, lalu verifikasi email untuk memulai masa coba gratis full 1 bulan (30 hari).</span></li>'
        . '<li><strong>Hubungkan router</strong><span>Ikuti panduan, buat user API khusus, dan pertahankan port API yang sudah Anda pakai.</span></li>'
        . '<li><strong>Uji voucher nyata</strong><span>Buat profil dan voucher, lalu buktikan pelanggan bisa login dari jaringan Anda.</span></li></ol></section>'
        . '<section class="landing-section" id="harga"><div class="section-head"><h2>Harga sederhana per bulan</h2><p>Satu akun untuk satu router. Bayar lewat QRIS dengan total persis seperti pada order, jangan dibulatkan karena tiga digit terakhir adalah penanda order. Masa aktif bertambah sesudah pembayaran terverifikasi.</p></div>'
        . '<div class="pricing-grid">'
        . '<article class="price-card featured"><p class="plan-name">Standar</p><div class="price">Rp10.000<span> per bulan</span></div><ul><li>Satu router</li><li>Voucher dan user hotspot</li><li>Profil, batch, dan tema voucher</li><li>Tema login hotspot</li><li>Laporan penjualan</li></ul><a class="btn landing-cta" href="/daftar">Coba Standar gratis</a></article>'
        . '<article class="price-card"><p class="plan-name">Plus Remote</p><div class="price">Rp15.000<span> per bulan</span></div><ul><li>Semua fitur Standar</li><li>Akses owner ke Winbox router sendiri</li><li>Melalui VPN Remote</li></ul><p class="honest-note">Jalur Plus Remote sudah disiapkan, tetapi belum terbukti pada router fisik. Buktikan dulu pada router Anda selama masa coba sebelum mengandalkannya.</p><a class="btn ghost landing-cta" href="/daftar">Coba Plus Remote</a></article>'
        . '</div></section>'
        . '<section class="landing-close"><div><h2>Buktikan di router Anda sendiri</h2><p>Gratis full 1 bulan sesudah email terverifikasi. Bantuan dan verifikasi pembayaran pukul 08.00 sampai 21.00 WIB melalui support@vandiza.com.</p></div><a class="btn landing-cta" href="/daftar">Daftar dan mulai</a></section>';
    layout('Mikhmon Online', $body, account());
    exit;
}

if (in_array($method, ['GET','HEAD'], true) && ($publicPage = public_page($path)) !== null) {
    layout($publicPage[0], $publicPage[1], account());
    exit;
}

// ---------- Login Google ----------
if ($path === '/auth/google/mulai' || $path === '/auth/google/tautkan') {
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    if (!google_login_enabled()) google_unavailable();
    if ($method !== 'POST') {
        http_response_code(405);
        flash('Mulai login Google dari tombol pada halaman masuk.', 'err');
        redirect('/masuk');
    }
    check_csrf();
    $linkAccount = null;
    if ($path === '/auth/google/tautkan') {
        // Penautan hanya dari sesi penuh. Tenant belum terverifikasi
        // boleh menautkan karena ia sudah membuktikan kata sandi akun
        // yang sama, admin hanya boleh sesudah TOTP terpenuhi karena
        // account() menolak sesi admin yang faktor keduanya belum sah.
        $linkAccount = account();
        if (!$linkAccount) {
            flash('Masuk dulu dengan email dan kata sandi, lalu tautkan Google dari halaman akun.', 'err');
            redirect('/masuk');
        }
        if (!expensive_rate_allow('google-tautkan', (int)$linkAccount['id'], 10, 3600, 30, 3600)) {
            flash('Penautan Google sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
            redirect($linkAccount['role'] === 'admin' ? '/admin' : '/app/akun');
        }
    } else {
        $current = account();
        if ($current) {
            redirect($current['role'] === 'admin' ? '/admin' : '/app');
        }
        $pending = admin_pending_session();
        if ($pending) redirect(admin_pending_redirect_path($pending[1]));
        if (!rate_limit_allow([['google-mulai:ip:' . hash('sha256', client_ip()), 30, 3600]])) {
            flash('Login Google sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
            redirect('/masuk');
        }
    }
    redirect(google_oauth_begin_session($linkAccount));
}

if ($path === '/auth/google/verifikasi-ulang') {
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    if (!google_login_enabled()) google_unavailable();
    if ($method !== 'POST') {
        http_response_code(405);
        flash('Verifikasi Google ulang dimulai dari tombol pada halaman akun atau VPN Remote.', 'err');
        redirect('/app/akun');
    }
    check_csrf();
    $acc = account();
    $purpose = (string)($_POST['purpose'] ?? '');
    $back = $purpose === 'buat_sandi' ? '/app/akun' : '/app/remote';
    if (!$acc || ($acc['role'] ?? '') !== 'tenant'
        || !account_email_verified($acc)
        || !in_array($purpose, google_reauth_purposes(), true)
        || !google_identity_for_account((int)$acc['id'])) {
        flash('Verifikasi Google ulang hanya untuk akun tenant terverifikasi yang sudah tertaut Google.', 'err');
        redirect($acc ? $back : '/masuk');
    }
    if ($purpose === 'buat_sandi' && account_password_is_set($acc)) {
        flash('Akun ini sudah punya kata sandi Mikhmon. Ganti kata sandi memakai kata sandi sekarang.', 'err');
        redirect('/app/akun');
    }
    if (!expensive_rate_allow('google-reauth', (int)$acc['id'], 10, 3600, 30, 3600)) {
        flash('Verifikasi Google ulang sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
        redirect($back);
    }
    redirect(google_oauth_begin_session(null, [
        'account_id' => (int)$acc['id'],
        'session_version' => (int)($acc['session_version'] ?? 1),
        'purpose' => $purpose,
        'email' => (string)$acc['email'],
    ]));
}

if ($path === '/auth/google/callback') {
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    if (!google_login_enabled()) google_unavailable();
    if ($method !== 'GET') {
        http_response_code(405);
        exit('Permintaan ditolak.');
    }
    if (!rate_limit_allow([['google-callback:ip:' . hash('sha256', client_ip()), 60, 3600]])) {
        flash('Login Google sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
        redirect('/masuk');
    }
    $oauth = google_oauth_consume_session((string)($_GET['state'] ?? ''));
    $linkIntent = $oauth['link_intent'];
    $reauthIntent = $oauth['reauth_intent'] ?? null;
    $failRedirect = '/masuk';
    if ($reauthIntent) {
        $failRedirect = ($reauthIntent['purpose'] ?? '') === 'buat_sandi'
            ? '/app/akun' : '/app/remote';
    }
    if ($linkIntent) {
        $currentForRedirect = account();
        if ($currentForRedirect && (int)$currentForRedirect['id'] === (int)$linkIntent['account_id']) {
            $failRedirect = $currentForRedirect['role'] === 'admin' ? '/admin' : '/app/akun';
        }
    }
    if (!$oauth['ok']) {
        flash($oauth['message'], 'err');
        redirect($failRedirect);
    }
    if (isset($_GET['iss']) && (string)$_GET['iss'] !== 'https://accounts.google.com') {
        flash('Login Google belum berhasil. Coba lagi, atau masuk dengan email dan kata sandi.', 'err');
        redirect($failRedirect);
    }
    if (!empty($_GET['error'])) {
        flash((string)$_GET['error'] === 'access_denied'
            ? 'Login Google dibatalkan. Anda tetap bisa masuk dengan email dan kata sandi.'
            : 'Login Google belum berhasil. Coba lagi, atau masuk dengan email dan kata sandi.', 'err');
        redirect($failRedirect);
    }
    $exchange = google_exchange_code((string)($_GET['code'] ?? ''),
        $oauth['code_verifier'], $oauth['nonce']);
    if (!$exchange['ok'] || !$exchange['claims']) {
        flash($exchange['message'], 'err');
        redirect($failRedirect);
    }
    $claims = $exchange['claims'];
    if ($reauthIntent) {
        $current = account();
        $purpose = (string)($reauthIntent['purpose'] ?? '');
        $ok = $current
            && (int)$current['id'] === (int)$reauthIntent['account_id']
            && (int)($current['session_version'] ?? 1)
                === (int)$reauthIntent['session_version']
            && in_array($purpose, google_reauth_purposes(), true)
            && google_reauth_fresh_matches($current, $claims)
            && ($purpose !== 'buat_sandi' || !account_password_is_set($current));
        if (!$ok) {
            if ($current) {
                audit((int)$current['id'], 'google_reauth_gagal',
                    $purpose . ' ip ' . client_ip());
            }
            flash('Verifikasi Google segar belum diterima (Google tidak mengirim autentikasi baru dalam 5 menit terakhir atau akun berbeda). '
                . 'Agar tidak tertahan, Anda dapat membuat kata sandi Mikhmon lewat tautan email dari halaman Akun lalu gunakan kata sandi itu.', 'err');
            redirect($failRedirect);
        }
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        google_reauth_grant_set($current, $purpose);
        audit((int)$current['id'], 'google_reauth_berhasil',
            $purpose . ' ip ' . client_ip());
        flash($purpose === 'buat_sandi'
            ? 'Google terverifikasi segar. Buat kata sandi Mikhmon Anda pada formulir di bawah, berlaku 5 menit.'
            : 'Google terverifikasi segar. Tekan tombol tampilkan atau unduh sekarang, berlaku 5 menit dan hanya sekali pakai.');
        redirect($failRedirect);
    }
    if ($linkIntent) {
        $current = account();
        if (!$current || (int)$current['id'] !== (int)$linkIntent['account_id']
            || (int)($current['session_version'] ?? 1) !== (int)$linkIntent['session_version']) {
            flash('Sesi akun berubah. Masuk lagi dengan email dan kata sandi, lalu tautkan Google dari halaman akun.', 'err');
            redirect('/masuk');
        }
    } elseif (account()) {
        // Login Google biasa dimulai saat belum masuk. Bila sesi penuh
        // muncul di tengah jalan, jangan tukar akun diam diam.
        flash('Anda sudah masuk. Keluar dulu bila ingin masuk memakai akun Google lain.', 'err');
        redirect('/app');
    } elseif (google_account_would_be_new($claims)
        && !rate_limit_allow([['daftar:ip:' . hash('sha256', client_ip()), 5, 3600]])) {
        flash('Pendaftaran dari alamat ini sedang dibatasi. Coba lagi nanti.', 'err');
        redirect('/daftar');
    }
    $result = google_resolve_identity($claims, $linkIntent, client_ip());
    if (!$result['ok'] || !$result['account']) {
        flash($result['message'], 'err');
        redirect($failRedirect);
    }
    $acc = $result['account'];
    if ($linkIntent) {
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        flash($result['trial_started']
            ? 'Akun Google sudah tertaut, email terverifikasi, dan masa coba gratis full 1 bulan (30 hari) mulai berjalan.'
            : 'Akun Google sudah tertaut. Anda bisa masuk dengan Google atau email dan kata sandi.');
        redirect($acc['role'] === 'admin' ? '/admin' : '/app/akun');
    }
    if ($acc['role'] === 'admin') {
        $mode = admin_access_mode();
        if ($mode === 'totp') {
            if (admin_totp_is_active((int)$acc['id'])) {
                admin_pending_session_start($acc, 'verify',
                    admin_totp_verify_session_ttl_seconds());
                flash('Google terverifikasi. Masukkan kode TOTP untuk membuka panel admin.');
                redirect('/admin/verifikasi-totp');
            }
            admin_pending_session_start($acc, 'setup',
                admin_totp_setup_session_ttl_seconds(), 'awal');
            flash('Google terverifikasi. Aktifkan TOTP untuk membuka panel admin.');
            redirect('/admin/aktivasi-totp');
        }
        if ($mode !== 'off') {
            flash(admin_access_preflight_error()
                ?? 'Panel admin ditutup. Mode faktor kedua admin tidak valid pada environment server.', 'err');
            redirect('/masuk');
        }
        start_account_session($acc);
        central_db()->prepare("UPDATE accounts SET last_login_at=? WHERE id=?")
            ->execute([date('c'), (int)$acc['id']]);
        audit((int)$acc['id'], 'login', 'google mode_off_darurat');
        redirect('/admin');
    }
    start_account_session($acc);
    if ($result['action'] === 'daftar') {
        flash('Akun Mikhmon Anda sudah dibuat dan masa coba gratis full 1 bulan (30 hari) mulai berjalan. Selamat mencoba.');
    } elseif (!empty($result['credentials_revoked'])) {
        flash('Email terverifikasi lewat Google dan masa coba gratis full 1 bulan (30 hari) mulai berjalan. Demi keamanan kata sandi sebelum verifikasi dicabut dan sesi lama dikeluarkan. Masuk dengan Google, atau minta tautan reset bila ingin memakai kata sandi.');
    } elseif ($result['trial_started']) {
        flash('Email terverifikasi lewat Google dan masa coba gratis full 1 bulan (30 hari) mulai berjalan.');
    }
    redirect(account_email_verified($acc) ? '/app' : '/verifikasi-email');
}

if ($path === '/daftar') {
    if ($method === 'POST') {
        check_csrf();
        $ip = client_ip();
        if (!rate_limit_allow([['daftar:ip:' . hash('sha256', $ip), 5, 3600]])) {
            flash('Pendaftaran dari alamat ini sedang dibatasi. Coba lagi nanti.', 'err'); redirect('/daftar');
        }
        $name = trim((string)($_POST['name'] ?? ''));
        $business = trim((string)($_POST['business'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');
        $plan = ($_POST['plan'] ?? 'standar') === 'plus' ? 'plus' : 'standar';
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80
            || mb_strlen($business) < 2 || mb_strlen($business) > 80
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || (mb_strlen($pass) < 10 || strlen($pass) > 72)) {
            flash('Periksa kembali isian. Nama dan nama usaha 2 sampai 80 karakter, kata sandi 10 sampai 72 karakter.', 'err'); redirect('/daftar');
        }
        $db = central_db();
        $existing = account_by_email($email);
        if ($existing) {
            // Respons sama persis dengan pendaftaran baru agar email yang
            // sudah terdaftar tidak bisa ditebak. Pemilik email diberi
            // tahu lewat email, tidak ada akun baru dan tidak ada sesi.
            notify_duplicate_registration($existing, $ip);
            flash('Periksa kotak masuk email Anda. Bila pendaftaran bisa diproses, tautan verifikasi sudah dikirim dan berlaku 24 jam.');
            redirect('/verifikasi-email');
        }
        // Masa coba belum berjalan. sub_until diisi kemarin sebagai penanda
        // belum aktif, trial_started_at kosong, dan keduanya baru diisi
        // saat email terverifikasi.
        try {
            $db->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at,status) VALUES(?,?,?,?,?,?,?,?,?)")
                ->execute([$name, $business, $email, password_hash($pass, PASSWORD_DEFAULT), 'tenant', $plan,
                    date('Y-m-d', strtotime('-1 day')), date('c'), 'active']);
        } catch (PDOException $ex) {
            // Dua pendaftaran bersamaan dengan email sama, yang kalah
            // menerima respons yang sama seperti pendaftaran duplikat.
            $existing = account_by_email($email);
            if (!$existing) throw $ex;
            notify_duplicate_registration($existing, $ip);
            flash('Periksa kotak masuk email Anda. Bila pendaftaran bisa diproses, tautan verifikasi sudah dikirim dan berlaku 24 jam.');
            redirect('/verifikasi-email');
        }
        $id = (int)$db->lastInsertId();
        $tdb = tenant_db($id);
        setting_set($tdb, 'brand_name', $business);
        setting_set($tdb, 'voucher_theme', 'klasik-rapi');
        setting_set($tdb, 'hotspot_theme', 'terang-bersih');
        audit($id, 'daftar', $plan . ' menunggu verifikasi email');
        $account = account_by_id_auth($id);
        issue_email_verification($account, 'daftar');
        start_account_session($account);
        flash('Periksa kotak masuk email Anda. Bila pendaftaran bisa diproses, tautan verifikasi sudah dikirim dan berlaku 24 jam.');
        redirect('/verifikasi-email');
    }
    $body = '<div class="card form-narrow auth-card"><p class="auth-eyebrow">Mikhmon Online</p><h1>Buat akun operator</h1>'
        . '<p class="muted auth-sub">Gratis full 1 bulan untuk satu router, tanpa kartu kredit. Standar Rp10.000 per bulan, Plus Remote Rp15.000 per bulan.</p>'
        . google_button_form('Daftar dengan Google')
        . (google_login_enabled() ? '<p class="small muted auth-note">Email Google terverifikasi, masa coba langsung mulai.</p>' : '')
        . auth_divider()
        . '<form method="post" class="auth-form">' . csrf_field()
        . '<div class="field"><label for="daftar-name">Nama Anda</label><input id="daftar-name" name="name" required maxlength="80" autocomplete="name" placeholder="Nama operator"></div>'
        . '<div class="field"><label for="daftar-business">Nama usaha atau jaringan</label><input id="daftar-business" name="business" required maxlength="80" placeholder="Contoh: Net Sejahtera"></div>'
        . '<div class="field"><label for="daftar-email">Email aktif</label><input id="daftar-email" name="email" type="email" required autocomplete="email" placeholder="nama@email.com">'
        . '<p class="small muted">Tautan verifikasi dikirim ke email ini. Masa coba mulai sesudah email terverifikasi.</p></div>'
        . '<div class="field"><label for="daftar-password">Kata sandi</label><input id="daftar-password" name="password" type="password" required minlength="10" autocomplete="new-password" placeholder="Minimal 10 karakter"></div>'
        . '<div class="field"><label for="daftar-plan">Paket</label><select id="daftar-plan" name="plan"><option value="standar">Standar, Rp10.000 per bulan</option>'
        . '<option value="plus">Plus Remote, Rp15.000 per bulan</option></select></div>'
        . '<button class="btn auth-submit" type="submit">Buat akun saya</button></form>'
        . '<p class="small muted auth-legal">Dengan membuat akun, Anda menyetujui <a href="/syarat-layanan">syarat layanan</a> dan <a href="/privasi">kebijakan privasi</a> Mikhmon.</p>'
        . '<p class="auth-switch">Sudah punya akun? <a href="/masuk">Masuk di sini</a></p></div>';
    layout('Daftar', $body, account());
    exit;
}

if ($path === '/masuk') {
    if ($method === 'POST') {
        check_csrf();
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');
        // Semua cursor baca ditutup di dalam helper sebelum
        // password_verify. Snapshot baca yang tertahan selama verifikasi
        // membuat penulisan hasil login gagal SQLITE_BUSY_SNAPSHOT saat
        // login lain commit lebih dulu, terbukti pada uji beban
        // 27 Desember 2026.
        $counts = login_attempt_counts($email, client_ip(), time() - 900);
        $burstLimits = [
            ['masuk-burst-email:' . hash('sha256', $email), 10, 900],
            ['masuk-burst-ip:' . hash('sha256', client_ip()), 30, 900],
        ];
        if ($counts['email'] >= 5 || $counts['ip'] >= 20
            || !rate_limit_allow($burstLimits)) {
            flash('Terlalu banyak percobaan masuk. Tunggu 15 menit lalu coba lagi.', 'err'); redirect('/masuk');
        }
        $acc = account_by_email($email);
        $hash = $acc['pass_hash'] ?? '$2y$12$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        // Selalu jalankan password_verify sebelum memeriksa $acc agar waktu
        // respons email terdaftar dan tidak terdaftar seragam.
        $passwordOk = password_verify($pass, $hash);
        if (!$acc || !$passwordOk || ($acc['status'] ?? 'active') !== 'active') {
            login_record_failure($email, client_ip(),
                isset($acc['id']) ? (int)$acc['id'] : null);
            flash('Email atau kata sandi salah.', 'err'); redirect('/masuk');
        }
        // Kata sandi benar, catatan burst dikembalikan agar login sah
        // tidak menghabiskan jendela NAT bersama. Kegagalan di atas
        // tetap tercatat dan tetap mengunci penyerang.
        rate_limit_refund($burstLimits);
        if ($acc['role'] === 'admin') {
            $mode = admin_access_mode();
            if ($mode === 'totp') {
                // Kata sandi benar belum membuka panel. Admin yang TOTP
                // nya belum aktif masuk sesi terbatas aktivasi, admin
                // yang sudah aktif masuk sesi terbatas verifikasi 5
                // menit. Sesi penuh baru dibuat sesudah faktor kedua
                // terbukti.
                login_record_success($email, $acc, 'admin_login_kata_sandi',
                    'ip ' . client_ip(), false);
                if (admin_totp_is_active((int)$acc['id'])) {
                    admin_pending_session_start($acc, 'verify',
                        admin_totp_verify_session_ttl_seconds());
                    redirect('/admin/verifikasi-totp');
                }
                admin_pending_session_start($acc, 'setup',
                    admin_totp_setup_session_ttl_seconds(), 'awal');
                redirect('/admin/aktivasi-totp');
            }
            if ($mode !== 'off') {
                login_record_success($email, $acc, 'admin_totp_login_gagal',
                    'mode akses tidak valid ip ' . client_ip(), false);
                flash(admin_access_preflight_error()
                    ?? 'Panel admin ditutup. Mode faktor kedua admin tidak valid pada environment server.', 'err');
                redirect('/masuk');
            }
            login_record_success($email, $acc, 'login');
            start_account_session($acc);
            redirect('/admin');
        }
        login_record_success($email, $acc, 'login');
        start_account_session($acc);
        redirect(account_email_verified($acc) ? '/app' : '/verifikasi-email');
    }
    $pendingMasuk = admin_pending_session();
    if ($pendingMasuk && !account()) {
        redirect(admin_pending_redirect_path($pendingMasuk[1]));
    }
    $body = '<div class="card form-narrow auth-card"><p class="auth-eyebrow">Mikhmon Online</p><h1>Selamat datang kembali</h1>'
        . '<p class="muted auth-sub">Masuk untuk mengelola hotspot, voucher, dan router Anda.</p>'
        . google_button_form('Masuk dengan Google')
        . auth_divider()
        . '<form method="post" class="auth-form">' . csrf_field()
        . '<div class="field"><label for="masuk-email">Email</label><input id="masuk-email" name="email" type="email" required autocomplete="email" placeholder="nama@email.com"></div>'
        . '<div class="field"><div class="label-row"><label for="masuk-password">Kata sandi</label><a href="/lupa-kata-sandi">Lupa kata sandi?</a></div>'
        . '<input id="masuk-password" name="password" type="password" required autocomplete="current-password" placeholder="Kata sandi Anda"></div>'
        . '<button class="btn auth-submit" type="submit">Masuk</button></form>'
        . '<p class="auth-switch">Belum punya akun? <a href="/daftar">Daftar gratis full 1 bulan</a></p></div>';
    layout('Masuk', $body, account());
    exit;
}



// ---------- Faktor kedua admin TOTP ----------
if ($path === '/admin/aktivasi-totp') {
    admin_no_store_headers();
    $pending = admin_pending_session();
    if (!$pending || $pending[1] !== 'setup') {
        if (account()) redirect('/admin');
        redirect('/masuk');
    }
    [$acc, , $reason] = $pending;
    if ($method === 'POST') {
        check_csrf();
        $action = (string)($_POST['action'] ?? 'konfirmasi');
        if ($action === 'secret_baru') {
            $baru = admin_totp_begin_pending($acc, true);
            flash($baru['ok']
                ? 'Secret TOTP baru dibuat. Pindai QR baru ini, QR lama tidak berlaku.'
                : $baru['message'], $baru['ok'] ? 'ok' : 'err');
            redirect('/admin/aktivasi-totp');
        }
        $hasil = admin_totp_confirm_pending($acc, (string)($_POST['code'] ?? ''));
        if (!$hasil['ok']) {
            flash($hasil['message'], 'err');
            redirect('/admin/aktivasi-totp');
        }
        // Recovery codes hanya tampil sekali pada halaman berikutnya.
        // Selama menunggu pengakuan sudah disimpan, isinya disimpan
        // terenkripsi pada sesi server, bukan polos, dan panel belum
        // terbuka.
        $authAt = (int)($_SESSION['admin_pending_auth_at'] ?? time());
        $acc = account_by_id_auth((int)$acc['id']) ?? $acc;
        admin_pending_session_start($acc, 'recovery_ack',
            admin_recovery_ack_session_ttl_seconds(), 'aktivasi', $authAt, time());
        $_SESSION['admin_recovery_codes_enc'] = encrypt_secret(
            json_encode($hasil['recovery_codes'], JSON_UNESCAPED_SLASHES));
        flash('TOTP admin aktif. Simpan recovery codes berikut sekarang.');
        redirect('/admin/recovery-codes');
    }
    $pendingSecret = admin_totp_begin_pending($acc);
    if (!$pendingSecret['ok']) {
        $body = '<div class="card form-narrow"><h1>Aktivasi TOTP admin</h1>'
            . '<p class="muted">' . e($pendingSecret['message']) . '</p>'
            . '<form method="post" action="/keluar">' . csrf_field()
            . '<button class="btn ghost">Keluar</button></form></div>';
        layout('Aktivasi TOTP admin', $body, $acc);
        exit;
    }
    $secretGrouped = trim(chunk_split($pendingSecret['secret_base32'], 4, ' '));
    $intro = $reason === 'recovery'
        ? 'Recovery code diterima. Demi keamanan, aktivasi TOTP baru wajib selesai sebelum panel dibuka. '
            . 'Secret dan recovery codes lama digugurkan sesudah aktivasi baru ini terkonfirmasi.'
        : 'Kata sandi benar. Sebelum panel dibuka, aktifkan TOTP untuk akun admin ini.';
    $totpQr = '';
    try {
        $totpQr = '<p style="text-align:center">' . qr_svg($pendingSecret['otpauth_uri'], 220) . '</p>';
    } catch (Throwable $ex) {
        $totpQr = '<p class="muted small">QR terlalu panjang untuk email admin ini. Masukkan secret manual di bawah ke aplikasi authenticator Anda.</p>';
    }
    $body = '<div class="card form-narrow"><h1>Aktivasi TOTP admin</h1>'
        . '<p class="muted">' . e($intro) . '</p>'
        . '<p class="muted">Pindai QR ini dengan aplikasi authenticator, lalu masukkan kode 6 digit dari aplikasi. '
        . 'Secret berlaku sampai ' . e(date('H:i', $pendingSecret['expires_at'])) . ' WIB. '
        . 'Jangan kirim QR atau secret ini lewat chat dan jangan simpan tangkapan layarnya di tempat umum.</p>'
        . $totpQr
        . '<label>Secret manual bila QR tidak bisa dipindai</label>'
        . '<input value="' . e($secretGrouped) . '" readonly autocomplete="off" spellcheck="false">'
        . '<form method="post">' . csrf_field()
        . '<label>Kode TOTP 6 digit</label>'
        . '<input name="code" required inputmode="numeric" autocomplete="one-time-code" '
        . 'pattern="[0-9]{6}" maxlength="6" placeholder="123456">'
        . '<p><button class="btn" type="submit">Aktifkan TOTP</button></p></form>'
        . '<form method="post">' . csrf_field()
        . '<input type="hidden" name="action" value="secret_baru">'
        . '<p><button class="btn ghost small" type="submit">Buat secret baru</button></p></form>'
        . '<form method="post" action="/keluar">' . csrf_field()
        . '<button class="btn ghost small">Keluar</button></form></div>';
    layout('Aktivasi TOTP admin', $body, $acc);
    exit;
}

if ($path === '/admin/verifikasi-totp') {
    admin_no_store_headers();
    $pending = admin_pending_session();
    if (!$pending || $pending[1] !== 'verify') {
        if (account()) redirect('/admin');
        redirect('/masuk');
    }
    [$acc] = $pending;
    if ($method === 'POST') {
        check_csrf();
        $hasil = admin_totp_login_verify($acc, (string)($_POST['code'] ?? ''));
        if (!$hasil['ok']) {
            flash($hasil['message'], 'err');
            redirect('/admin/verifikasi-totp');
        }
        if ($hasil['kind'] === 'recovery') {
            $authAt = (int)($_SESSION['admin_pending_auth_at'] ?? time());
            admin_pending_session_start($acc, 'setup',
                admin_totp_setup_session_ttl_seconds(), 'recovery', $authAt);
            flash('Recovery code diterima dan sudah hangus. Aktifkan TOTP baru sebelum panel dibuka.');
            redirect('/admin/aktivasi-totp');
        }
        $authAt = (int)($_SESSION['admin_pending_auth_at'] ?? time());
        promote_admin_full_session($acc, time(), $authAt);
        audit((int)$acc['id'], 'login');
        redirect('/admin');
    }
    $body = '<div class="card form-narrow"><h1>Verifikasi TOTP admin</h1>'
        . '<p class="muted">Kata sandi benar. Masukkan kode 6 digit dari aplikasi authenticator. '
        . 'Halaman ini berlaku 5 menit sejak kata sandi dimasukkan.</p>'
        . '<form method="post">' . csrf_field()
        . '<label>Kode TOTP atau recovery code</label>'
        . '<input name="code" required autocomplete="one-time-code" spellcheck="false" '
        . 'placeholder="123456 atau XXXX-XXXX-XXXX">'
        . '<p class="small muted">Recovery code hanya bisa dipakai sekali. Sesudah recovery code diterima, '
        . 'aktivasi TOTP baru wajib selesai sebelum panel dibuka.</p>'
        . '<p><button class="btn" type="submit">Verifikasi</button></p></form>'
        . '<form method="post" action="/keluar">' . csrf_field()
        . '<button class="btn ghost small">Keluar</button></form></div>';
    layout('Verifikasi TOTP admin', $body, $acc);
    exit;
}

if ($path === '/admin/recovery-codes') {
    admin_no_store_headers();
    $pending = admin_pending_session();
    if (!$pending || $pending[1] !== 'recovery_ack') {
        if (account()) redirect('/admin');
        redirect('/masuk');
    }
    [$acc] = $pending;
    $codesJson = decrypt_secret((string)($_SESSION['admin_recovery_codes_enc'] ?? ''));
    $codes = json_decode($codesJson, true);
    if (!is_array($codes) || count($codes) !== 10) {
        admin_pending_session_clear();
        flash('Recovery codes tidak bisa ditampilkan lagi. Masuk lagi, lalu regenerasi recovery codes dari panel bila perlu.', 'err');
        redirect('/masuk');
    }
    if ($method === 'POST') {
        check_csrf();
        if (($_POST['sudah_disimpan'] ?? '') !== '1') {
            flash('Centang pengakuan sudah menyimpan recovery codes dulu.', 'err');
            redirect('/admin/recovery-codes');
        }
        $authAt = (int)($_SESSION['admin_pending_auth_at'] ?? time());
        $verifiedAt = (int)($_SESSION['admin_pending_totp_verified_at'] ?? time());
        promote_admin_full_session($acc, $verifiedAt, $authAt);
        audit((int)$acc['id'], 'login');
        flash('Recovery codes tersimpan. Panel admin terbuka.');
        redirect('/admin');
    }
    $list = '';
    foreach ($codes as $code) {
        $list .= '<li><code>' . e($code) . '</code></li>';
    }
    $body = '<div class="card form-narrow"><h1>Simpan recovery codes</h1>'
        . '<p class="muted">Sepuluh kode ini hanya ditampilkan sekali dan tidak bisa dilihat lagi. '
        . 'Simpan di password manager atau tempat aman lain yang terpisah dari kata sandi admin. '
        . 'Setiap kode hanya bisa dipakai sekali, dan pemakaiannya mewajibkan aktivasi TOTP baru. '
        . 'Jangan kirim kode ini lewat chat.</p>'
        . '<ol>' . $list . '</ol>'
        . '<form method="post">' . csrf_field()
        . '<label class="row"><input type="checkbox" name="sudah_disimpan" value="1" required> '
        . 'Saya sudah menyimpan recovery codes ini di tempat aman.</label>'
        . '<p><button class="btn" type="submit">Sudah disimpan, buka panel</button></p></form></div>';
    layout('Recovery codes admin', $body, $acc);
    exit;
}


if ($path === '/verifikasi-email') {
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    // Token hanya diterima lewat fragment tautan email lalu POST.
    // Token pada query string ditolak dan dibersihkan dari alamat,
    // karena query string tercatat pada access log server.
    if (isset($_GET['token'])) {
        flash('Tautan verifikasi itu tidak berlaku. Buka tautan terbaru dari email Anda, atau minta tautan baru di bawah ini.', 'err');
        redirect('/verifikasi-email');
    }
    $acc = account();
    $sessionVerified = $acc && account_email_verified($acc);
    if ($method === 'POST') {
        check_csrf();
        $action = (string)($_POST['action'] ?? '');
        $ip = client_ip();
        if ($action === 'konfirmasi') {
            if (!auth_rate_allow([['verif-konfirmasi-ip:' . $ip, 20, 3600]])) {
                flash('Terlalu banyak percobaan verifikasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/verifikasi-email');
            }
            $result = consume_email_verification((string)($_POST['token'] ?? ''),
                (string)($_POST['password'] ?? ''));
            if (!$result['ok']) {
                flash($result['message'] . ' Minta tautan baru di bawah ini.', 'err');
                redirect('/verifikasi-email');
            }
            flash($result['message']);
            if (!empty($result['password_set'])) {
                // Token email dan kata sandi baru membuktikan pemilik
                // kotak masuk pada browser ini. Sesi pra-verifikasi
                // mana pun, termasuk sesi pendaftar pertama, sudah
                // gugur lewat session_version.
                $fresh = account_by_id_auth((int)$result['account_id']);
                start_account_session($fresh);
                redirect('/app');
            }
            if (!empty($result['credentials_revoked'])) {
                // Kata sandi diacak dan tautan reset dikirim. Sesi
                // sekarang tidak diteruskan ke akun terverifikasi.
                $_SESSION = [];
                session_regenerate_id(true);
                $_SESSION['csrf'] = bin2hex(random_bytes(24));
                $_SESSION['created_at'] = time();
                flash($result['message']);
                redirect('/masuk');
            }
            if ($acc && (int)$acc['id'] === (int)$result['account_id']) {
                $fresh = account_by_id_auth((int)$acc['id']);
                start_account_session($fresh);
                redirect('/app');
            }
            if ($acc) {
                // Token milik akun lain, sesi sekarang dikeluarkan agar
                // tidak tercampur dengan akun yang baru terverifikasi.
                $_SESSION = [];
                session_regenerate_id(true);
                $_SESSION['csrf'] = bin2hex(random_bytes(24));
                $_SESSION['created_at'] = time();
                flash($result['message']);
            }
            redirect('/masuk');
        }
        // Kirim ulang selalu dijawab sama, terdaftar atau tidak, sudah
        // terverifikasi atau belum, kena batas laju atau tidak.
        $email = $acc ? (string)$acc['email'] : strtolower(trim((string)($_POST['email'] ?? '')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            request_email_verification_resend($email, $ip);
        }
        flash('Bila email terdaftar dan belum terverifikasi, tautan verifikasi baru sudah dikirim. Periksa kotak masuk dan folder spam.');
        redirect('/verifikasi-email');
    }
    $body = '<div class="card form-narrow"><h1>Verifikasi email Anda</h1>'
        . '<p class="muted">Masa coba gratis full 1 bulan (30 hari) mulai sesudah email terverifikasi. '
        . 'Sebelum itu, trial penuh, router nyata, VPN, dan pembayaran masih terkunci agar akun tidak disalahgunakan.</p>'
        . ($sessionVerified
            ? '<p>Email sesi yang sedang masuk, <strong>' . e($acc['email']) . '</strong>, sudah terverifikasi. '
                . 'Formulir di bawah hanya untuk memverifikasi akun lain dari tautan emailnya, dan sesi sekarang akan dikeluarkan sesudahnya.</p>'
            : ($acc ? '<p>Kami mengirim tautan verifikasi ke <strong>' . e($acc['email']) . '</strong>. '
                . 'Buka tautan itu dari email Anda, lalu tekan tombol verifikasi pada halaman yang terbuka.</p>' : ''))
        . '<form method="post">' . csrf_field()
        . '<input type="hidden" name="action" value="konfirmasi">'
        . '<label>Kode verifikasi dari tautan email</label>'
        . '<input name="token" value="" autocomplete="off" spellcheck="false" placeholder="Terisi otomatis dari tautan email">'
        . '<label for="verifikasi-password">Buat kata sandi baru</label>'
        . '<input id="verifikasi-password" name="password" type="password" required minlength="10" autocomplete="new-password" placeholder="Minimal 10 karakter">'
        . '<p class="small muted">Demi keamanan, kata sandi yang dibuat sebelum email terverifikasi dicabut saat verifikasi dan sesi lama dikeluarkan. Kata sandi baru ini yang dipakai masuk sesudahnya.</p>'
        . '<p><button class="btn" type="submit">Verifikasi email saya</button></p></form>'
        . '<h2>Belum menerima email?</h2>'
        . '<p class="muted">Periksa folder spam. Tautan berlaku 24 jam dan hanya bisa dipakai sekali. '
        . 'Meminta tautan baru akan menggugurkan tautan lama.</p>'
        . ($sessionVerified ? '' : '<form method="post">' . csrf_field()
        . '<input type="hidden" name="action" value="kirim_ulang">'
        . ($acc ? '' : '<label>Email akun</label><input name="email" type="email" required autocomplete="email">')
        . '<p><button class="btn ghost" type="submit">Kirim ulang tautan verifikasi</button></p></form>')
        . '<p class="small muted">Email Anda didaftarkan orang lain atau lupa kata sandi? '
        . '<a href="/lupa-kata-sandi">Reset kata sandi lewat email Anda</a>, reset yang berhasil juga memverifikasi email.</p>'
        . ($acc ? '<p class="small muted"><a href="/app/bantuan">Bantuan</a> · <a href="/app/akun">Akun saya</a></p>'
                : '<p class="small muted">Sudah terverifikasi? <a href="/masuk">Masuk di sini</a></p>')
        . '</div>';
    layout('Verifikasi email', $body, $acc);
    exit;
}

if ($path === '/lupa-kata-sandi') {
    if ($method === 'POST') {
        check_csrf();
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $ip = client_ip();
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            request_password_reset($email, $ip);
        }
        flash('Bila email terdaftar, tautan reset sudah dikirim. Periksa kotak masuk dan folder spam.');
        redirect('/lupa-kata-sandi');
    }
    $body = '<div class="card form-narrow"><h1>Lupa kata sandi</h1>'
        . '<p class="muted">Masukkan email akun. Bila terdaftar, kami kirim tautan reset yang berlaku 30 menit dan hanya bisa dipakai sekali.</p>'
        . '<form method="post">' . csrf_field()
        . '<label>Email</label><input name="email" type="email" required autocomplete="email">'
        . '<p><button class="btn" type="submit">Kirim tautan reset</button></p></form>'
        . '<p class="small muted"><a href="/masuk">Kembali masuk</a></p></div>';
    layout('Lupa kata sandi', $body, account());
    exit;
}

if ($path === '/reset-kata-sandi') {
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    // Token hanya diterima lewat fragment tautan email lalu POST,
    // tidak pernah lewat query string yang tercatat access log.
    if (isset($_GET['token'])) {
        flash('Tautan reset itu tidak berlaku. Minta tautan reset baru dari halaman lupa kata sandi.', 'err');
        redirect('/lupa-kata-sandi');
    }
    $token = (string)($_POST['token'] ?? '');
    if ($method === 'POST') {
        check_csrf();
        $ip = client_ip();
        if (!auth_rate_allow([['reset-konfirmasi-ip:' . hash('sha256', $ip), 20, 3600]])) {
            flash('Terlalu banyak percobaan reset. Tunggu sebentar lalu minta tautan baru.', 'err');
            redirect('/lupa-kata-sandi');
        }
        $pass = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['password_confirm'] ?? '');
        if ((mb_strlen($pass) < 10 || strlen($pass) > 72) || $pass !== $confirm) {
            // Render ulang langsung tanpa redirect agar token mentah tidak
            // pernah ditulis ke header HTTP Location.
            flash('Kata sandi baru 10 sampai 72 karakter dan harus sama pada kedua kolom.', 'err');
        } else {
            $result = consume_password_reset($token, $pass);
            if (!$result['ok']) {
                flash($result['message'], 'err');
                redirect('/lupa-kata-sandi');
            }
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
            $_SESSION['created_at'] = time();
            flash($result['message']);
            redirect('/masuk');
        }
    }
    $body = '<div class="card form-narrow"><h1>Buat kata sandi baru</h1>'
        . '<p class="muted">Sesudah kata sandi diganti, semua sesi masuk lain dikeluarkan. '
        . 'Bila email Anda belum terverifikasi, reset yang berhasil juga memverifikasi email dan memulai masa coba.</p>'
        . '<form method="post">' . csrf_field()
        . '<label>Kode reset dari tautan email</label>'
        . '<input name="token" value="' . e($token) . '" autocomplete="off" spellcheck="false" placeholder="Terisi otomatis dari tautan email">'
        . '<label>Kata sandi baru</label><input name="password" type="password" required minlength="10" autocomplete="new-password">'
        . '<label>Ulangi kata sandi baru</label><input name="password_confirm" type="password" required minlength="10" autocomplete="new-password">'
        . '<p><button class="btn" type="submit">Simpan kata sandi baru</button></p></form></div>';
    layout('Reset kata sandi', $body, account());
    exit;
}

if ($path === '/buat-kata-sandi') {
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    if (isset($_GET['token'])) {
        flash('Tautan buat kata sandi itu tidak berlaku. Minta tautan baru dari halaman Akun.', 'err');
        redirect('/masuk');
    }
    $token = (string)($_POST['token'] ?? '');
    if ($method === 'POST') {
        check_csrf();
        if (!auth_rate_allow([['buat-sandi-konfirmasi-ip:' . hash('sha256', client_ip()), 20, 3600]])) {
            flash('Terlalu banyak percobaan. Tunggu sebentar lalu minta tautan baru dari halaman Akun.', 'err');
            redirect('/masuk');
        }
        $pass = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['password_confirm'] ?? '');
        if ((mb_strlen($pass) < 10 || strlen($pass) > 72) || $pass !== $confirm) {
            flash('Kata sandi baru 10 sampai 72 karakter dan harus sama pada kedua kolom.', 'err');
        } else {
            $result = consume_password_setup($token, $pass);
            if (!$result['ok']) {
                flash($result['message'], 'err');
                redirect('/masuk');
            }
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
            $_SESSION['created_at'] = time();
            flash($result['message']);
            redirect('/masuk');
        }
    }
    $body = '<div class="card form-narrow"><h1>Buat kata sandi Mikhmon</h1>'
        . '<p class="muted">Tautan ini untuk akun terverifikasi yang belum punya kata sandi, contoh daftar Google. '
        . 'Login Google tetap tertaut. Sesudah kata sandi dibuat, semua sesi masuk lain dikeluarkan.</p>'
        . '<form method="post">' . csrf_field()
        . '<label>Kode dari tautan email</label>'
        . '<input name="token" value="' . e($token) . '" autocomplete="off" spellcheck="false" placeholder="Terisi otomatis dari tautan email">'
        . '<label>Kata sandi baru</label><input name="password" type="password" required minlength="10" autocomplete="new-password">'
        . '<label>Ulangi kata sandi baru</label><input name="password_confirm" type="password" required minlength="10" autocomplete="new-password">'
        . '<p><button class="btn" type="submit">Simpan kata sandi</button></p></form></div>';
    layout('Buat kata sandi Mikhmon', $body, account());
    exit;
}

if (($path === '/webhook/tripay' || $path === '/webhook/duitku') && $method === 'POST') {
    $raw = file_get_contents('php://input') ?: '';
    header('Content-Type: application/json');
    if (!rate_limit_allow([['webhook-ip:' . hash('sha256', client_ip()), 120, 300]])) {
        http_response_code(429); echo json_encode(['success' => false]); exit;
    }
    $notifyWebhookReview = static function (array $order, string $provider, string $provRef, string $reason): void {
        audit((int)$order['account_id'], 'payment_webhook_review', $provider . ' ' . $order['reference'] . ' ' . $reason);
        $adminEmail = envv('MIKHMON_ADMIN_EMAIL');
        if ($adminEmail !== '') {
            queue_email($adminEmail, 'Webhook pembayaran butuh pemeriksaan: ' . $order['reference'],
                "Webhook $provider bertanda tangan sah menerima status PAID untuk order {$order['reference']} "
                . "(ref $provRef) tetapi pelunasan otomatis ditolak: $reason\n"
                . "Status order saat ini: {$order['status']}. Periksa manual di panel admin.");
        }
    };
    if ($path === '/webhook/tripay') {
        $privateKey = envv('MIKHMON_TRIPAY_PRIVATE_KEY');
        $signature = (string)($_SERVER['HTTP_X_CALLBACK_SIGNATURE'] ?? '');
        $event = (string)($_SERVER['HTTP_X_CALLBACK_EVENT'] ?? '');
        $expected = hash_hmac('sha256', $raw, $privateKey);
        if ($privateKey === '' || !hash_equals($expected, $signature)) {
            http_response_code(403); echo json_encode(['success' => false]); exit;
        }
        if ($event !== '' && $event !== 'payment_status') {
            echo json_encode(['success' => true]); exit;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            http_response_code(400); echo json_encode(['success' => false]); exit;
        }
        $reference = is_string($data['merchant_ref'] ?? null) ? $data['merchant_ref'] : '';
        $status = strtoupper(is_string($data['status'] ?? null) ? $data['status'] : '');
        $amount = is_numeric($data['amount'] ?? null) ? (int)$data['amount'] : 0;
        $provRef = is_string($data['reference'] ?? null) ? $data['reference'] : '';
        $order = payment_order_by_reference($reference);
        if (!$order || ($order['provider'] ?? '') !== 'tripay' || $amount !== (int)$order['amount']) {
            http_response_code(422); echo json_encode(['success' => false]); exit;
        }
        $isNew = record_payment_event('tripay', 'tripay:' . ($provRef !== '' ? $provRef : $reference) . ':' . $status, $reference, $raw, $status);
        if (!$isNew) {
            echo json_encode(['success' => true]); exit;
        }
        if ($status === 'PAID') {
            $paid = mark_payment_paid($reference, 'tripay', $provRef);
            if (!$paid['ok']) {
                $notifyWebhookReview($order, 'tripay', $provRef, (string)($paid['message'] ?? 'gagal'));
                http_response_code(422); echo json_encode(['success' => false]); exit;
            }
        }
        echo json_encode(['success' => true]); exit;
    }
    $merchantCode = envv('MIKHMON_DUITKU_MERCHANT_CODE');
    $apiKey = envv('MIKHMON_DUITKU_API_KEY');
    $data = $_POST;
    if (!$data) {
        $decoded = json_decode($raw, true);
        $data = is_array($decoded) ? $decoded : [];
    }
    $reqMerchant = is_scalar($data['merchantCode'] ?? null) ? (string)$data['merchantCode'] : '';
    $reference = is_scalar($data['merchantOrderId'] ?? null) ? (string)$data['merchantOrderId'] : '';
    $amountRaw = is_scalar($data['amount'] ?? null) ? trim((string)$data['amount']) : '';
    $resultCode = is_scalar($data['resultCode'] ?? null) ? (string)$data['resultCode'] : '';
    $signature = is_scalar($data['signature'] ?? null) ? (string)$data['signature'] : '';
    $provRef = is_scalar($data['reference'] ?? null) ? (string)$data['reference'] : '';
    if ($merchantCode === '' || $apiKey === '' || $amountRaw === '' || !preg_match('/^\d+(?:\.00)?$/', $amountRaw)
        || ($reqMerchant !== '' && !hash_equals($merchantCode, $reqMerchant))) {
        http_response_code(403); echo json_encode(['success' => false]); exit;
    }
    $amount = (int)$amountRaw;
    $expectedHmac = hash_hmac('sha256', $merchantCode . $amountRaw . $reference, $apiKey);
    $expectedMd5 = md5($merchantCode . $amountRaw . $reference . $apiKey);
    if (!hash_equals($expectedHmac, $signature) && !hash_equals($expectedMd5, $signature)) {
        http_response_code(403); echo json_encode(['success' => false]); exit;
    }
    $order = payment_order_by_reference($reference);
    if (!$order || ($order['provider'] ?? '') !== 'duitku' || $amount !== (int)$order['amount']) {
        http_response_code(422); echo json_encode(['success' => false]); exit;
    }
    $isNew = record_payment_event('duitku', 'duitku:' . ($provRef !== '' ? $provRef : $reference) . ':' . $resultCode, $reference, $raw !== '' ? $raw : json_encode($data), $resultCode);
    if (!$isNew) {
        echo json_encode(['success' => true]); exit;
    }
    if ($resultCode === '00') {
        $paid = mark_payment_paid($reference, 'duitku', $provRef);
        if (!$paid['ok']) {
            $notifyWebhookReview($order, 'duitku', $provRef, (string)($paid['message'] ?? 'gagal'));
            http_response_code(422); echo json_encode(['success' => false]); exit;
        }
    }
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
    // Sesi terbatas aktivasi atau verifikasi TOTP tidak punya sesi penuh,
    // jadi berkas pembayaran admin tidak terbuka sebelum faktor kedua
    // terbukti. Pemeriksaan admin_second_factor_satisfied adalah lapisan
    // kedua untuk sesi lama yang bertemu perubahan mode.
    $acc = $path === '/admin/payment-file' ? require_admin_full() : require_login();
    if ($acc['role'] === 'admin' && !admin_second_factor_satisfied($acc)) {
        http_response_code(403); exit('Berkas tidak ditemukan.');
    }
    $reference = (string)($_GET['reference'] ?? '');
    $kind = (string)($_GET['kind'] ?? '');
    $order = payment_order_by_reference($reference);
    $allowed = $order && ($acc['role'] === 'admin'
        || ((int)$order['account_id'] === (int)$acc['id'] && account_email_verified($acc)));
    if (!$allowed || !in_array($kind, ['qr','proof'], true)) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
    if (!expensive_rate_allow('unduh-berkas-pembayaran', (int)$acc['id'], 120, 3600, 240, 3600)) {
        http_response_code(429); exit('Unduhan sedang dibatasi. Tunggu sebentar lalu coba lagi.');
    }
    if ($kind === 'qr') {
        // Satu QR statis merchant dari konfigurasi aman di luar folder
        // publik. Hanya pemilik order terbuka atau admin yang bisa melihat.
        $qrConfig = qris_static_config();
        $canSeeQr = $acc['role'] === 'admin'
            || in_array($order['status'], payment_open_statuses(), true);
        if (!$canSeeQr || !$qrConfig['ready']) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
        $file = basename($qrConfig['path']);
        $mime = $qrConfig['mime'];
        $full = $qrConfig['path'];
    } else {
        $file = $order['proof_file'] ?? '';
        $mime = $order['proof_mime'] ?? '';
        $full = payment_file_dir($kind) . '/' . basename((string)$file);
    }
    if (!$file || !is_file($full)) { http_response_code(404); exit('Berkas tidak ditemukan.'); }
    $safeRef = preg_replace('/[^A-Za-z0-9-]/', '', $reference);
    $isPdf = strtolower((string)$mime) === 'application/pdf';
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Type: ' . ($mime ?: 'application/octet-stream'));
    header('Content-Disposition: ' . ($isPdf ? 'attachment' : 'inline') . '; filename="pembayaran-' . $safeRef . ($isPdf ? '.pdf' : '') . '"');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: private, no-store');
    readfile($full);
    exit;
}

// ---------- Panel admin Vandiza ----------
if ($path === '/admin' || $path === '/admin/pelanggan') {
    admin_no_store_headers();
    $acc = require_admin_full();
    if ($method === 'POST') {
        check_csrf();
        $id = (int)($_POST['account_id'] ?? 0);
        $action = (string)($_POST['action'] ?? '');
        $backEarly = (($_POST['back'] ?? '') === 'detail' && $id > 0)
            ? '/admin/pelanggan?id=' . $id : '/admin';
        if ($action === 'admin_step_up') {
            if (!expensive_rate_allow('admin-konfirmasi', (int)$acc['id'], 10, 900, 20, 900)) {
                flash('Konfirmasi kata sandi admin sedang dibatasi. Tunggu 15 menit.', 'err');
                redirect($backEarly);
            }
            if (admin_step_up_confirm($acc, (string)($_POST['admin_password'] ?? ''))) {
                flash('Konfirmasi kata sandi admin aktif ' . (int)(admin_step_up_ttl_seconds() / 60) . ' menit.');
            } else {
                flash('Kata sandi admin salah.', 'err');
            }
            redirect($backEarly);
        }
        if ($action === 'admin_totp_regen_recovery') {
            // Regenerasi recovery meminta kata sandi segar dan kode TOTP
            // segar, lebih kuat dari jendela konfirmasi. Kode lama
            // digugurkan dan kode baru hanya tampil sekali sesudah
            // pengakuan sudah disimpan. Tidak ada tombol mematikan TOTP.
            $hasil = admin_totp_regenerate_recovery($acc,
                (string)($_POST['admin_password'] ?? ''),
                (string)($_POST['totp_code'] ?? ''));
            if (!$hasil['ok']) {
                flash($hasil['message'], 'err');
                redirect('/admin');
            }
            $authAt = (int)($_SESSION['auth_at'] ?? time());
            admin_pending_session_start($acc, 'recovery_ack',
                admin_recovery_ack_session_ttl_seconds(), 'regenerasi', $authAt, time());
            $_SESSION['admin_recovery_codes_enc'] = encrypt_secret(
                json_encode($hasil['recovery_codes'], JSON_UNESCAPED_SLASHES));
            flash('Recovery codes baru dibuat. Simpan sekarang, kode lama sudah tidak berlaku.');
            redirect('/admin/recovery-codes');
        }
        // Semua aksi admin lain adalah aksi sensitif. Tanpa konfirmasi
        // kata sandi yang masih segar, tidak ada yang dijalankan.
        if (!admin_step_up_fresh($acc)) {
            flash('Konfirmasi kata sandi admin dulu pada kartu konfirmasi, lalu ulangi aksinya.', 'err');
            redirect($backEarly);
        }
        if (!expensive_rate_allow('admin-aksi-sensitif', (int)$acc['id'], 120, 3600, 240, 3600)) {
            flash('Aksi admin sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
            redirect($backEarly);
        }
        if (in_array($action, ['payment_approve','payment_reject'], true)) {
            $reference = (string)($_POST['reference'] ?? '');
            if ($action === 'payment_approve') {
                $r = approve_manual_qris($reference, (int)$acc['id'], [
                    'merchant_txn_id' => (string)($_POST['merchant_txn_id'] ?? ''),
                    'matched_amount' => (string)($_POST['matched_amount'] ?? ''),
                    'matched_payer_name' => (string)($_POST['matched_payer_name'] ?? ''),
                    'matched_paid_at' => (string)($_POST['matched_paid_at'] ?? ''),
                    'note' => (string)($_POST['note'] ?? ''),
                    'expected_proof_hash' => (string)($_POST['expected_proof_hash'] ?? ''),
                    'expected_payer_name' => (string)($_POST['expected_payer_name'] ?? ''),
                ]);
            } else {
                $r = reject_payment($reference, (int)$acc['id'], (string)($_POST['reason'] ?? ''));
            }
            flash($r['message'], $r['ok'] ? 'ok' : 'err');
            try { vpn_reconcile_all(); } catch (Throwable $ex) { error_log('vpn reconcile: ' . $ex->getMessage()); }
            redirect('/admin');
        }
        if ($action === 'vpn_god') {
            if (!expensive_rate_allow('admin-rotasi-god', (int)$acc['id'], 5, 3600, 10, 3600)) {
                flash('Rotasi god sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/admin');
            }
            if (($_POST['god_confirm'] ?? '') !== '1') {
                flash('Rotasi god belum dijalankan. Centang persetujuan pemeriksaan sidik kunci baru dulu.', 'err');
                redirect('/admin');
            }
            if (!admin_password_fresh_confirm($acc, (string)($_POST['admin_password'] ?? ''),
                    (string)($_POST['totp_code'] ?? ''))) {
                flash(admin_access_mode() === 'totp'
                    ? 'Kata sandi admin atau kode TOTP segar salah. Rotasi god belum dijalankan.'
                    : 'Kata sandi admin salah. Rotasi god belum dijalankan.', 'err');
                redirect('/admin');
            }
            try {
                $godResult = vpn_set_god_public_key(
                    (string)($_POST['god_public_key'] ?? ''), (int)$acc['id']);
                flash('Kunci publik god VPN aktif. Sidik lama '
                    . ($godResult['old_fingerprint'] !== '' ? $godResult['old_fingerprint'] : 'belum ada')
                    . ', sidik baru ' . $godResult['new_fingerprint'] . '.');
            } catch (Throwable $ex) {
                error_log('vpn god: ' . $ex->getMessage());
                flash('God VPN belum aktif: ' . vpn_friendly_error_message($ex), 'err');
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
                    error_log('vpn admin: ' . $ex->getMessage());
                    flash('VPN belum terkonfirmasi agent: '
                        . vpn_friendly_error_message($ex), 'err');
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
        } elseif ($action === 'kirim_verifikasi') {
            $r = admin_send_customer_verification($id, (int)$acc['id']);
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
        layout('Detail Pelanggan', admin_step_up_section($acc, 'detail', (int)$customer['id']) . admin_customer_detail_section($customer), $acc);
        exit;
    }
    expire_payment_orders();
    $payments = central_db()->query("SELECT p.*, a.business, a.email FROM payment_orders p JOIN accounts a ON a.id=p.account_id ORDER BY CASE p.status WHEN 'manual_review' THEN 0 WHEN 'awaiting_verification' THEN 1 WHEN 'pending' THEN 2 ELSE 3 END, p.id DESC LIMIT 50")->fetchAll();
    $payRows = '';
    foreach ($payments as $pay) {
        $actions = '';
        if (in_array($pay['status'], payment_open_statuses(), true)) {
            if (!empty($pay['proof_file'])) {
                $actions .= '<p><a class="btn ghost small" target="_blank" rel="noopener noreferrer" href="/admin/payment-file?kind=proof&reference=' . e(urlencode($pay['reference'])) . '">Lihat bukti</a></p>'
                    . '<form method="post">' . csrf_field() . '<input type="hidden" name="reference" value="' . e($pay['reference']) . '">'
                    . '<input type="hidden" name="expected_proof_hash" value="' . e($pay['proof_hash'] ?? '') . '">'
                    . '<input type="hidden" name="expected_payer_name" value="' . e($pay['payer_name'] ?? '') . '">'
                    . '<label>ID transaksi merchant dari riwayat</label><input name="merchant_txn_id" required maxlength="80" autocomplete="off">'
                    . '<label>Nominal di riwayat merchant, ketik persis dari riwayat</label><input name="matched_amount" required inputmode="numeric" placeholder="Contoh ' . (int)$pay['amount'] . '">'
                    . '<label>Nama pembayar di riwayat merchant, ketik persis dari riwayat</label><input name="matched_payer_name" required maxlength="80" placeholder="Nama dari pelanggan: ' . e($pay['payer_name'] ?? '') . '">'
                    . '<label>Waktu transaksi di riwayat merchant</label><input name="matched_paid_at" type="datetime-local" required>'
                    . '<label>Catatan pemeriksaan, wajib bila nama tidak cocok</label><input name="note" maxlength="300">'
                    . '<button class="btn small" name="action" value="payment_approve">Sudah cocok, setujui</button></form>';
            } else {
                $actions .= '<p class="muted small">Menunggu pelanggan membayar total persis, mengisi nama pembayar, dan mengunggah bukti.</p>';
            }
            $actions .= '<form method="post">' . csrf_field() . '<input type="hidden" name="reference" value="' . e($pay['reference']) . '">'
                . '<input name="reason" placeholder="Alasan penolakan untuk pelanggan"><button class="btn ghost small" name="action" value="payment_reject">Tolak</button></form>';
        } else {
            $actions = e($pay['paid_at'] ? date('d M Y H:i', strtotime($pay['paid_at'])) . ' WIB' : ($pay['review_note'] ?? ''));
            if (!empty($pay['merchant_txn_id'])) {
                $actions .= '<br><span class="muted small">ID merchant ' . e($pay['merchant_txn_id']) . '</span>';
            }
        }
        $breakdown = rupiah((int)($pay['base_amount'] ?? $pay['amount']));
        if (!empty($pay['unique_code'])) {
            $breakdown .= ' + kode unik ' . rupiah((int)$pay['unique_code']);
        }
        $payRows .= '<tr><td><strong>' . e($pay['reference']) . '</strong><br><span class="muted small">' . e($pay['business']) . ' · ' . e($pay['email']) . '</span>'
            . (!empty($pay['payer_name']) ? '<br><span class="muted small">Nama pembayar: ' . e($pay['payer_name']) . '</span>' : '') . '</td>'
            . '<td>' . e(plan_label($pay['plan'])) . ' ' . (int)$pay['months'] . ' bulan<br><strong>' . rupiah((int)$pay['amount']) . '</strong>'
            . '<br><span class="muted small">' . $breakdown . '</span></td>'
            . '<td>' . e(payment_provider_label($pay['provider'])) . '<br><span class="badge">' . e(payment_status_label($pay['status'])) . '</span>'
            . (!empty($pay['expires_at']) && $pay['status'] === 'pending' ? '<br><span class="muted small">Berlaku sampai ' . e(date('d M Y H:i', strtotime($pay['expires_at']))) . ' WIB</span>' : '')
            . (!empty($pay['proof_uploaded_at']) ? '<br><span class="muted small">Bukti masuk ' . e(date('d M Y H:i', strtotime($pay['proof_uploaded_at']))) . ' WIB</span>' : '')
            . (!empty($pay['review_note']) && in_array($pay['status'], ['manual_review','rejected','awaiting_verification'], true) ? '<br><span class="muted small">' . e($pay['review_note']) . '</span>' : '') . '</td>'
            . '<td>' . $actions . '</td></tr>';
    }
    if (!$payRows) $payRows = '<tr><td colspan="4" class="muted">Belum ada order pembayaran.</td></tr>';
    $qrConfig = qris_static_config();
    $qrStatus = $qrConfig['ready']
        ? '<div class="alert ok">QRIS statis ShopeePay Merchant terpasang dari konfigurasi aman. Nama penerima yang ditampilkan ke pelanggan: ' . e($qrConfig['merchant_name']) . '. Kode unik karantina ' . qris_code_quarantine_days() . ' hari sesudah order tertutup.</div>'
        : '<div class="alert err">Berkas QRIS statis belum terpasang pada konfigurasi server. Pelanggan belum bisa membayar. Pasang berkas QR statis merchant di luar folder publik sesuai runbook, lalu muat ulang halaman ini.</div>';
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
    $godFingerprint = vpn_god_fingerprint();
    if (admin_access_mode() === 'totp') {
        $totpSection = '<div class="card"><h2>TOTP admin aktif</h2>'
            . '<p class="muted">Faktor kedua admin aktif untuk sesi ini. Recovery codes tersisa '
            . admin_recovery_codes_remaining((int)$acc['id']) . ' dari 10. '
            . 'Regenerasi menggugurkan semua recovery codes lama dan menampilkan sepuluh kode baru sekali. '
            . 'TOTP tidak bisa dimatikan dari panel.</p>'
            . '<form method="post">' . csrf_field()
            . '<label>Kata sandi admin, wajib segar untuk regenerasi recovery</label>'
            . '<input type="password" name="admin_password" required autocomplete="current-password" style="min-width:260px">'
            . '<label>Kode TOTP segar</label>'
            . '<input name="totp_code" required inputmode="numeric" autocomplete="one-time-code" '
            . 'pattern="[0-9]{6}" maxlength="6" placeholder="123456" style="min-width:160px">'
            . '<p><button class="btn ghost" name="action" value="admin_totp_regen_recovery">'
            . 'Regenerasi recovery codes</button></p></form></div>';
    } else {
        $totpSection = '<div class="alert err">Faktor kedua admin belum aktif, mode off darurat sedang dipakai. '
            . 'Aktifkan MIKHMON_ADMIN_ACCESS_MODE=totp pada environment server sesudah staging tertutup lulus, '
            . 'lalu masuk lagi untuk aktivasi TOTP. Selama mode off, jaga kata sandi admin di password manager '
            . 'dan jangan pakai ulang di layanan lain.</div>';
    }
    $body = '<div class="page-head"><div><h1>Panel Admin Vandiza</h1><p class="muted">Kelola pelanggan, pembayaran, dan VPN tenant Mikhmon Online.</p></div></div>'
        . admin_step_up_section($acc)
        . $totpSection
        . google_link_section($acc, true)
        . admin_customers_section($_GET)
        . '<div class="card"><h2>Order pembayaran</h2>' . $qrStatus . '<p class="muted">Satu QRIS statis untuk semua order. Cocokkan nominal persis, nama pembayar, waktu, dan bukti terhadap riwayat ShopeePay Merchant sebelum menyetujui. Nominal tidak cocok masuk pemeriksaan manual dan tidak mengaktifkan masa aktif.</p><div class="table-wrap"><table><tr><th>Referensi</th><th>Paket dan total</th><th>Status</th><th>Aksi</th></tr>' . $payRows . '</table></div></div>'
        . '<div class="card"><h2>God VPN Vandiza</h2><p class="muted">God hanya Bagus, alamat 10.77.0.2, hanya Winbox dan API tiap router. Private key god tidak pernah masuk aplikasi. Status agent: ' . e($agentState['status'] ?? 'unknown') . ', versi terpasang ' . (int)($agentState['applied_version'] ?? 0) . '.</p>'
        . '<p>Sidik kunci god aktif: <strong>' . e($godFingerprint !== '' ? $godFingerprint : 'belum ada') . '</strong></p>'
        . '<p class="muted">Rotasi mengganti kunci lama dan memutus god lama sesudah agent mengonfirmasi. '
        . 'Periksa sidik kunci baru dari perangkat Bagus sendiri sebelum menyetujui. Audit mencatat sidik lama dan baru.</p>'
        . '<form method="post">' . csrf_field()
        . '<label>Kunci publik WireGuard god baru</label>'
        . '<input name="god_public_key" placeholder="Kunci publik WireGuard god baru" autocomplete="off" spellcheck="false" style="min-width:320px">'
        . '<label>Kata sandi admin, wajib segar untuk rotasi god</label>'
        . '<input type="password" name="admin_password" required autocomplete="current-password" style="min-width:260px">'
        . (admin_access_mode() === 'totp'
            ? '<label>Kode TOTP segar, wajib untuk rotasi god</label>'
                . '<input name="totp_code" required inputmode="numeric" autocomplete="one-time-code" '
                . 'pattern="[0-9]{6}" maxlength="6" placeholder="123456" style="min-width:160px">'
            : '')
        . '<label class="row"><input type="checkbox" name="god_confirm" value="1" required> '
        . 'Saya Bagus, sudah memeriksa kunci baru ini milik saya, dan setuju kunci god lama diganti.</label>'
        . '<p><button class="btn" name="action" value="vpn_god">Rotasi god</button></p></form></div>'
        . '<div class="card"><h2>VPN tenant</h2><div class="table-wrap"><table><tr><th>Pelanggan</th><th>Status dan alamat</th><th>Aksi</th></tr>' . $vpnRows . '</table></div></div>';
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
                    if (!expensive_rate_allow('uji-router', (int)$acc['id'], 10, 900, 30, 900)) {
                        flash('Uji koneksi router dibatasi. Tunggu 15 menit.', 'err'); redirect('/app/router');
                    }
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
                if (!expensive_rate_allow('sinkron-voucher', (int)$acc['id'], 30, 3600, 90, 3600)) {
                    flash('Sinkronisasi voucher sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                    redirect('/app/voucher');
                }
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
            if (!generate_voucher_rate_allow((int)$acc['id'], $qty)) {
                flash('Generate voucher sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/voucher');
            }
            $st = $db->prepare("SELECT * FROM profiles WHERE name=?"); $st->execute([$profileName]);
            $profile = $st->fetch();
            if (!$profile) { flash('Pilih profil dulu. Buat profil di menu Profil User.', 'err'); redirect('/app/voucher'); }
            $quota = subscription_active($acc) && account_has_paid((int)$acc['id']) ? 50000 : 1000;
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
            setting_set($db, 'brand_tagline', mb_substr(trim((string)($_POST['brand_tagline'] ?? '')), 0, 90));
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
        if ($path === '/app/tema-login/unduh'
            && !expensive_rate_allow('unduh-tema-login', (int)$acc['id'], 60, 3600, 120, 3600)) {
            http_response_code(429); exit('Unduhan sedang dibatasi. Tunggu sebentar lalu coba lagi.');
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
        $revealedScript = '';
        if ($method === 'POST') {
            check_csrf();
            $action = (string)($_POST['action'] ?? '');
            // Reveal script router dan konfigurasi owner memuat private
            // key. Sesi login saja tidak cukup, wajib kata sandi segar
            // pada aksi ini, langganan masih aktif, respons no-store,
            // dan setiap reveal tercatat di audit log.
            if (in_array($action, ['lihat_script', 'unduh_owner',
                    'lihat_script_google', 'unduh_owner_google'], true)) {
                $isOwnerReveal = str_starts_with($action, 'unduh_owner');
                $viaGoogle = str_ends_with($action, '_google');
                $revealPurpose = $isOwnerReveal ? 'reveal_owner' : 'reveal_script';
                if (!subscription_active($acc)) {
                    flash('Langganan Anda sudah berakhir. Perpanjang dulu untuk melihat script router atau mengunduh konfigurasi owner.', 'err');
                    redirect('/app/langganan');
                }
                if (!expensive_rate_allow('vpn-reveal', (int)$acc['id'], 10, 3600, 30, 3600)) {
                    flash('Permintaan melihat secret VPN sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                    redirect('/app/remote');
                }
                $revealOk = $viaGoogle
                    ? google_reauth_grant_consume($acc, $revealPurpose)
                    : account_password_fresh_confirm($acc,
                        (string)($_POST['reveal_password'] ?? ''), $action);
                if (!$revealOk) {
                    flash($viaGoogle
                        ? 'Verifikasi Google segar sudah kedaluwarsa atau sudah dipakai. Verifikasi Google lagi. Secret VPN tidak ditampilkan.'
                        : (account_password_is_set($acc)
                            ? 'Kata sandi salah. Secret VPN tidak ditampilkan.'
                            : 'Akun ini belum punya kata sandi Mikhmon. Verifikasi Google segar atau buat kata sandi dari halaman Akun. Secret VPN tidak ditampilkan.'), 'err');
                    redirect('/app/remote');
                }
                $revealMethod = $viaGoogle ? 'verifikasi Google segar' : 'kata sandi segar';
                header('Referrer-Policy: no-referrer');
                header('Cache-Control: no-store');
                header('Pragma: no-cache');
                if ($isOwnerReveal) {
                    $config = vpn_owner_config($acc);
                    if ($config === '') { http_response_code(404); exit('Konfigurasi owner belum ada.'); }
                    audit((int)$acc['id'], 'vpn_owner_config_unduh', 'reveal ' . $revealMethod . ' ip ' . client_ip());
                    header('Content-Type: text/plain; charset=utf-8');
                    header('Content-Disposition: attachment; filename="vandiza-mikhmon-owner.conf"');
                    echo $config;
                    exit;
                }
                $revealedScript = vpn_router_script($acc);
                if ($revealedScript === '') {
                    flash('Script router belum ada. Buat VPN router dulu.', 'err');
                    redirect('/app/remote');
                }
                audit((int)$acc['id'], 'vpn_router_script_reveal', 'reveal ' . $revealMethod . ' ip ' . client_ip());
                goto remote_render;
            }
            $vpnRateOk = in_array($action, ['cabut_router','cabut_owner'], true)
                ? expensive_rate_allow('vpn-cabut', (int)$acc['id'], 10, 3600, 30, 3600)
                : expensive_rate_allow('vpn-buat-rotasi', (int)$acc['id'], 10, 3600, 30, 3600);
            if (!$vpnRateOk) {
                flash('Aksi VPN sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/remote');
            }
            try {
                if ($action === 'buat_router' || $action === 'rotasi_router') {
                    $protocol = (($_POST['routeros'] ?? '7') === '6') ? 'openvpn' : 'wireguard';
                    $apiPort = max(1, min(65535, (int)($_POST['api_port'] ?? 8728)));
                    vpn_provision($acc, 'router', $protocol, $apiPort);
                    flash(account_password_is_set($acc)
                        ? 'VPN router aktif. Masukkan kata sandi Anda di bawah untuk melihat script, lalu salin ke Terminal Winbox.'
                        : 'VPN router aktif. Verifikasi Google segar di bawah untuk melihat script, atau buat kata sandi Mikhmon dari halaman Akun.');
                } elseif ($action === 'buat_owner' || $action === 'rotasi_owner') {
                    $allocation = vpn_allocation((int)$acc['id']);
                    vpn_provision($acc, 'owner', 'wireguard', (int)($allocation['api_port'] ?? 8728));
                    flash(account_password_is_set($acc)
                        ? 'VPN owner aktif. Masukkan kata sandi Anda untuk mengunduh konfigurasinya dan jaga seperti kata sandi.'
                        : 'VPN owner aktif. Verifikasi Google segar untuk mengunduh konfigurasinya, atau buat kata sandi Mikhmon dari halaman Akun.');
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
                error_log('vpn tenant: ' . $ex->getMessage());
                flash('VPN belum aktif: ' . vpn_friendly_error_message($ex), 'err');
            }
            redirect('/app/remote');
        }
        if (($_GET['unduh'] ?? '') === 'owner') {
            // Unduhan lama lewat GET ditutup. Konfigurasi owner memuat
            // private key, hanya keluar lewat POST kata sandi segar.
            flash('Konfirmasi kata sandi segar atau verifikasi Google segar pada formulir unduh konfigurasi owner di bawah ini.', 'err');
            redirect('/app/remote');
        }
        remote_render:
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
            . '</table>' . (!empty($allocation['last_error'])
                ? '<p class="small muted">Catatan agent: '
                    . e(vpn_friendly_error_message(
                        new RuntimeException((string)$allocation['last_error'])))
                    . '</p>'
                : '') . '</div>'
            . '<div class="card"><h2>' . ($routerPeer ? 'Rotasi VPN router' : 'Buat VPN router') . '</h2>'
            . '<form method="post">' . csrf_field()
            . '<label>Versi RouterOS</label><select name="routeros"><option value="7">RouterOS 7, WireGuard</option><option value="6">RouterOS 6, OpenVPN</option></select>'
            . '<label>Port API MikroTik Anda</label><input name="api_port" type="number" min="1" max="65535" value="' . $apiPort . '">'
            . '<p class="small muted">Port custom Anda dipertahankan. Klik ini langsung membuat peer dan firewall di hub, script muncul sesudah agent mengonfirmasi.</p>'
            . '<p class="row"><button class="btn" name="action" value="' . ($routerPeer ? 'rotasi_router' : 'buat_router') . '">' . ($routerPeer ? 'Rotasi VPN router' : 'Buat VPN') . '</button>'
            . ($routerPeer ? '<button class="btn ghost" name="action" value="cabut_router">Cabut VPN router</button>' : '') . '</p></form></div>';
        if ($revealedScript !== '') {
            $body .= '<div class="card"><h2>Script router Anda</h2><p class="muted">Salin ke Terminal Winbox. Script ini memuat kunci privat router Anda, hanya untuk akun Anda, aman dijalankan ulang, dan jangan dibagikan.</p>'
                . '<textarea readonly rows="18" style="width:100%;font-family:monospace">' . e($revealedScript) . '</textarea></div>';
        } elseif ($routerPeer && subscription_active($acc)) {
            $body .= '<div class="card"><h2>Script router Anda</h2>';
            if (account_password_is_set($acc)) {
                $body .= '<p class="muted">Script memuat kunci privat router, jadi kata sandi akun wajib diisi ulang untuk melihatnya.</p>'
                    . '<form method="post" class="row">' . csrf_field()
                    . '<input type="password" name="reveal_password" required autocomplete="current-password" placeholder="Kata sandi akun" style="min-width:240px">'
                    . '<button class="btn ghost" name="action" value="lihat_script">Lihat script router</button></form>';
            } elseif (google_reauth_grant_valid($acc, 'reveal_script')) {
                $body .= '<p class="muted">Google sudah terverifikasi segar. Tampilkan script sekarang, kesempatan ini berlaku 5 menit dan hanya sekali pakai.</p>'
                    . '<form method="post">' . csrf_field()
                    . '<button class="btn" name="action" value="lihat_script_google">Lihat script router sekarang</button></form>';
            } else {
                $body .= '<p class="muted">Script memuat kunci privat router. Akun Google Anda belum punya kata sandi Mikhmon, jadi verifikasi Google segar untuk melihatnya, atau buat kata sandi dari halaman Akun.</p>'
                    . (google_identity_for_account((int)$acc['id']) && google_login_enabled()
                        ? google_reauth_button('Verifikasi Google untuk lihat script', 'reveal_script') : '')
                    . '<p><a class="btn ghost" href="/app/akun">Buat kata sandi Mikhmon</a></p>';
            }
            $body .= '</div>';
        } elseif ($routerPeer) {
            $body .= '<div class="card"><h2>Script router Anda</h2><p class="muted">Langganan Anda sudah berakhir, script router tidak ditampilkan. Perpanjang langganan untuk membuka lagi akses VPN Remote.</p></div>';
        }
        if (($acc['plan'] ?? '') === 'plus') {
            $body .= '<div class="card"><h2>VPN owner untuk Winbox</h2><p class="muted">Owner hanya boleh membuka Winbox dan API router Anda sendiri.</p>'
                . '<form method="post" class="row">' . csrf_field()
                . '<button class="btn" name="action" value="' . ($ownerPeer ? 'rotasi_owner' : 'buat_owner') . '">' . ($ownerPeer ? 'Rotasi VPN owner' : 'Buat VPN owner') . '</button>'
                . ($ownerPeer ? '<button class="btn ghost" name="action" value="cabut_owner">Cabut VPN owner</button>' : '')
                . '</form>'
                . ($ownerPeer && subscription_active($acc)
                    ? (account_password_is_set($acc)
                        ? '<p class="muted small">Konfigurasi memuat kunci privat owner, jadi kata sandi akun wajib diisi ulang untuk mengunduhnya.</p>'
                            . '<form method="post" class="row" data-download="1">' . csrf_field()
                            . '<input type="password" name="reveal_password" required autocomplete="current-password" placeholder="Kata sandi akun" style="min-width:240px">'
                            . '<button class="btn ghost" name="action" value="unduh_owner">Unduh konfigurasi WireGuard</button></form>'
                        : (google_reauth_grant_valid($acc, 'reveal_owner')
                            ? '<p class="muted small">Google sudah terverifikasi segar. Unduh konfigurasi sekarang, kesempatan ini berlaku 5 menit dan hanya sekali pakai.</p>'
                                . '<form method="post" data-download="1">' . csrf_field()
                                . '<button class="btn ghost" name="action" value="unduh_owner_google">Unduh konfigurasi WireGuard sekarang</button></form>'
                            : '<p class="muted small">Konfigurasi memuat kunci privat owner. Akun Google Anda belum punya kata sandi Mikhmon, jadi verifikasi Google segar untuk mengunduhnya, atau buat kata sandi dari halaman Akun.</p>'
                                . (google_identity_for_account((int)$acc['id']) && google_login_enabled()
                                    ? google_reauth_button('Verifikasi Google untuk unduh owner', 'reveal_owner') : '')
                                . '<p><a class="btn ghost" href="/app/akun">Buat kata sandi Mikhmon</a></p>'))
                    : ($ownerPeer ? '<p class="muted small">Langganan Anda sudah berakhir, konfigurasi owner tidak bisa diunduh. Perpanjang langganan untuk membuka lagi.</p>' : ''))
                . '</div>';
        } else {
            $body .= '<div class="card"><h2>Plus Remote</h2><p class="muted">Paket Standar mendapat VPN router untuk API. VPN owner untuk Winbox tersedia di paket Plus Remote.</p></div>';
        }
        layout('VPN Remote', $body, $acc, '/app/remote');
        exit;
    }

    if ($path === '/app/akun') {
        if ($method === 'POST' && ($_POST['action'] ?? '') === 'nama_usaha') {
            check_csrf();
            $business = trim((string)($_POST['business'] ?? ''));
            $name = trim((string)($_POST['name'] ?? ''));
            if (mb_strlen($business) < 2 || mb_strlen($business) > 80
                || mb_strlen($name) < 2 || mb_strlen($name) > 80) {
                flash('Nama usaha dan nama operator minimal 2 karakter, maksimal 80 karakter.', 'err');
                redirect('/app/akun');
            }
            central_db()->prepare("UPDATE accounts SET business=?, name=? WHERE id=?")
                ->execute([$business, $name, (int)$acc['id']]);
            audit((int)$acc['id'], 'nama_usaha_diubah', $business);
            flash('Nama usaha sudah diubah menjadi ' . $business . '. Header dan halaman akun memakai nama ini.');
            redirect('/app/akun');
        }
        if ($method === 'POST' && ($_POST['action'] ?? '') === 'buat_sandi_email') {
            check_csrf();
            if (account_password_is_set($acc)) {
                flash('Akun ini sudah punya kata sandi Mikhmon.', 'err');
                redirect('/app/akun');
            }
            if (!expensive_rate_allow('buat-sandi-email', (int)$acc['id'], 5, 3600, 15, 3600)) {
                flash('Permintaan tautan buat kata sandi sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/akun');
            }
            $sent = issue_password_setup($acc);
            flash($sent
                ? 'Tautan buat kata sandi sudah dikirim ke email akun Anda, berlaku 30 menit. Login Google tetap tertaut.'
                : 'Tautan buat kata sandi belum bisa dikirim. Pastikan email akun sudah terverifikasi, lalu coba lagi.',
                $sent ? 'ok' : 'err');
            redirect('/app/akun');
        }
        if ($method === 'POST' && ($_POST['action'] ?? '') === 'buat_sandi_google') {
            check_csrf();
            if (!expensive_rate_allow('buat-sandi-google', (int)$acc['id'], 10, 3600, 30, 3600)) {
                flash('Buat kata sandi sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/akun');
            }
            $new = (string)($_POST['new_password'] ?? '');
            $confirm = (string)($_POST['new_password_confirm'] ?? '');
            if (account_password_is_set($acc)) {
                flash('Akun ini sudah punya kata sandi Mikhmon.', 'err');
                redirect('/app/akun');
            }
            if ((mb_strlen($new) < 10 || strlen($new) > 72) || $new !== $confirm) {
                flash('Kata sandi baru 10 sampai 72 karakter dan harus sama pada kedua kolom.', 'err');
                redirect('/app/akun');
            }
            if (!google_reauth_grant_consume($acc, 'buat_sandi')) {
                flash('Verifikasi Google segar sudah kedaluwarsa atau sudah dipakai. Verifikasi Google lagi untuk membuat kata sandi.', 'err');
                redirect('/app/akun');
            }
            $newVersion = set_first_password_after_google_reauth(
                (int)$acc['id'], $new, (int)($acc['session_version'] ?? 1));
            if ($newVersion === 0) {
                flash('Kata sandi belum bisa dibuat karena keadaan akun berubah. Muat ulang halaman Akun lalu coba lagi.', 'err');
                redirect('/app/akun');
            }
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
            $_SESSION['session_version'] = $newVersion;
            flash('Kata sandi Mikhmon sudah dibuat dan login Google tetap tertaut. Semua sesi masuk lain sudah dikeluarkan.');
            redirect('/app/akun');
        }
        if ($method === 'POST') {
            check_csrf();
            if (!account_password_is_set($acc)) {
                flash('Akun ini belum punya kata sandi Mikhmon. Buat kata sandi lewat verifikasi Google atau tautan email pada kartu di bawah.', 'err');
                redirect('/app/akun');
            }
            if (!expensive_rate_allow('ganti-kata-sandi', (int)$acc['id'], 10, 3600, 30, 3600)) {
                flash('Ganti kata sandi sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/akun');
            }
            $current = (string)($_POST['current_password'] ?? '');
            $new = (string)($_POST['new_password'] ?? '');
            $confirm = (string)($_POST['new_password_confirm'] ?? '');
            if (!password_verify($current, $acc['pass_hash']) || (mb_strlen($new) < 10 || strlen($new) > 72) || $new !== $confirm) {
                flash('Kata sandi sekarang salah, atau kata sandi baru kurang dari 10 karakter dan tidak sama.', 'err');
                redirect('/app/akun');
            }
            $newVersion = change_account_password((int)$acc['id'], $new);
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
            $_SESSION['session_version'] = $newVersion;
            flash('Kata sandi akun sudah diganti. Semua sesi masuk lain sudah dikeluarkan.');
            redirect('/app/akun');
        }
        $verified = account_email_verified($acc);
        $body = '<h1>Akun</h1><div class="card"><h2>' . e($acc['business']) . '</h2>'
            . '<p class="muted">' . e($acc['name']) . ' · ' . e($acc['email']) . '<br>Paket ' . e(plan_label($acc['plan']))
            . ($verified
                ? ', aktif sampai ' . e($acc['sub_until']) . '. Email sudah terverifikasi.'
                : '. Email belum terverifikasi, masa coba belum mulai.')
            . '</p>'
            . ($verified ? '' : '<p><a class="btn" href="/verifikasi-email">Verifikasi email saya</a></p>')
            . '<form method="post" class="auth-form" style="margin-top:18px">' . csrf_field()
            . '<input type="hidden" name="action" value="nama_usaha">'
            . '<div class="field"><label for="akun-business">Nama usaha atau jaringan</label>'
            . '<input id="akun-business" name="business" required maxlength="80" value="' . e($acc['business']) . '">'
            . '<p class="small muted">Nama ini tampil di header. Saat daftar Google, nama awal diambil dari nama akun Google Anda dan bisa diganti di sini.</p></div>'
            . '<div class="field"><label for="akun-name">Nama operator</label>'
            . '<input id="akun-name" name="name" required maxlength="80" autocomplete="name" value="' . e($acc['name']) . '"></div>'
            . '<p><button class="btn">Simpan nama usaha</button></p></form>'
            . '</div>'
            . google_link_section($acc);
        if (!account_password_is_set($acc)) {
            $hasGoogle = google_identity_for_account((int)$acc['id']) !== null;
            $body .= '<div class="card form-narrow"><h2>Buat kata sandi Mikhmon</h2>'
                . '<p class="muted">Anda masuk dengan Google, jadi akun ini belum punya kata sandi Mikhmon. '
                . 'Kata sandi ini dipakai masuk email dan membuka script router atau konfigurasi owner yang memuat kunci privat. '
                . 'Login Google tetap tertaut.</p>';
            if (google_reauth_grant_valid($acc, 'buat_sandi')) {
                $body .= '<p class="muted">Google sudah terverifikasi segar. Buat kata sandi sekarang, kesempatan ini berlaku 5 menit.</p>'
                    . '<form method="post">' . csrf_field()
                    . '<input type="hidden" name="action" value="buat_sandi_google">'
                    . '<label>Kata sandi baru</label><input name="new_password" type="password" required minlength="10" autocomplete="new-password">'
                    . '<label>Ulangi kata sandi baru</label><input name="new_password_confirm" type="password" required minlength="10" autocomplete="new-password">'
                    . '<p><button class="btn">Simpan kata sandi</button></p></form>';
            } elseif ($hasGoogle && google_login_enabled()) {
                $body .= google_reauth_button('Verifikasi Google lalu buat kata sandi', 'buat_sandi');
            }
            $body .= '<form method="post" style="margin-top:14px">' . csrf_field()
                . '<input type="hidden" name="action" value="buat_sandi_email">'
                . '<p class="muted small">Atau kirim tautan buat kata sandi ke email akun Anda. Tautan berlaku 30 menit dan login Google tetap tertaut.</p>'
                . '<p><button class="btn ghost">Kirim tautan ke email saya</button></p></form></div>';
        } else {
            $body .= '<div class="card form-narrow"><h2>Ganti kata sandi</h2>'
                . '<p class="muted">Sesudah kata sandi diganti, semua sesi masuk lain akan dikeluarkan. Sesi ini tetap masuk.</p>'
                . '<form method="post">' . csrf_field()
                . '<label>Kata sandi sekarang</label><input name="current_password" type="password" required autocomplete="current-password">'
                . '<label>Kata sandi baru</label><input name="new_password" type="password" required minlength="10" autocomplete="new-password">'
                . '<label>Ulangi kata sandi baru</label><input name="new_password_confirm" type="password" required minlength="10" autocomplete="new-password">'
                . '<p><button class="btn">Simpan kata sandi baru</button></p></form></div>';
        }
        layout('Akun', $body, $acc, '/app/akun');
        exit;
    }

    if ($path === '/app/langganan') {
        if ($method === 'POST') {
            check_csrf();
            if (($_POST['action'] ?? '') === 'upload_proof') {
                if (!expensive_rate_allow('unggah-bukti-bayar', (int)$acc['id'], 10, 3600, 30, 3600)) {
                    flash('Unggah bukti sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                    redirect('/app/langganan');
                }
                $r = upload_payment_proof((string)($_POST['reference'] ?? ''), (int)$acc['id'],
                    $_FILES['proof'] ?? [], (string)($_POST['payer_name'] ?? ''));
                flash($r['message'], $r['ok'] ? 'ok' : 'err');
                redirect('/app/langganan');
            }
            if (!expensive_rate_allow('buat-order', (int)$acc['id'], 10, 3600, 30, 3600)) {
                flash('Pembuatan order sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'err');
                redirect('/app/langganan');
            }
            $plan = ($_POST['plan'] ?? 'standar') === 'plus' ? 'plus' : 'standar';
            $months = max(1, min(12, (int)($_POST['months'] ?? 1)));
            $order = create_payment_order($acc, $plan, $months);
            if (!empty($order['error'])) {
                flash((string)$order['error'], 'err');
                redirect('/app/langganan');
            }
            if (!empty($order['checkout_url']) && valid_gateway_checkout_url((string)$order['checkout_url'], (string)($order['provider'] ?? ''))) {
                redirect((string)$order['checkout_url']);
            }
            if (in_array($order['status'], ['awaiting_verification', 'manual_review'], true)) {
                flash('Order ' . $order['reference'] . ' sudah ada dan buktinya sedang diperiksa. Jangan membayar lagi untuk order ini.');
            } else {
                flash('Order ' . $order['reference'] . ' diterima. Transfer persis ' . rupiah((int)$order['amount'])
                    . ' lewat kode QRIS pada order Anda. Jangan dibulatkan, tiga digit terakhir adalah penanda order Anda. '
                    . 'Sesudah membayar, wajib isi nama pembayar dan unggah bukti bayar untuk verifikasi.');
            }
            redirect('/app/langganan');
        }
        expire_payment_orders();
        $active = subscription_active($acc);
        $qrConfig = qris_static_config();
        $st = central_db()->prepare("SELECT * FROM payment_orders WHERE account_id=? ORDER BY id DESC LIMIT 10");
        $st->execute([(int)$acc['id']]);
        $orderRows = '';
        foreach ($st->fetchAll() as $o) {
            $detail = '';
            if (!empty($o['checkout_url']) && $o['status'] === 'pending'
                && valid_gateway_checkout_url((string)$o['checkout_url'], (string)($o['provider'] ?? ''))) {
                $detail = '<a class="btn small" rel="noopener noreferrer" href="' . e($o['checkout_url']) . '">Bayar</a>';
            } elseif (in_array($o['status'], payment_open_statuses(), true)) {
                if ($o['status'] === 'manual_review') {
                    $detail .= '<p><strong>Pembayaran sedang diperiksa manual.</strong><br>'
                        . '<span class="muted small">Jangan membayar lagi untuk order ini. Bila bukti atau nama pembayar perlu diperbaiki, unggah ulang di bawah ini. Bantuan pukul 08.00 sampai 21.00 WIB.</span></p>';
                } elseif ($o['status'] === 'awaiting_verification') {
                    $detail .= '<p><strong>Bukti sudah diterima.</strong><br>'
                        . '<span class="muted small">Pembayaran diverifikasi pukul 08.00 sampai 21.00 WIB. Masa aktif bertambah sesudah pembayaran cocok.</span></p>';
                }
                if ($o['status'] !== 'pending') {
                    $detail .= '<p class="muted small">Total order ' . rupiah((int)$o['amount'])
                        . '. Kode QRIS disembunyikan sesudah bukti masuk agar tidak terjadi pembayaran dua kali.</p>';
                } elseif ($qrConfig['ready']) {
                    $detail .= '<p><strong>Pembayaran QRIS</strong><br>'
                        . '<span class="muted small">Harga paket ' . rupiah((int)($o['base_amount'] ?? $o['amount']))
                        . (!empty($o['unique_code']) ? ' ditambah kode unik ' . rupiah((int)$o['unique_code']) : '')
                        . '. Transfer persis <strong>' . rupiah((int)$o['amount']) . '</strong>. Jangan dibulatkan, tiga digit terakhir adalah penanda order Anda. '
                        . 'Periksa nama penerima ' . e($qrConfig['merchant_name']) . ' sebelum membayar'
                        . (!empty($o['expires_at']) && $o['status'] === 'pending'
                            ? '. Order berlaku sampai ' . e(date('d M Y H:i', strtotime($o['expires_at']))) . ' WIB' : '')
                        . '.</span></p>'
                        . '<img alt="Kode QRIS pembayaran" style="width:240px;max-width:100%;background:#fff;padding:8px;border-radius:12px" src="/app/langganan/file?kind=qr&reference=' . e(urlencode($o['reference'])) . '">';
                } else {
                    $detail .= '<p><strong>Kode pembayaran sedang disiapkan.</strong><br>'
                        . '<span class="muted small">Order sudah diterima dengan total persis ' . rupiah((int)$o['amount'])
                        . '. Jangan transfer sebelum kode QRIS muncul di halaman ini. Hubungi Vandiza Tech pukul 08.00 sampai 21.00 WIB bila kode belum muncul.</span></p>';
                }
                if (!empty($o['proof_file'])) {
                    $detail .= '<p><a target="_blank" rel="noopener noreferrer" href="/app/langganan/file?kind=proof&reference=' . e(urlencode($o['reference'])) . '">Lihat bukti yang diunggah</a>'
                        . (!empty($o['payer_name']) ? '<br><span class="muted small">Nama pembayar: ' . e($o['payer_name']) . '</span>' : '') . '</p>';
                }
                $detail .= '<form method="post" enctype="multipart/form-data">' . csrf_field()
                    . '<input type="hidden" name="action" value="upload_proof"><input type="hidden" name="reference" value="' . e($o['reference']) . '">'
                    . '<label>Nama pembayar persis seperti pada aplikasi pembayaran Anda</label>'
                    . '<input name="payer_name" required maxlength="80" value="' . e($o['payer_name'] ?? '') . '" autocomplete="name">'
                    . '<label>Wajib kirim bukti bayar untuk verifikasi, JPG PNG WebP atau PDF maksimal 5 MB</label>'
                    . '<input type="file" name="proof" accept="image/jpeg,image/png,image/webp,application/pdf" required>'
                    . '<button class="btn small">Kirim bukti bayar</button></form>';
            } elseif ($o['status'] === 'rejected') {
                $detail = e($o['review_note'] ?? 'Pembayaran ditolak.');
            } elseif ($o['status'] === 'expired') {
                $detail = '<span class="muted">Order kedaluwarsa. Buat order baru, jangan membayar total order lama.</span>';
            } else {
                $detail = e($o['paid_at'] ? date('d M Y H:i', strtotime($o['paid_at'])) . ' WIB' : '-');
            }
            $orderRows .= '<tr><td><strong>' . e($o['reference']) . '</strong><br><span class="muted small">' . e(payment_provider_label_customer($o['provider'])) . '</span></td>'
                . '<td>' . e(plan_label($o['plan'])) . ' ' . (int)$o['months'] . ' bulan</td>'
                . '<td><strong>' . rupiah((int)$o['amount']) . '</strong>'
                . (!empty($o['unique_code']) ? '<br><span class="muted small">' . rupiah((int)($o['base_amount'] ?? 0)) . ' + kode unik ' . rupiah((int)$o['unique_code']) . '</span>' : '')
                . '</td><td><span class="badge">' . e(payment_status_label($o['status'])) . '</span></td>'
                . '<td>' . $detail . '</td></tr>';
        }
        if (!$orderRows) $orderRows = '<tr><td colspan="5" class="muted">Belum ada order pembayaran.</td></tr>';
        $orderTable = '<div class="card"><h2>Order terakhir</h2><div class="table-wrap"><table><tr><th>Referensi</th><th>Paket</th><th>Total transfer persis</th><th>Status</th><th>Aksi</th></tr>' . $orderRows . '</table></div></div>';
        $body = '<h1>Langganan</h1>'
            . ($active
                ? '<div class="alert ok">Langganan Anda aktif sampai ' . e($acc['sub_until']) . '.</div>'
                : '<div class="alert err">Masa aktif Anda sudah berakhir pada ' . e($acc['sub_until']) . '. Akses aplikasi dikunci sampai langganan diperpanjang. Data Anda tetap aman dan tidak dihapus.</div>')
            . '<div class="grid">'
            . '<div class="card"><h2>Standar</h2><div class="price">Rp10.000<span class="small muted"> per bulan</span></div><p class="muted">Satu router, voucher, user hotspot, laporan, semua tema.</p></div>'
            . '<div class="card"><h2>Plus Remote</h2><div class="price">Rp15.000<span class="small muted"> per bulan</span></div><p class="muted">Semua fitur Standar, VPN router dan remote Winbox terisolasi per pelanggan.</p></div>'
            . '</div>'
            . '<div class="card"><h2>Masa gratis</h2><p class="muted">Akun baru mendapat gratis full 1 bulan (30 hari) sejak email terverifikasi. Tanggal akhir masa aktif Anda tampil di atas.</p></div>'
            . '<div class="card"><h2>Perpanjang atau ganti paket</h2><form method="post">' . csrf_field()
            . '<label>Paket</label><select name="plan"><option value="standar"' . ($acc['plan'] === 'standar' ? ' selected' : '') . '>Standar, Rp10.000 per bulan</option>'
            . '<option value="plus"' . ($acc['plan'] === 'plus' ? ' selected' : '') . '>Plus Remote, Rp15.000 per bulan</option></select>'
            . '<label>Durasi</label><select name="months"><option value="1">1 bulan</option><option value="3">3 bulan</option><option value="6">6 bulan</option><option value="12">12 bulan</option></select>'
            . '<p><button class="btn">Buat order pembayaran</button></p></form>'
            . '<p class="muted">Total order adalah harga paket ditambah kode unik Rp1 sampai Rp999. Transfer persis total itu dan jangan dibulatkan, tiga digit terakhir adalah penanda order Anda. Order berlaku 24 jam. Sesudah membayar, wajib isi nama pembayar dan unggah bukti bayar. Verifikasi pukul 08.00 sampai 21.00 WIB.</p></div>'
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
