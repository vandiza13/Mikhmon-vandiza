<?php
declare(strict_types=1);

/**
 * Verifikasi email pendaftaran, reset kata sandi, dan pencabutan sesi.
 *
 * Desain gerbang yang dipilih:
 * 1. Akun tenant baru belum terverifikasi dan masa coba belum berjalan.
 *    Akun seperti itu hanya boleh membuka halaman verifikasi, halaman
 *    akun, dan bantuan. Trial penuh, router nyata, VPN, dan pembayaran
 *    baru terbuka sesudah email terverifikasi.
 * 2. Masa coba gratis full 1 bulan (30 hari) mulai pada hari email terverifikasi, bukan hari
 *    pendaftaran, supaya pelanggan tidak kehilangan masa coba selagi
 *    menunggu email. Akun lama yang masa cobanya sudah pernah berjalan
 *    tidak mendapat masa coba kedua saat akhirnya memverifikasi email.
 * 3. Token verifikasi berlaku 24 jam, token reset berlaku 30 menit.
 *    Keduanya acak 32 byte, hanya hash SHA-256 yang disimpan, sekali
 *    pakai, dan token lama gugur begitu token baru diterbitkan.
 * 4. Tautan email menaruh token pada fragment URL, bukan query string,
 *    jadi token tidak ikut tercatat pada access log server. Halaman
 *    tujuan memindahkan token ke formulir lalu menghapusnya dari bilah
 *    alamat. Token baru dikonsumsi lewat POST, jadi pemindai tautan pada
 *    layanan email tidak menghabiskan token hanya dengan membuka tautan.
 * 5. Reset kata sandi yang berhasil juga membuktikan kepemilikan email,
 *    jadi akun yang belum terverifikasi ikut terverifikasi dan masa
 *    cobanya mulai saat itu. Ini juga jalan keluar bila email seseorang
 *    didaftarkan orang lain: pemilik email bisa mengambil alih akun
 *    lewat reset.
 * 6. Ganti atau reset kata sandi menaikkan session_version akun. Semua
 *    sesi lain yang masih memegang versi lama ditolak pada permintaan
 *    berikutnya. Sesi yang sedang mengganti kata sandi diperbarui ke
 *    versi baru dan tetap masuk.
 * 7. Anti account pre-hijacking. Kata sandi dan sesi yang dibuat sebelum
 *    email terverifikasi tidak dipercaya, karena pendaftar pertama bisa
 *    saja orang lain yang memakai email korban. Pada verifikasi pertama
 *    lewat tautan email atau klaim Google otomatis, kata sandi lama
 *    dicabut dan session_version naik dalam transaksi yang sama, jadi
 *    kata sandi dan sesi pendaftar pertama mati begitu pemilik email
 *    membuktikan kepemilikan kotak masuk. Pemilik membuat kata sandi
 *    baru pada formulir verifikasi, atau menerima tautan reset. Satu
 *    satunya pengecualian adalah penautan Google dari sesi yang sudah
 *    masuk kata sandi ke akun yang sama dengan email Google yang sama
 *    persis, karena pelaku membuktikan kata sandi dan kotak masuk
 *    sekaligus. Reset kata sandi juga pengecualian karena kata sandi
 *    baru baru saja dibuat pemilik kotak masuk.
 */

function email_verification_ttl_seconds(): int { return 24 * 3600; }
function password_reset_ttl_seconds(): int { return 30 * 60; }

function account_by_email(string $email): ?array {
    $st = central_db()->prepare("SELECT * FROM accounts WHERE email=?");
    $st->execute([strtolower(trim($email))]);
    $account = $st->fetch() ?: null;
    // Cursor SELECT yang belum ditutup menahan snapshot baca SQLite.
    // Bila koneksi yang sama kemudian menulis sesudah koneksi lain
    // commit, SQLite menolak upgrade lock dengan SQLITE_BUSY_SNAPSHOT
    // dan busy_timeout tidak menolong. Tutup cursor sebelum pemanggil
    // memverifikasi kata sandi atau menulis hasil login.
    $st->closeCursor();
    return $account;
}
function account_by_id_auth(int $id): ?array {
    $st = central_db()->prepare("SELECT * FROM accounts WHERE id=?");
    $st->execute([$id]);
    $account = $st->fetch() ?: null;
    $st->closeCursor();
    return $account;
}

/**
 * Hitung percobaan masuk gagal untuk batas laju login. Kedua cursor
 * ditutup sebelum kembali, jadi tidak ada snapshot baca yang tertahan
 * selama password_verify yang lama atau penulisan hasil login.
 *
 * @return array{email:int,ip:int}
 */
function login_attempt_counts(string $email, string $ip, int $since): array {
    $db = central_db();
    $st = $db->prepare("SELECT COUNT(*) c FROM login_attempts WHERE email=? AND at>?");
    $st->execute([$email, $since]);
    $emailCount = (int)($st->fetch()['c'] ?? 0);
    $st->closeCursor();
    $stIp = $db->prepare("SELECT COUNT(*) c FROM login_attempts WHERE ip=? AND at>?");
    $stIp->execute([$ip, $since]);
    $ipCount = (int)($stIp->fetch()['c'] ?? 0);
    $stIp->closeCursor();
    return ['email' => $emailCount, 'ip' => $ipCount];
}

/**
 * Catat hasil login dalam satu transaksi tulis. BEGIN IMMEDIATE
 * mengambil lock tulis di awal dan menunggu lewat busy_timeout bila
 * login lain sedang menulis, bukan gagal di tengah jalan. Audit ditulis
 * dalam transaksi yang sama agar tidak ada hasil login tanpa audit.
 */
function login_record_failure(string $email, string $ip, ?int $accountId): void {
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("INSERT INTO login_attempts(email,ip,at) VALUES(?,?,?)")
            ->execute([$email, $ip, time()]);
        $db->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
            ->execute([$accountId, 'login_gagal', mb_substr($email, 0, 500), date('c')]);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
}

function login_record_success(string $email, array $account, string $auditAction,
        string $auditDetail = '', bool $updateLastLogin = true): void {
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("DELETE FROM login_attempts WHERE email=?")->execute([$email]);
        if ($updateLastLogin) {
            $db->prepare("UPDATE accounts SET last_login_at=? WHERE id=?")
                ->execute([date('c'), (int)$account['id']]);
        }
        $db->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
            ->execute([(int)$account['id'], $auditAction,
                mb_substr($auditDetail, 0, 500), date('c')]);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
}

/**
 * Batas laju autentikasi. Kunci tidak pernah memuat email polos, email
 * di-hash lebih dulu oleh pemanggil. Pemeriksaan dan pencatatan atomik
 * lewat rate_limit_allow, dan catatan ini terpisah dari login_attempts
 * agar tidak ikut dihitung sebagai percobaan masuk gagal.
 */
function auth_rate_allow(array $limits): bool {
    return rate_limit_allow($limits);
}

/**
 * Konfirmasi kata sandi admin untuk aksi sensitif, model sudo.
 * Sesudah kata sandi benar, sesi admin yang sama boleh melakukan aksi
 * sensitif selama jendela singkat ini. Jendela terikat akun dan versi
 * sesi, jadi rotasi kata sandi atau pencabutan sesi ikut menggugurkannya.
 * Rotasi god VPN tidak cukup memakai jendela ini, formulirnya meminta
 * kata sandi segar setiap kali, ditambah kode TOTP segar pada mode totp.
 */
function admin_step_up_ttl_seconds(): int { return 600; }
function admin_step_up_fresh(array $admin): bool {
    return ($admin['role'] ?? '') === 'admin'
        && (int)($_SESSION['admin_step_up_account'] ?? 0) === (int)$admin['id']
        && (int)($_SESSION['admin_step_up_version'] ?? -1) === (int)($admin['session_version'] ?? 1)
        && (int)($_SESSION['admin_step_up_until'] ?? 0) > time()
        && admin_second_factor_satisfied($admin);
}
function admin_step_up_confirm(array $admin, string $password): bool {
    if (($admin['role'] ?? '') !== 'admin'
        || ($admin['status'] ?? 'active') !== 'active'
        || !password_verify($password, (string)$admin['pass_hash'])) {
        audit((int)($admin['id'] ?? 0) ?: null, 'admin_konfirmasi_gagal',
            'ip ' . client_ip());
        return false;
    }
    if (!admin_second_factor_satisfied($admin)) return false;
    $_SESSION['admin_step_up_account'] = (int)$admin['id'];
    $_SESSION['admin_step_up_version'] = (int)($admin['session_version'] ?? 1);
    $_SESSION['admin_step_up_until'] = time() + admin_step_up_ttl_seconds();
    audit((int)$admin['id'], 'admin_konfirmasi', 'ip ' . client_ip());
    return true;
}
/**
 * Konfirmasi kata sandi segar akun tenant untuk reveal secret, contoh
 * script router dan konfigurasi owner VPN yang memuat private key.
 * Sesi login saja tidak cukup, kata sandi wajib diisi ulang pada aksi
 * reveal itu sendiri. Kegagalan diaudit tanpa kata sandi, keberhasilan
 * diaudit pemanggil per jenis reveal agar jejaknya spesifik.
 */
function account_password_is_set(array $account): bool {
    return (int)($account['password_is_set'] ?? 1) === 1;
}
function account_password_fresh_confirm(array $account, string $password,
        string $purpose): bool {
    $ok = ($account['status'] ?? 'active') === 'active'
        && account_password_is_set($account)
        && $password !== ''
        && password_verify($password, (string)($account['pass_hash'] ?? ''));
    if (!$ok) {
        audit((int)($account['id'] ?? 0) ?: null, 'reveal_konfirmasi_gagal',
            $purpose . ' ip ' . client_ip());
    }
    return $ok;
}
function admin_password_fresh_confirm(array $admin, string $password,
        string $totpCode = '', ?int $now = null): bool {
    // Konfirmasi segar untuk rotasi god VPN. Kata sandi segar selalu
    // wajib. Pada mode totp kode TOTP segar juga wajib dan replay kode
    // yang sama ditolak lewat last_counter. Mode tidak valid gagal
    // tertutup. Kode tidak pernah masuk audit.
    $ok = ($admin['role'] ?? '') === 'admin'
        && ($admin['status'] ?? 'active') === 'active'
        && password_verify($password, (string)$admin['pass_hash'])
        && admin_second_factor_satisfied($admin);
    if ($ok && admin_access_mode() === 'totp') {
        $ok = admin_totp_verify_active($admin, $totpCode, 'god', $now)['ok'];
    } elseif ($ok && admin_access_mode() !== 'off') {
        $ok = false;
    }
    if (!$ok) {
        audit((int)($admin['id'] ?? 0) ?: null, 'admin_konfirmasi_gagal',
            'rotasi god ip ' . client_ip());
    }
    return $ok;
}

/**
 * Faktor kedua admin TOTP, keputusan Bagus 27 Desember 2026.
 *
 * Mode MIKHMON_ADMIN_ACCESS_MODE:
 * 1. totp adalah mode normal. Kata sandi benar hanya membuat sesi
 *    terbatas aktivasi atau verifikasi. Panel, berkas pembayaran admin,
 *    dan aksi admin baru terbuka sesudah TOTP atau recovery code
 *    terbukti dan, untuk recovery, sesudah aktivasi TOTP baru selesai.
 * 2. off hanya jalan darurat dari environment server. Kata sandi admin
 *    plus konfirmasi aksi sensitif yang berlaku. Jangan jadikan mode
 *    ini keadaan normal sesudah TOTP aktif.
 * 3. Mode lain gagal tertutup. Login admin dan panel tidak terbuka.
 *
 * Secret TOTP 20 byte acak disimpan terenkripsi AES-GCM lewat
 * encrypt_secret. Secret pending terenkripsi dan kedaluwarsa 10 menit.
 * Recovery codes 10 buah, sekali pakai, hanya hash HMAC dengan app_key
 * yang disimpan. TOTP mengikuti RFC 6238 SHA1, 6 digit, langkah 30
 * detik, jendela plus minus 1 langkah. Replay ditolak atomik karena
 * last_counter hanya boleh naik pada transaksi yang sama dengan
 * pemeriksaannya. Audit mencatat aktivasi, login berhasil dan gagal,
 * recovery dipakai, regenerasi, dan reset darurat, tanpa secret dan
 * tanpa kode apa pun.
 */
function admin_access_mode(): string {
    // Fail closed: environment kosong tidak pernah berarti off pada
    // production. Kosong pada production berarti mode normal totp,
    // admin wajib aktivasi atau verifikasi TOTP sebelum panel terbuka.
    // Di luar production kosong tetap off agar pengembangan lokal dan
    // test tidak terkunci. Mode off eksplisit pada production hanya
    // diterima sebagai darurat bila environment kedua
    // MIKHMON_ADMIN_ACCESS_EMERGENCY_OFF=1 juga dipasang dengan sengaja,
    // selain itu mode dianggap tidak valid dan panel admin tertutup.
    $raw = getenv('MIKHMON_ADMIN_ACCESS_MODE');
    $mode = strtolower(trim($raw === false ? '' : $raw));
    if ($mode === '') {
        return app_env() === 'production' ? 'totp' : 'off';
    }
    if ($mode === 'off' && app_env() === 'production'
        && envv('MIKHMON_ADMIN_ACCESS_EMERGENCY_OFF') !== '1') {
        return 'off-ditolak-production';
    }
    return $mode;
}
/**
 * Preflight konfigurasi faktor kedua admin. Null berarti siap.
 * Pesan galat menyebut environment yang harus diperbaiki, dipakai
 * halaman login admin, panel admin, dan /readyz agar deploy dengan
 * konfigurasi salah ketahuan sebelum admin terkunci tanpa penjelasan.
 */
function admin_access_preflight_error(): ?string {
    $mode = admin_access_mode();
    if ($mode === 'totp') return null;
    if ($mode === 'off' && app_env() !== 'production') return null;
    if ($mode === 'off') return null; // darurat production, dua environment
    if ($mode === 'off-ditolak-production') {
        return 'Panel admin ditutup. MIKHMON_ADMIN_ACCESS_MODE=off tidak '
            . 'diterima pada production. Isi totp untuk mode normal, atau '
            . 'pasang juga MIKHMON_ADMIN_ACCESS_EMERGENCY_OFF=1 hanya '
            . 'untuk darurat, lalu deploy ulang.';
    }
    return 'Panel admin ditutup. MIKHMON_ADMIN_ACCESS_MODE tidak valid. '
        . 'Isi totp untuk mode normal, lalu deploy ulang.';
}
function admin_second_factor_ready(): bool {
    return in_array(admin_access_mode(), ['off', 'totp'], true);
}
function admin_totp_pending_ttl_seconds(): int { return 600; }
function admin_totp_verify_session_ttl_seconds(): int { return 300; }
function admin_totp_setup_session_ttl_seconds(): int { return 600; }
function admin_recovery_ack_session_ttl_seconds(): int { return 600; }

function admin_totp_row(int $accountId): ?array {
    $st = central_db()->prepare("SELECT * FROM admin_totp WHERE account_id=?");
    $st->execute([$accountId]);
    return $st->fetch() ?: null;
}
function admin_totp_is_active(int $accountId): bool {
    $row = admin_totp_row($accountId);
    return $row !== null && !empty($row['secret_enc']) && !empty($row['activated_at']);
}
function admin_recovery_codes_remaining(int $accountId): int {
    $st = central_db()->prepare("SELECT COUNT(*) c FROM admin_recovery_codes
        WHERE account_id=? AND used_at IS NULL");
    $st->execute([$accountId]);
    return (int)$st->fetch()['c'];
}
function admin_second_factor_satisfied(array $admin): bool {
    if (($admin['role'] ?? '') !== 'admin'
        || ($admin['status'] ?? 'active') !== 'active') {
        return false;
    }
    $mode = admin_access_mode();
    if ($mode === 'off') return true;
    if ($mode !== 'totp') return false;
    $verifiedAt = (int)($_SESSION['admin_totp_verified_at'] ?? 0);
    return (int)($_SESSION['admin_totp_account'] ?? 0) === (int)$admin['id']
        && (int)($_SESSION['admin_totp_version'] ?? -1) === (int)($admin['session_version'] ?? 1)
        && $verifiedAt > time() - 43200
        && $verifiedAt <= time() + 60
        && empty($_SESSION['admin_pending_kind'])
        && admin_totp_is_active((int)$admin['id']);
}
function admin_totp_mark_session_verified(array $admin, ?int $now = null): void {
    $_SESSION['admin_totp_account'] = (int)$admin['id'];
    $_SESSION['admin_totp_version'] = (int)($admin['session_version'] ?? 1);
    $_SESSION['admin_totp_verified_at'] = $now ?? time();
}
function admin_totp_clear_session_verified(): void {
    unset($_SESSION['admin_totp_account'], $_SESSION['admin_totp_version'],
        $_SESSION['admin_totp_verified_at']);
}

/**
 * Sesi terbatas admin. Sesi ini sengaja tidak memakai account_id, jadi
 * require_login dan panel tidak pernah menganggapnya sesi penuh. Jenis
 * setup untuk aktivasi, verify untuk verifikasi sesudah kata sandi,
 * recovery_ack untuk menampilkan recovery codes sekali dan menunggu
 * pengakuan sudah disimpan sebelum panel dibuka.
 */
function admin_pending_session_start(array $admin, string $kind, int $ttl,
        string $reason = '', ?int $authAt = null, ?int $totpVerifiedAt = null): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
    $_SESSION['created_at'] = time();
    $_SESSION['last_seen'] = time();
    unset($_SESSION['account_id'], $_SESSION['session_version'], $_SESSION['auth_at'],
        $_SESSION['admin_step_up_account'], $_SESSION['admin_step_up_version'],
        $_SESSION['admin_step_up_until']);
    admin_totp_clear_session_verified();
    $_SESSION['admin_pending_account'] = (int)$admin['id'];
    $_SESSION['admin_pending_version'] = (int)($admin['session_version'] ?? 1);
    $_SESSION['admin_pending_kind'] = $kind;
    $_SESSION['admin_pending_reason'] = $reason;
    $_SESSION['admin_pending_until'] = time() + $ttl;
    $_SESSION['admin_pending_auth_at'] = $authAt ?? time();
    if ($totpVerifiedAt !== null) {
        $_SESSION['admin_pending_totp_verified_at'] = $totpVerifiedAt;
    } else {
        unset($_SESSION['admin_pending_totp_verified_at']);
    }
}
function admin_pending_session_clear(): void {
    unset($_SESSION['admin_pending_account'], $_SESSION['admin_pending_version'],
        $_SESSION['admin_pending_kind'], $_SESSION['admin_pending_reason'],
        $_SESSION['admin_pending_until'], $_SESSION['admin_pending_auth_at'],
        $_SESSION['admin_pending_totp_verified_at'],
        $_SESSION['admin_recovery_codes_enc']);
}
/** Mengembalikan [admin, kind, reason] atau null bila tidak berlaku. */
function admin_pending_session(): ?array {
    $kind = (string)($_SESSION['admin_pending_kind'] ?? '');
    if (!in_array($kind, ['setup', 'verify', 'recovery_ack'], true)
        || admin_access_mode() !== 'totp'
        || (int)($_SESSION['admin_pending_until'] ?? 0) <= time()) {
        if ($kind !== '') admin_pending_session_clear();
        return null;
    }
    $admin = account_by_id_auth((int)($_SESSION['admin_pending_account'] ?? 0));
    if (!$admin || ($admin['role'] ?? '') !== 'admin'
        || ($admin['status'] ?? 'active') !== 'active'
        || (int)($_SESSION['admin_pending_version'] ?? -1) !== (int)($admin['session_version'] ?? 1)) {
        admin_pending_session_clear();
        return null;
    }
    return [$admin, $kind, (string)($_SESSION['admin_pending_reason'] ?? '')];
}
function admin_pending_redirect_path(string $kind): string {
    return match ($kind) {
        'setup' => '/admin/aktivasi-totp',
        'verify' => '/admin/verifikasi-totp',
        'recovery_ack' => '/admin/recovery-codes',
        default => '/masuk',
    };
}

function admin_totp_base32_encode(string $raw): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = 0; $value = 0; $out = '';
    foreach (str_split($raw) as $char) {
        $value = ($value << 8) | ord($char);
        $bits += 8;
        while ($bits >= 5) {
            $bits -= 5;
            $out .= $alphabet[($value >> $bits) & 31];
        }
    }
    if ($bits > 0) $out .= $alphabet[($value << (5 - $bits)) & 31];
    return $out;
}
function admin_totp_base32_decode(string $encoded): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $encoded = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $encoded) ?? '');
    $bits = 0; $value = 0; $out = '';
    foreach (str_split($encoded) as $char) {
        $pos = strpos($alphabet, $char);
        if ($pos === false) return '';
        $value = ($value << 5) | $pos;
        $bits += 5;
        if ($bits >= 8) {
            $bits -= 8;
            $out .= chr(($value >> $bits) & 0xFF);
        }
    }
    return $out;
}
function admin_totp_code_at_counter(string $secretRaw, int $counter): string {
    $binaryCounter = pack('N2', intdiv($counter, 4294967296), $counter % 4294967296);
    $hash = hash_hmac('sha1', $binaryCounter, $secretRaw, true);
    $offset = ord($hash[19]) & 0x0F;
    $value = ((ord($hash[$offset]) & 0x7F) << 24)
        | (ord($hash[$offset + 1]) << 16)
        | (ord($hash[$offset + 2]) << 8)
        | ord($hash[$offset + 3]);
    return sprintf('%06d', $value % 1000000);
}
function admin_totp_code(string $secretRaw, ?int $now = null): string {
    return admin_totp_code_at_counter($secretRaw, intdiv($now ?? time(), 30));
}
/** Counter yang cocok pada jendela plus minus 1 langkah, atau null. */
function admin_totp_match_counter(string $secretRaw, string $code, ?int $now = null): ?int {
    $code = trim($code);
    if (!preg_match('/^\d{6}$/', $code) || $secretRaw === '') return null;
    $current = intdiv($now ?? time(), 30);
    foreach ([$current - 1, $current, $current + 1] as $counter) {
        if ($counter < 0) continue;
        if (hash_equals(admin_totp_code_at_counter($secretRaw, $counter), $code)) {
            return $counter;
        }
    }
    return null;
}
function admin_totp_otpauth_uri(array $admin, string $secretBase32): string {
    $issuer = 'Mikhmon Vandiza';
    return 'otpauth://totp/' . rawurlencode($issuer) . ':'
        . rawurlencode((string)$admin['email'])
        . '?secret=' . $secretBase32
        . '&issuer=' . rawurlencode($issuer)
        . '&algorithm=SHA1&digits=6&period=30';
}
function admin_totp_rate_allow(string $bucket, int $accountId): bool {
    return expensive_rate_allow($bucket, $accountId, 10, 900, 20, 900);
}
function admin_recovery_code_normalize(string $code): string {
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
}
function admin_recovery_code_hash(string $code): string {
    return hash_hmac('sha256', admin_recovery_code_normalize($code), app_key());
}
/** Sepuluh recovery codes baru. Nilai polos hanya untuk ditampilkan sekali. */
function admin_recovery_codes_generate(): array {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $codes = [];
    while (count($codes) < 10) {
        $raw = '';
        for ($i = 0; $i < 12; $i++) {
            $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $code = substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 4);
        if (!in_array($code, $codes, true)) $codes[] = $code;
    }
    return $codes;
}
function admin_recovery_codes_replace(PDO $db, int $accountId, array $codes): void {
    $db->prepare("DELETE FROM admin_recovery_codes WHERE account_id=?")
        ->execute([$accountId]);
    $insert = $db->prepare("INSERT INTO admin_recovery_codes(account_id,code_hash,created_at)
        VALUES(?,?,?)");
    foreach ($codes as $code) {
        $insert->execute([$accountId, admin_recovery_code_hash($code), date('c')]);
    }
}

/**
 * Siapkan secret pending untuk halaman aktivasi. Pending yang belum
 * kedaluwarsa dipakai lagi agar memuat ulang halaman tidak mengganti QR
 * yang baru dipindai. Secret baru hanya dibuat bila belum ada, sudah
 * kedaluwarsa, atau diminta eksplisit. Pemanggil HTTP wajib memastikan
 * sesi terbatas setup, fungsi ini tidak memberi akses panel apa pun.
 * Secret polos pada hasil hanya untuk QR dan entri manual halaman
 * no-store, jangan dicatat ke mana pun.
 */
function admin_totp_begin_pending(array $admin, bool $forceNew = false,
        ?int $now = null): array {
    $now ??= time();
    if (($admin['role'] ?? '') !== 'admin'
        || ($admin['status'] ?? 'active') !== 'active'
        || admin_access_mode() !== 'totp') {
        return ['ok' => false, 'message' => 'Aktivasi TOTP tidak tersedia.'];
    }
    $row = admin_totp_row((int)$admin['id']);
    if (!$forceNew && $row && !empty($row['pending_secret_enc'])
        && (int)($row['pending_expires_at'] ?? 0) > $now) {
        $secretRaw = decrypt_secret((string)$row['pending_secret_enc']);
        if (strlen($secretRaw) === 20) {
            $base32 = admin_totp_base32_encode($secretRaw);
            return ['ok' => true, 'secret_base32' => $base32,
                'otpauth_uri' => admin_totp_otpauth_uri($admin, $base32),
                'expires_at' => (int)$row['pending_expires_at']];
        }
    }
    if (!admin_totp_rate_allow('admin-totp-pending', (int)$admin['id'])) {
        audit((int)$admin['id'], 'admin_totp_pending_dibatasi', 'ip ' . client_ip());
        return ['ok' => false,
            'message' => 'Pembuatan secret TOTP sedang dibatasi. Tunggu 15 menit lalu coba lagi.'];
    }
    $secretRaw = random_bytes(20);
    $expiresAt = $now + admin_totp_pending_ttl_seconds();
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("INSERT INTO admin_totp(account_id,pending_secret_enc,pending_expires_at,created_at,updated_at)
            VALUES(?,?,?,?,?)
            ON CONFLICT(account_id) DO UPDATE SET
                pending_secret_enc=excluded.pending_secret_enc,
                pending_expires_at=excluded.pending_expires_at,
                updated_at=excluded.updated_at")
            ->execute([(int)$admin['id'], encrypt_secret($secretRaw), $expiresAt,
                date('c', $now), date('c', $now)]);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$admin['id'], 'admin_totp_pending_dibuat', 'ip ' . client_ip());
    $base32 = admin_totp_base32_encode($secretRaw);
    return ['ok' => true, 'secret_base32' => $base32,
        'otpauth_uri' => admin_totp_otpauth_uri($admin, $base32),
        'expires_at' => $expiresAt];
}

/**
 * Konfirmasi kode dari secret pending. Berhasil berarti secret pending
 * menjadi secret aktif, recovery codes lama digugurkan, sepuluh
 * recovery codes baru dibuat, dan counter kode aktivasi tercatat agar
 * kode yang sama tidak bisa dipakai lagi untuk masuk. Nilai polos
 * recovery codes pada hasil hanya untuk ditampilkan sekali.
 */
function admin_totp_confirm_pending(array $admin, string $code, ?int $now = null): array {
    $now ??= time();
    $fail = ['ok' => false,
        'message' => 'Kode TOTP salah atau secret aktivasi sudah kedaluwarsa. Periksa aplikasi authenticator lalu coba lagi.'];
    if (($admin['role'] ?? '') !== 'admin'
        || ($admin['status'] ?? 'active') !== 'active'
        || admin_access_mode() !== 'totp') {
        return $fail;
    }
    if (!admin_totp_rate_allow('admin-totp-aktivasi', (int)$admin['id'])) {
        audit((int)$admin['id'], 'admin_totp_aktivasi_gagal', 'dibatasi ip ' . client_ip());
        return ['ok' => false,
            'message' => 'Percobaan aktivasi TOTP sedang dibatasi. Tunggu 15 menit lalu coba lagi.'];
    }
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM admin_totp WHERE account_id=?");
        $st->execute([(int)$admin['id']]);
        $row = $st->fetch() ?: null;
        if (!$row || empty($row['pending_secret_enc'])
            || (int)($row['pending_expires_at'] ?? 0) <= $now) {
            if ($row && !empty($row['pending_secret_enc'])) {
                $db->prepare("UPDATE admin_totp SET pending_secret_enc=NULL,
                    pending_expires_at=NULL, updated_at=? WHERE account_id=?")
                    ->execute([date('c', $now), (int)$admin['id']]);
            }
            $db->exec('COMMIT');
            audit((int)$admin['id'], 'admin_totp_aktivasi_gagal', 'pending kedaluwarsa ip ' . client_ip());
            return $fail;
        }
        $secretRaw = decrypt_secret((string)$row['pending_secret_enc']);
        $counter = strlen($secretRaw) === 20
            ? admin_totp_match_counter($secretRaw, $code, $now) : null;
        if ($counter === null) {
            $db->exec('ROLLBACK');
            audit((int)$admin['id'], 'admin_totp_aktivasi_gagal', 'kode salah ip ' . client_ip());
            return $fail;
        }
        $codes = admin_recovery_codes_generate();
        $wasActive = !empty($row['activated_at']);
        $db->prepare("UPDATE admin_totp SET secret_enc=pending_secret_enc,
                pending_secret_enc=NULL, pending_expires_at=NULL,
                last_counter=?, activated_at=?, updated_at=? WHERE account_id=?")
            ->execute([$counter, date('c', $now), date('c', $now), (int)$admin['id']]);
        admin_recovery_codes_replace($db, (int)$admin['id'], $codes);
        if ($wasActive) {
            // Re-aktivasi TOTP pasca recovery menggugurkan semua sesi admin lama.
            $db->prepare("UPDATE accounts SET session_version=session_version+1 WHERE id=?")
                ->execute([(int)$admin['id']]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$admin['id'], 'admin_totp_aktivasi', 'ip ' . client_ip());
    return ['ok' => true, 'recovery_codes' => $codes];
}

/**
 * Verifikasi kode TOTP aktif dengan penolakan replay atomik. Tujuan
 * login, god, dan regenerasi recovery memakai ember batas laju yang
 * berbeda, kecuali pemanggil sudah menghitung percobaannya pada ember
 * bersama login TOTP dan recovery.
 */
function admin_totp_verify_active(array $admin, string $code, string $purpose = 'login',
        ?int $now = null, bool $rateAlreadyCounted = false): array {
    $now ??= time();
    $fail = ['ok' => false, 'kind' => 'totp',
        'message' => 'Kode TOTP salah atau sudah pernah dipakai. Tunggu kode berikutnya lalu coba lagi.'];
    if (($admin['role'] ?? '') !== 'admin'
        || ($admin['status'] ?? 'active') !== 'active'
        || admin_access_mode() !== 'totp') {
        return $fail;
    }
    if (!$rateAlreadyCounted
        && !admin_totp_rate_allow('admin-totp-' . $purpose, (int)$admin['id'])) {
        audit((int)$admin['id'],
            $purpose === 'login' ? 'admin_totp_login_gagal' : 'admin_totp_verifikasi_gagal',
            $purpose . ' dibatasi ip ' . client_ip());
        return ['ok' => false, 'kind' => 'totp',
            'message' => 'Percobaan kode TOTP sedang dibatasi. Tunggu 15 menit lalu coba lagi.'];
    }
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM admin_totp WHERE account_id=?");
        $st->execute([(int)$admin['id']]);
        $row = $st->fetch() ?: null;
        if (!$row || empty($row['secret_enc']) || empty($row['activated_at'])) {
            $db->exec('ROLLBACK');
            audit((int)$admin['id'],
                $purpose === 'login' ? 'admin_totp_login_gagal' : 'admin_totp_verifikasi_gagal',
                $purpose . ' belum aktif ip ' . client_ip());
            return $fail;
        }
        $secretRaw = decrypt_secret((string)$row['secret_enc']);
        $counter = strlen($secretRaw) === 20
            ? admin_totp_match_counter($secretRaw, $code, $now) : null;
        if ($counter === null || $counter <= (int)$row['last_counter']) {
            $db->exec('ROLLBACK');
            audit((int)$admin['id'],
                $purpose === 'login' ? 'admin_totp_login_gagal' : 'admin_totp_verifikasi_gagal',
                $purpose . ' kode salah atau replay ip ' . client_ip());
            return $fail;
        }
        $update = $db->prepare("UPDATE admin_totp SET last_counter=?, updated_at=?
            WHERE account_id=? AND last_counter<?");
        $update->execute([$counter, date('c', $now), (int)$admin['id'], $counter]);
        if ($update->rowCount() !== 1) {
            $db->exec('ROLLBACK');
            audit((int)$admin['id'],
                $purpose === 'login' ? 'admin_totp_login_gagal' : 'admin_totp_verifikasi_gagal',
                $purpose . ' replay ip ' . client_ip());
            return $fail;
        }
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$admin['id'],
        $purpose === 'login' ? 'admin_totp_login_berhasil' : 'admin_totp_verifikasi_berhasil',
        $purpose . ' ip ' . client_ip());
    return ['ok' => true, 'kind' => 'totp'];
}

/**
 * Verifikasi tahap kedua login admin. Enam digit diperlakukan sebagai
 * TOTP, isian lain sebagai recovery code. Keduanya berbagi batas laju
 * yang sama. Recovery code yang berhasil langsung hangus dan pemanggil
 * wajib memaksa aktivasi TOTP baru sebelum panel, secret dan recovery
 * lama baru digugurkan sesudah aktivasi baru terkonfirmasi.
 */
function admin_totp_login_verify(array $admin, string $input, ?int $now = null): array {
    $now ??= time();
    if (($admin['role'] ?? '') !== 'admin'
        || ($admin['status'] ?? 'active') !== 'active'
        || admin_access_mode() !== 'totp') {
        return ['ok' => false, 'kind' => 'totp',
            'message' => 'Verifikasi TOTP tidak tersedia.'];
    }
    if (!admin_totp_rate_allow('admin-totp-login', (int)$admin['id'])) {
        audit((int)$admin['id'], 'admin_totp_login_gagal', 'dibatasi ip ' . client_ip());
        return ['ok' => false, 'kind' => 'totp',
            'message' => 'Percobaan verifikasi sedang dibatasi. Tunggu 15 menit lalu coba lagi.'];
    }
    if (preg_match('/^\d{6}$/', trim($input))) {
        return admin_totp_verify_active($admin, $input, 'login', $now, true);
    }
    $fail = ['ok' => false, 'kind' => 'recovery',
        'message' => 'Recovery code salah atau sudah pernah dipakai.'];
    if (strlen(admin_recovery_code_normalize($input)) !== 12) {
        audit((int)$admin['id'], 'admin_totp_login_gagal', 'recovery bentuk salah ip ' . client_ip());
        return $fail;
    }
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT id FROM admin_recovery_codes
            WHERE account_id=? AND code_hash=? AND used_at IS NULL");
        $st->execute([(int)$admin['id'], admin_recovery_code_hash($input)]);
        $row = $st->fetch() ?: null;
        if (!$row) {
            $db->exec('ROLLBACK');
            audit((int)$admin['id'], 'admin_totp_login_gagal', 'recovery salah atau terpakai ip ' . client_ip());
            return $fail;
        }
        $update = $db->prepare("UPDATE admin_recovery_codes SET used_at=?
            WHERE id=? AND used_at IS NULL");
        $update->execute([$now, (int)$row['id']]);
        if ($update->rowCount() !== 1) {
            $db->exec('ROLLBACK');
            audit((int)$admin['id'], 'admin_totp_login_gagal', 'recovery terpakai ip ' . client_ip());
            return $fail;
        }
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$admin['id'], 'admin_totp_recovery_dipakai',
        'aktivasi TOTP baru wajib ip ' . client_ip());
    return ['ok' => true, 'kind' => 'recovery'];
}

/**
 * Regenerasi recovery codes dari panel. Kata sandi segar dan kode TOTP
 * segar wajib, replay ditolak, recovery lama digugurkan. Tidak ada
 * jalan mematikan TOTP dari panel.
 */
function admin_totp_regenerate_recovery(array $admin, string $password,
        string $code, ?int $now = null): array {
    $now ??= time();
    $fail = ['ok' => false,
        'message' => 'Kata sandi atau kode TOTP salah. Recovery codes belum diganti.'];
    if (($admin['role'] ?? '') !== 'admin'
        || ($admin['status'] ?? 'active') !== 'active'
        || admin_access_mode() !== 'totp'
        || !admin_totp_is_active((int)$admin['id'])) {
        return $fail;
    }
    if (!admin_totp_rate_allow('admin-totp-regenerasi', (int)$admin['id'])) {
        audit((int)$admin['id'], 'admin_totp_verifikasi_gagal',
            'regenerasi dibatasi ip ' . client_ip());
        return ['ok' => false,
            'message' => 'Regenerasi recovery codes sedang dibatasi. Tunggu 15 menit lalu coba lagi.'];
    }
    if (!password_verify($password, (string)$admin['pass_hash'])) {
        audit((int)$admin['id'], 'admin_konfirmasi_gagal',
            'regenerasi recovery ip ' . client_ip());
        return $fail;
    }
    $verified = admin_totp_verify_active($admin, $code, 'regenerasi', $now, true);
    if (!$verified['ok']) return $fail;
    $codes = admin_recovery_codes_generate();
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        admin_recovery_codes_replace($db, (int)$admin['id'], $codes);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$admin['id'], 'admin_totp_recovery_regenerasi', 'ip ' . client_ip());
    return ['ok' => true, 'recovery_codes' => $codes];
}

/**
 * Reset darurat TOTP. Hanya dipanggil skrip CLI lokal dengan konfirmasi
 * eksplisit. Menghapus secret dan recovery, menaikkan versi sesi agar
 * sesi penuh dan sesi terbatas lama gugur, dan mencatat audit tanpa
 * secret. Mode totp sesudah itu tetap memaksa aktivasi ulang.
 */
function admin_totp_reset_account(int $accountId, string $detail = 'cli lokal'): bool {
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT id, role FROM accounts WHERE id=?");
        $st->execute([$accountId]);
        $row = $st->fetch() ?: null;
        if (!$row || ($row['role'] ?? '') !== 'admin') {
            $db->exec('ROLLBACK');
            return false;
        }
        delete_admin_totp_rows($db, $accountId);
        delete_oauth_identity_rows($db, $accountId);
        $db->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), $accountId]);
        $db->prepare("UPDATE accounts SET session_version=session_version+1 WHERE id=?")
            ->execute([$accountId]);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit($accountId, 'admin_totp_reset_darurat', $detail);
    return true;
}

function auth_email_key(string $prefix, string $email): string {
    return $prefix . ':' . hash('sha256', strtolower(trim($email)));
}

/** Hapus isi email bertoken yang tokennya baru saja digugurkan. */
function scrub_pending_sensitive_email(string $recipient, string $kind): void {
    central_db()->prepare("UPDATE email_outbox SET body=?, status='dead', last_error=NULL
        WHERE recipient=? AND kind=? AND status IN ('pending','failed')")
        ->execute([email_outbox_scrubbed_body(), $recipient, $kind]);
}

/**
 * Tandai email terverifikasi dan mulai masa coba bila belum pernah mulai.
 * Pemanggil yang sedang berada di dalam transaksi memakai koneksi yang
 * sama. Mengembalikan true bila masa coba baru saja dimulai.
 *
 * Bila $revokePreverificationCredentials benar, transisi verifikasi
 * pertama sekaligus mencabut kredensial pra-verifikasi: kata sandi
 * diganti acak atau kata sandi baru pemilik bila $newPassword diisi,
 * session_version naik, dan token reset serta verifikasi lama gugur.
 * Ini menutup account pre-hijacking, pendaftar pertama yang memakai
 * email orang lain tidak mempertahankan kata sandi atau sesi sesudah
 * pemilik email memverifikasi. Bila $deleteOauthIdentities benar,
 * tautan Google lama ikut dihapus pada transaksi yang sama.
 */
function mark_email_verified(PDO $db, array $account,
        bool $revokePreverificationCredentials = false,
        ?string $newPassword = null,
        bool $deleteOauthIdentities = false): bool {
    if (!empty($account['email_verified_at'])) return false;
    $now = date('c');
    $trialStarted = empty($account['trial_started_at']);
    $sets = ['email_verified_at=?'];
    $params = [$now];
    if ($trialStarted) {
        $until = max((string)$account['sub_until'], trial_until_date());
        $sets[] = 'trial_started_at=?';
        $params[] = $now;
        $sets[] = 'sub_until=?';
        $params[] = $until;
    }
    if ($revokePreverificationCredentials) {
        $sets[] = 'pass_hash=?';
        $params[] = password_hash(
            $newPassword !== null && $newPassword !== ''
                ? $newPassword : bin2hex(random_bytes(32)),
            PASSWORD_DEFAULT);
        $sets[] = 'password_changed_at=?';
        $params[] = $now;
        $sets[] = 'password_is_set=?';
        $params[] = ($newPassword !== null && $newPassword !== '') ? 1 : 0;
        $sets[] = 'session_version=session_version+1';
    }
    $params[] = (int)$account['id'];
    $st = $db->prepare("UPDATE accounts SET " . implode(', ', $sets)
        . " WHERE id=? AND email_verified_at IS NULL");
    $st->execute($params);
    if ($st->rowCount() !== 1) return false;
    // Token verifikasi lama selalu gugur pada transisi, termasuk
    // penautan Google dari sesi kata sandi, agar tautan lama tidak
    // bisa dipakai sesudah email terverifikasi.
    $db->prepare("UPDATE email_verifications SET used_at=? WHERE account_id=? AND used_at IS NULL")
        ->execute([time(), (int)$account['id']]);
    if ($revokePreverificationCredentials) {
        $db->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), (int)$account['id']]);
        if ($deleteOauthIdentities) {
            delete_oauth_identity_rows($db, (int)$account['id']);
        }
    }
    return $trialStarted;
}

/** Terbitkan token verifikasi baru dan antrekan emailnya. */
function issue_email_verification(array $account, string $reason = 'daftar'): bool {
    if (($account['role'] ?? '') !== 'tenant' || account_email_verified($account)
        || ($account['status'] ?? 'active') !== 'active') {
        return false;
    }
    $baseUrl = public_base_url();
    $db = central_db();
    $token = bin2hex(random_bytes(32));
    $expiresAt = time() + email_verification_ttl_seconds();
    $link = $baseUrl . '/verifikasi-email#token=' . $token;
    $body = "Halo {$account['name']},\n\n"
        . "Buka tautan ini lalu tekan tombol verifikasi untuk mengaktifkan akun Mikhmon Anda. "
        . "Tautan berlaku 24 jam dan hanya bisa dipakai sekali. Masa coba gratis full 1 bulan (30 hari) mulai sesudah email terverifikasi. "
        . "Demi keamanan, kata sandi yang dibuat sebelum email terverifikasi dicabut saat verifikasi, jadi halaman verifikasi meminta Anda membuat kata sandi baru.\n\n"
        . "$link\n\n"
        . "Bila Anda tidak merasa mendaftar, abaikan email ini. Akun tidak bisa memakai trial, router, VPN, atau pembayaran sebelum email terverifikasi.\n\n"
        . "Vandiza Tech";
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("UPDATE email_verifications SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), (int)$account['id']]);
        scrub_pending_sensitive_email((string)$account['email'], 'email_verification');
        $db->prepare("INSERT INTO email_verifications(account_id,token_hash,expires_at,created_at) VALUES(?,?,?,?)")
            ->execute([(int)$account['id'], hash('sha256', $token), $expiresAt, date('c')]);
        queue_email((string)$account['email'], 'Verifikasi email Mikhmon', $body,
            'email_verification', $expiresAt);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$account['id'], 'email_verification_sent', $reason);
    return true;
}

/**
 * Minta kirim ulang verifikasi. Hasil boolean hanya untuk catatan
 * internal, halaman publik selalu menjawab dengan kalimat yang sama
 * agar keberadaan akun tidak bisa ditebak dari respons.
 */
function request_email_verification_resend(string $email, string $ip): bool {
    $email = strtolower(trim($email));
    $allowed = auth_rate_allow([
        ['verif-resend-ip:' . hash('sha256', $ip), 5, 3600],
        [auth_email_key('verif-resend-email', $email), 3, 3600],
    ]);
    if (!$allowed) return false;
    $account = account_by_email($email);
    if (!$account || ($account['role'] ?? '') !== 'tenant'
        || account_email_verified($account)
        || ($account['status'] ?? 'active') !== 'active') {
        return false;
    }
    // Jeda singkat antar kirim ulang agar kotak masuk tidak dibanjiri.
    $st = central_db()->prepare("SELECT MAX(created_at) latest FROM email_verifications WHERE account_id=?");
    $st->execute([(int)$account['id']]);
    $latest = $st->fetch()['latest'] ?? null;
    $st->closeCursor();
    if ($latest && strtotime((string)$latest) > time() - 60) return false;
    return issue_email_verification($account, 'kirim_ulang');
}

/**
 * Konsumsi token verifikasi tepat satu kali. Verifikasi pertama
 * mencabut kata sandi dan sesi pra-verifikasi serta tautan Google
 * lama. Pemilik boleh langsung membuat kata sandi baru lewat
 * $newPassword, bila kosong kata sandi diacak dan tautan reset
 * dikirim ke email yang sama agar pemilik tetap bisa masuk.
 */
function consume_email_verification(string $token, ?string $newPassword = null): array {
    $token = trim($token);
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return ['ok' => false, 'message' => 'Tautan verifikasi tidak berlaku atau sudah dipakai.'];
    }
    $passwordSet = $newPassword !== null && $newPassword !== '';
    if ($passwordSet && (mb_strlen((string)$newPassword) < 10 || strlen((string)$newPassword) > 72)) {
        return ['ok' => false,
            'message' => 'Kata sandi baru 10 sampai 72 karakter. Tautan verifikasi belum terpakai.'];
    }
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM email_verifications
            WHERE token_hash=? AND used_at IS NULL AND expires_at>?");
        $st->execute([hash('sha256', $token), time()]);
        $row = $st->fetch();
        if (!$row) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Tautan verifikasi tidak berlaku atau sudah dipakai.'];
        }
        $st = $db->prepare("SELECT * FROM accounts WHERE id=?");
        $st->execute([(int)$row['account_id']]);
        $account = $st->fetch();
        if (!$account || ($account['role'] ?? '') !== 'tenant'
            || ($account['status'] ?? 'active') !== 'active') {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Tautan verifikasi tidak berlaku atau sudah dipakai.'];
        }
        $wasUnverified = empty($account['email_verified_at']);
        $db->prepare("UPDATE email_verifications SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), (int)$account['id']]);
        $trialStarted = mark_email_verified($db, $account, true,
            $passwordSet ? $newPassword : null, true);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    scrub_pending_sensitive_email((string)$account['email'], 'email_verification');
    $credentialsRevoked = $wasUnverified;
    $passwordResetSent = false;
    if ($credentialsRevoked && !$passwordSet) {
        $passwordResetSent = issue_password_reset($account);
    }
    audit((int)$account['id'], 'email_verified',
        ($trialStarted ? 'trial_mulai' : 'trial_sudah_pernah')
        . ($credentialsRevoked ? ' kredensial_praverifikasi_dicabut' : '')
        . ($credentialsRevoked && $passwordSet ? ' kata_sandi_baru_dibuat' : '')
        . ($passwordResetSent ? ' tautan_reset_dikirim' : ''));
    $message = $trialStarted
        ? 'Email terverifikasi. Masa coba gratis full 1 bulan (30 hari) Anda mulai hari ini.'
        : 'Email terverifikasi.';
    if (!$credentialsRevoked && $passwordSet) {
        $message .= ' Email sudah terverifikasi sebelumnya, kata sandi tidak diubah.';
    }
    if ($credentialsRevoked && $passwordSet) {
        $message .= ' Kata sandi baru Anda sudah aktif dan sesi lama dikeluarkan.';
    } elseif ($credentialsRevoked) {
        $message .= ' Demi keamanan kata sandi sebelum verifikasi dicabut dan sesi lama dikeluarkan.'
            . ($passwordResetSent
                ? ' Tautan buat kata sandi baru sudah dikirim ke email Anda, berlaku 30 menit.'
                : ' Minta tautan reset kata sandi dari halaman masuk untuk membuat kata sandi baru.');
    }
    return ['ok' => true, 'account_id' => (int)$account['id'],
        'trial_started' => $trialStarted,
        'credentials_revoked' => $credentialsRevoked,
        'password_set' => $credentialsRevoked && $passwordSet,
        'password_reset_sent' => $passwordResetSent,
        'message' => $message];
}

/**
 * Email sudah terdaftar saat ada yang mencoba mendaftar lagi. Pemilik
 * email diberi tahu, dan bila akunnya belum terverifikasi ia menerima
 * tautan verifikasi baru. Respons halaman pendaftaran tetap sama dengan
 * pendaftaran baru, jadi pendaftar tidak bisa membedakan email yang
 * sudah terdaftar dari yang belum.
 */
function notify_duplicate_registration(array $account, string $ip): void {
    $allowed = auth_rate_allow([
        [auth_email_key('daftar-duplikat-email', (string)$account['email']), 3, 3600],
    ]);
    if (!$allowed) return;
    if (($account['role'] ?? '') === 'tenant' && !account_email_verified($account)) {
        issue_email_verification($account, 'daftar_duplikat');
        return;
    }
    $link = public_base_url() . '/masuk';
    $reset = public_base_url() . '/lupa-kata-sandi';
    queue_email((string)$account['email'], 'Percobaan pendaftaran Mikhmon dengan email Anda',
        "Halo {$account['name']},\n\n"
        . "Ada percobaan membuat akun Mikhmon baru memakai email ini, padahal email ini sudah punya akun. "
        . "Tidak ada akun baru yang dibuat dan kata sandi Anda tidak berubah.\n\n"
        . "Masuk di $link\n"
        . "Bila lupa kata sandi, minta tautan reset di $reset\n\n"
        . "Bila bukan Anda yang mencoba mendaftar, abaikan email ini.\n\nVandiza Tech");
    audit((int)$account['id'], 'daftar_duplikat_diberitahu');
}

/** Terbitkan token reset baru dan antrekan emailnya. Khusus tenant; kata sandi admin hanya diatur dari environment server. */
function issue_password_reset(array $account, bool $byAdmin = false): bool {
    if (($account['role'] ?? '') !== 'tenant' || ($account['status'] ?? 'active') !== 'active') return false;
    $baseUrl = public_base_url();
    $db = central_db();
    $token = bin2hex(random_bytes(32));
    $expiresAt = time() + password_reset_ttl_seconds();
    $link = $baseUrl . '/reset-kata-sandi#token=' . $token;
    $intro = $byAdmin
        ? 'Admin Vandiza Tech mengirim tautan ini untuk membuat kata sandi baru.'
        : 'Buka tautan ini untuk membuat kata sandi baru.';
    $body = "Halo {$account['name']},\n\n$intro Tautan berlaku 30 menit dan hanya bisa dipakai sekali. "
        . "Sesudah kata sandi diganti, semua sesi masuk lain akan dikeluarkan.\n\n$link\n\n"
        . "Bila Anda tidak meminta reset, abaikan email ini.\n\nVandiza Tech";
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), (int)$account['id']]);
        scrub_pending_sensitive_email((string)$account['email'], 'password_reset');
        scrub_pending_sensitive_email((string)$account['email'], 'password_setup');
        $db->prepare("INSERT INTO password_resets(account_id,token_hash,expires_at,created_at,purpose) VALUES(?,?,?,?,?)")
            ->execute([(int)$account['id'], hash('sha256', $token), $expiresAt, date('c'), 'reset']);
        queue_email((string)$account['email'], 'Reset kata sandi Mikhmon', $body,
            'password_reset', $expiresAt);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$account['id'], $byAdmin ? 'admin_kirim_reset' : 'password_reset_request');
    return true;
}

/**
 * Minta tautan reset dari halaman publik. Boolean hanya untuk catatan
 * internal, respons halaman selalu sama untuk email terdaftar maupun
 * tidak terdaftar.
 */
function request_password_reset(string $email, string $ip): bool {
    $email = strtolower(trim($email));
    $allowed = auth_rate_allow([
        ['reset-ip:' . hash('sha256', $ip), 5, 3600],
        [auth_email_key('reset-email', $email), 3, 3600],
    ]);
    if (!$allowed) return false;
    $account = account_by_email($email);
    if (!$account || ($account['role'] ?? '') !== 'tenant') return false;
    return issue_password_reset($account);
}

/**
 * Konsumsi token reset tepat satu kali, ganti kata sandi, cabut semua
 * sesi lain, dan verifikasi email sekalian karena token membuktikan
 * kepemilikan kotak masuk.
 */
function consume_password_reset(string $token, string $newPassword): array {
    $token = trim($token);
    if (!preg_match('/^[a-f0-9]{64}$/', $token) || mb_strlen($newPassword) < 10 || strlen($newPassword) > 72) {
        return ['ok' => false, 'message' => 'Tautan reset tidak berlaku atau sudah dipakai. Minta tautan baru.'];
    }
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM password_resets
            WHERE token_hash=? AND purpose='reset' AND used_at IS NULL AND expires_at>?");
        $st->execute([hash('sha256', $token), time()]);
        $row = $st->fetch();
        if (!$row) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Tautan reset tidak berlaku atau sudah dipakai. Minta tautan baru.'];
        }
        $st = $db->prepare("SELECT * FROM accounts WHERE id=?");
        $st->execute([(int)$row['account_id']]);
        $account = $st->fetch();
        if (!$account || ($account['role'] ?? '') !== 'tenant' || ($account['status'] ?? 'active') !== 'active') {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Tautan reset tidak berlaku atau sudah dipakai. Minta tautan baru.'];
        }
        $db->prepare("UPDATE accounts SET pass_hash=?, password_changed_at=?, password_is_set=1,
                session_version=session_version+1 WHERE id=? AND role='tenant'")
            ->execute([password_hash($newPassword, PASSWORD_DEFAULT), date('c'), (int)$account['id']]);
        $db->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), (int)$account['id']]);
        $db->prepare("UPDATE email_verifications SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), (int)$account['id']]);
        // Reset lewat email adalah jalan pemulihan pemilik kotak masuk.
        // Tautan Google lama ikut dihapus pada transaksi yang sama,
        // supaya identitas yang sempat ditautkan pihak lain tidak bisa
        // masuk lagi sesudah pemilik email mengambil alih akun. Pemilik
        // menautkan ulang Google dari sesi akun sesudah masuk kata sandi.
        delete_oauth_identity_rows($db, (int)$account['id']);
        $trialStarted = ($account['role'] ?? '') === 'tenant'
            ? mark_email_verified($db, $account) : false;
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    scrub_pending_sensitive_email((string)$account['email'], 'password_reset');
    scrub_pending_sensitive_email((string)$account['email'], 'email_verification');
    audit((int)$account['id'], 'password_reset_done',
        $trialStarted
            ? 'sesi_lain_dicabut tautan_google_dihapus email_terverifikasi trial_mulai'
            : 'sesi_lain_dicabut tautan_google_dihapus');
    return ['ok' => true, 'account_id' => (int)$account['id'],
        'trial_started' => $trialStarted,
        'message' => 'Kata sandi sudah diganti dan semua sesi lain dikeluarkan. Silakan masuk dengan kata sandi baru.'];
}

/**
 * Ganti kata sandi dari halaman akun. Pemanggil wajib memeriksa kata
 * sandi sekarang lebih dulu. Mengembalikan session_version baru agar
 * sesi yang sedang aktif bisa diperbarui, sesi lain gugur.
 */
function change_account_password(int $accountId, string $newPassword): int {
    if (mb_strlen($newPassword) < 10 || strlen($newPassword) > 72) {
        throw new InvalidArgumentException('Kata sandi baru 10 sampai 72 karakter.');
    }
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $upd = $db->prepare("UPDATE accounts SET pass_hash=?, password_changed_at=?, password_is_set=1,
                session_version=session_version+1 WHERE id=? AND role='tenant'");
        $upd->execute([password_hash($newPassword, PASSWORD_DEFAULT), date('c'), $accountId]);
        if ($upd->rowCount() !== 1) {
            // Kata sandi admin berasal dari environment server, bukan
            // halaman akun. Diam diam tidak mengubah apa apa sambil
            // melapor berhasil adalah bug, jadi tolak dengan jelas.
            throw new InvalidArgumentException(
                'Kata sandi akun ini tidak bisa diganti dari halaman akun.');
        }
        $db->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), $accountId]);
        $st = $db->prepare("SELECT session_version, email FROM accounts WHERE id=?");
        $st->execute([$accountId]);
        $row = $st->fetch();
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    if ($row) {
        scrub_pending_sensitive_email((string)$row['email'], 'password_reset');
        scrub_pending_sensitive_email((string)$row['email'], 'password_setup');
    }
    audit($accountId, 'password_change', 'sesi_lain_dicabut');
    return (int)($row['session_version'] ?? 0);
}


/**
 * Tautan buat kata sandi untuk akun terverifikasi yang belum punya
 * kata sandi Mikhmon, contoh daftar Google. Ini bukan reset pemulihan:
 * token hanya diterbitkan dari sesi akun yang sedang masuk, dikirim ke
 * email akun, sekali pakai 30 menit, dan tautan Google dipertahankan.
 * Reset publik tetap jalur pemulihan pemilik kotak masuk dan tetap
 * menghapus tautan Google lama.
 */
function issue_password_setup(array $account): bool {
    if (($account['role'] ?? '') !== 'tenant'
        || ($account['status'] ?? 'active') !== 'active'
        || !account_email_verified($account)
        || account_password_is_set($account)) {
        return false;
    }
    $baseUrl = public_base_url();
    $db = central_db();
    $token = bin2hex(random_bytes(32));
    $expiresAt = time() + password_reset_ttl_seconds();
    $link = $baseUrl . '/buat-kata-sandi#token=' . $token;
    $body = "Halo {$account['name']},\n\n"
        . "Buka tautan ini untuk membuat kata sandi Mikhmon Anda. Tautan berlaku 30 menit dan hanya bisa dipakai sekali. "
        . "Login Google Anda tetap tertaut. Sesudah kata sandi dibuat, semua sesi masuk lain akan dikeluarkan.\n\n"
        . "$link\n\n"
        . "Bila Anda tidak meminta tautan ini, abaikan email ini.\n\nVandiza Tech";
    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), (int)$account['id']]);
        scrub_pending_sensitive_email((string)$account['email'], 'password_reset');
        scrub_pending_sensitive_email((string)$account['email'], 'password_setup');
        $db->prepare("INSERT INTO password_resets(account_id,token_hash,expires_at,created_at,purpose) VALUES(?,?,?,?,?)")
            ->execute([(int)$account['id'], hash('sha256', $token), $expiresAt, date('c'), 'buat_sandi']);
        queue_email((string)$account['email'], 'Buat kata sandi Mikhmon', $body,
            'password_setup', $expiresAt);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit((int)$account['id'], 'password_setup_request', 'tautan_email');
    return true;
}

function consume_password_setup(string $token, string $newPassword): array {
    $token = trim($token);
    if (!preg_match('/^[a-f0-9]{64}$/', $token) || mb_strlen($newPassword) < 10 || strlen($newPassword) > 72) {
        return ['ok' => false, 'message' => 'Tautan buat kata sandi tidak berlaku atau sudah dipakai. Minta tautan baru dari halaman Akun.'];
    }
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM password_resets
            WHERE token_hash=? AND purpose='buat_sandi' AND used_at IS NULL AND expires_at>?");
        $st->execute([hash('sha256', $token), time()]);
        $row = $st->fetch();
        if (!$row) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Tautan buat kata sandi tidak berlaku atau sudah dipakai. Minta tautan baru dari halaman Akun.'];
        }
        $st = $db->prepare("SELECT * FROM accounts WHERE id=?");
        $st->execute([(int)$row['account_id']]);
        $account = $st->fetch();
        if (!$account || ($account['role'] ?? '') !== 'tenant'
            || ($account['status'] ?? 'active') !== 'active'
            || empty($account['email_verified_at'])
            || account_password_is_set($account)) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Tautan buat kata sandi tidak berlaku atau sudah dipakai. Minta tautan baru dari halaman Akun.'];
        }
        $db->prepare("UPDATE accounts SET pass_hash=?, password_changed_at=?, password_is_set=1,
                session_version=session_version+1 WHERE id=? AND password_is_set=0")
            ->execute([password_hash($newPassword, PASSWORD_DEFAULT), date('c'), (int)$account['id']]);
        $db->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), (int)$account['id']]);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    scrub_pending_sensitive_email((string)$account['email'], 'password_setup');
    scrub_pending_sensitive_email((string)$account['email'], 'password_reset');
    audit((int)$account['id'], 'password_setup_done',
        'tautan_email sesi_lain_dicabut tautan_google_diperahankan');
    return ['ok' => true, 'account_id' => (int)$account['id'],
        'message' => 'Kata sandi Mikhmon sudah dibuat dan login Google tetap tertaut. Semua sesi lain dikeluarkan. Silakan masuk lagi.'];
}

/**
 * Buat kata sandi pertama sesudah verifikasi Google segar. Pemanggil
 * wajib membuktikan subject Google yang sama dan auth_time segar lebih
 * dulu, fungsi ini memeriksa ulang keadaan akun dalam transaksi agar
 * hibah segar tidak bisa dipakai sesudah sesi atau kata sandi berubah.
 * Mengembalikan session_version baru, atau 0 bila ditolak.
 */
function set_first_password_after_google_reauth(int $accountId, string $newPassword,
        int $expectedSessionVersion): int {
    if (mb_strlen($newPassword) < 10 || strlen($newPassword) > 72) return 0;
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $st = $db->prepare("SELECT * FROM accounts WHERE id=?");
        $st->execute([$accountId]);
        $account = $st->fetch();
        if (!$account || ($account['role'] ?? '') !== 'tenant'
            || ($account['status'] ?? 'active') !== 'active'
            || empty($account['email_verified_at'])
            || account_password_is_set($account)
            || (int)($account['session_version'] ?? 1) !== $expectedSessionVersion) {
            $db->exec('ROLLBACK');
            return 0;
        }
        $db->prepare("UPDATE accounts SET pass_hash=?, password_changed_at=?, password_is_set=1,
                session_version=session_version+1 WHERE id=? AND password_is_set=0 AND session_version=?")
            ->execute([password_hash($newPassword, PASSWORD_DEFAULT), date('c'),
                $accountId, $expectedSessionVersion]);
        $db->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), $accountId]);
        $st = $db->prepare("SELECT session_version, email FROM accounts WHERE id=?");
        $st->execute([$accountId]);
        $row = $st->fetch();
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    if ($row) {
        scrub_pending_sensitive_email((string)$row['email'], 'password_setup');
        scrub_pending_sensitive_email((string)$row['email'], 'password_reset');
    }
    audit($accountId, 'password_setup_done',
        'google_segar sesi_lain_dicabut tautan_google_diperahankan');
    return (int)($row['session_version'] ?? 0);
}
