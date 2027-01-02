<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Jakarta');

function envv(string $k, string $d = ''): string {
    $v = getenv($k);
    return $v === false || $v === '' ? $d : $v;
}
/**
 * Lingkungan aplikasi, fail closed. Nilai dinormalisasi trim dan
 * huruf kecil. Hanya production, staging, dan testing yang dikenal.
 * Kosong atau nilai tidak dikenal, termasuk salah ketik seperti prod
 * atau productionn, diperlakukan production untuk semua gerbang
 * keamanan, jadi salah ketik tidak pernah membuka mode longgar.
 * Pengembangan dan test lokal wajib memasang staging atau testing
 * secara eksplisit.
 */
function app_env(): string {
    $env = strtolower(trim(envv('MIKHMON_ENV', 'production')));
    return in_array($env, ['production', 'staging', 'testing'], true)
        ? $env : 'production';
}
function trial_free_days(): int { return 30; }
function trial_until_date(?string $startedAt = null): string {
    $start = $startedAt ? strtotime($startedAt) : time();
    if ($start === false) $start = time();
    return date('Y-m-d', strtotime('+' . trial_free_days() . ' days', strtotime(date('Y-m-d', $start))));
}
function account_has_paid(int $accountId): bool {
    $st = central_db()->prepare("SELECT 1 FROM payment_orders WHERE account_id=? AND status='paid' LIMIT 1");
    $st->execute([$accountId]);
    $found = (bool)$st->fetch();
    $st->closeCursor();
    return $found;
}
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
    // 0 berarti akun belum punya kata sandi Mikhmon yang diketahui pemilik,
    // contoh daftar Google atau kredensial pra-verifikasi yang dicabut.
    // Hash acak tetap disimpan agar login kata sandi gagal aman, tetapi UI
    // tidak boleh meminta kata sandi sekarang atau kata sandi segar.
    ensure_column($pdo, 'accounts', 'password_is_set', 'INTEGER NOT NULL DEFAULT 1');
    // Versi sesi naik tiap kata sandi diganti atau direset. Sesi lama yang
    // menyimpan versi berbeda ditolak pada permintaan berikutnya.
    ensure_column($pdo, 'accounts', 'session_version', 'INTEGER NOT NULL DEFAULT 1');
    // Sidik HMAC kata sandi admin dari environment, dipakai mendeteksi
    // rotasi kata sandi admin lewat environment tanpa memeriksa hash
    // kata sandi pada setiap permintaan. Nilai ini bukan hash kata sandi
    // polos, kuncinya MIKHMON_APP_KEY.
    ensure_column($pdo, 'accounts', 'admin_env_fingerprint', 'TEXT');
    ensure_column($pdo, 'accounts', 'pending_plan', 'TEXT');
    ensure_column($pdo, 'accounts', 'pending_plan_at', 'TEXT');
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts(
        id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, ip TEXT NOT NULL, at INTEGER NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_login_attempts_email_at ON login_attempts(email, at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_login_attempts_ip_at ON login_attempts(ip, at)");
    // Batas laju endpoint mahal. Kunci bucket tidak memuat alamat IP polos,
    // alamat IP di-hash lebih dulu oleh pemanggil. weight memungkinkan
    // satu permintaan berbobot lebih dari satu, contoh jumlah voucher.
    $pdo->exec("CREATE TABLE IF NOT EXISTS rate_limit_events(
        id INTEGER PRIMARY KEY AUTOINCREMENT, bucket_key TEXT NOT NULL,
        weight INTEGER NOT NULL DEFAULT 1, at INTEGER NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_rate_limit_key_at ON rate_limit_events(bucket_key, at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_log(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER, action TEXT NOT NULL, detail TEXT, at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_audit_account_at ON audit_log(account_id, at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS password_resets(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL UNIQUE, expires_at INTEGER NOT NULL,
        used_at INTEGER, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_password_resets_account ON password_resets(account_id, expires_at)");
    // reset adalah pemulihan pemilik kotak masuk dan menghapus tautan
    // Google. buat_sandi hanya untuk akun terverifikasi yang belum punya
    // kata sandi, tautan Google dipertahankan.
    ensure_column($pdo, 'password_resets', 'purpose', "TEXT NOT NULL DEFAULT 'reset'");
    // Token verifikasi email hanya disimpan sebagai hash, sekali pakai.
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_verifications(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL UNIQUE, expires_at INTEGER NOT NULL,
        used_at INTEGER, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_email_verifications_account ON email_verifications(account_id, expires_at)");
    // Faktor kedua admin TOTP, keputusan Bagus 27 Desember 2026.
    // Secret aktif dan secret pending hanya disimpan terenkripsi AES-GCM
    // lewat encrypt_secret, tidak pernah polos. last_counter hanya naik
    // dan menjadi penolak replay kode yang sama. Recovery codes hanya
    // disimpan sebagai hash HMAC, isinya tidak bisa dibaca kembali dari
    // database. Tabel ini dibuat sebelum ensure_admin_from_env agar
    // rotasi email admin bisa menghapus TOTP admin lama dan akun tujuan
    // pada transaksi yang sama.
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_totp(
        account_id INTEGER PRIMARY KEY REFERENCES accounts(id) ON DELETE CASCADE,
        secret_enc TEXT, pending_secret_enc TEXT, pending_expires_at INTEGER,
        last_counter INTEGER NOT NULL DEFAULT -1,
        activated_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_recovery_codes(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
        code_hash TEXT NOT NULL UNIQUE, used_at INTEGER,
        created_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_admin_recovery_account ON admin_recovery_codes(account_id, used_at)");
    // Identitas login Google, keputusan Bagus 27 Desember 2026. Subject
    // Google adalah penanda identitas yang stabil, email hanya snapshot
    // terakhir dari Google dan tidak pernah mengganti email akun diam
    // diam. Satu subject hanya boleh menaut ke satu akun, dan satu akun
    // hanya boleh mempunyai satu identitas Google. Tabel dibuat sebelum
    // ensure_admin_from_env agar rotasi admin bisa menghapus identitas
    // lama dan akun tujuan pada transaksi yang sama.
    $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_identities(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
        provider TEXT NOT NULL,
        subject TEXT NOT NULL,
        email_snapshot TEXT NOT NULL,
        created_at TEXT NOT NULL,
        last_login_at TEXT,
        UNIQUE(provider, subject),
        UNIQUE(provider, account_id))");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_oauth_identities_account ON oauth_identities(account_id, provider)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_outbox(
        id INTEGER PRIMARY KEY AUTOINCREMENT, recipient TEXT NOT NULL, subject TEXT NOT NULL,
        body TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0,
        last_error TEXT, available_at INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL, sent_at TEXT)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_email_outbox_status ON email_outbox(status, available_at)");
    // Email berisi tautan token ditandai sensitif beserta waktu kedaluwarsa
    // tokennya. Isi email seperti itu dihapus dari outbox sesudah terkirim,
    // sesudah token kedaluwarsa, atau sesudah token tidak berlaku lagi.
    ensure_column($pdo, 'email_outbox', 'kind', "TEXT NOT NULL DEFAULT 'general'");
    ensure_column($pdo, 'email_outbox', 'sensitive_expires_at', 'INTEGER');
    // Email reset lama dari sebelum penanda sensitif ada masih bisa
    // memuat tautan token pada isi outbox. Tandai dan hapus isinya,
    // pelanggan bisa meminta tautan baru. Token lama sendiri kedaluwarsa
    // dalam 30 menit.
    $pdo->exec("UPDATE email_outbox SET kind='password_reset',
        body='[isi email berisi tautan token sudah dihapus dari outbox]',
        status=CASE WHEN status IN ('pending','failed') THEN 'dead' ELSE status END
        WHERE kind='general' AND subject='Reset kata sandi Mikhmon'
          AND body LIKE '%token=%'");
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
    // QRIS statis kode unik. amount adalah total transfer, base_amount harga
    // paket, unique_code penanda Rp1 sampai Rp999 pada tiga digit terakhir.
    ensure_column($pdo, 'payment_orders', 'base_amount', 'INTEGER');
    ensure_column($pdo, 'payment_orders', 'unique_code', 'INTEGER');
    ensure_column($pdo, 'payment_orders', 'payer_name', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'proof_hash', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'merchant_txn_id', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'matched_amount', 'INTEGER');
    ensure_column($pdo, 'payment_orders', 'matched_payer_name', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'matched_paid_at', 'TEXT');
    ensure_column($pdo, 'payment_orders', 'closed_at', 'TEXT');
    // Hash bukti tercatat permanen per order agar bukti yang sama tidak
    // pernah bisa dipakai order lain, termasuk sesudah bukti diganti.
    $pdo->exec("CREATE TABLE IF NOT EXISTS payment_proof_hashes(
        proof_hash TEXT PRIMARY KEY, order_id INTEGER NOT NULL,
        account_id INTEGER NOT NULL, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_payment_proof_hashes_order ON payment_proof_hashes(order_id)");
    $pdo->exec("UPDATE payment_orders SET status='expired', closed_at=COALESCE(closed_at, updated_at), updated_at=datetime('now') WHERE status IN ('pending','awaiting_verification','manual_review') AND id NOT IN (SELECT MAX(id) FROM payment_orders WHERE status IN ('pending','awaiting_verification','manual_review') GROUP BY account_id, plan, months)");
    $pendingIndex = $pdo->query("SELECT sql FROM sqlite_master WHERE type='index' AND name='idx_payment_one_pending'")->fetch();
    if (!$pendingIndex || !str_contains((string)$pendingIndex['sql'], 'manual_review')) {
        $pdo->exec("DROP INDEX IF EXISTS idx_payment_one_pending");
        $pdo->exec("CREATE UNIQUE INDEX idx_payment_one_pending ON payment_orders(account_id, plan, months) WHERE status IN ('pending','awaiting_verification','manual_review')");
    }
    // Total nominal hanya boleh dipakai satu order terbuka berkode unik.
    // Kode yang sama boleh dipakai lagi pada harga dasar berbeda selama
    // totalnya berbeda, jadi indeks uniknya pada amount, bukan pada
    // unique_code global. Karantina order tertutup ditegakkan saat
    // alokasi kode di src/payments.php. Indeks lama diganti hanya bila
    // data terbuka yang ada tidak melanggar indeks baru.
    $codeIndex = $pdo->query("SELECT sql FROM sqlite_master WHERE type='index' AND name='idx_payment_unique_code_open'")->fetch();
    if (!$codeIndex || !str_contains((string)$codeIndex['sql'], '(amount)')) {
        $dupAmount = $pdo->query("SELECT amount FROM payment_orders
            WHERE unique_code IS NOT NULL
              AND status IN ('pending','awaiting_verification','manual_review')
            GROUP BY amount HAVING COUNT(*) > 1 LIMIT 1")->fetch();
        if (!$dupAmount) {
            $pdo->exec("DROP INDEX IF EXISTS idx_payment_unique_code_open");
            $pdo->exec("CREATE UNIQUE INDEX idx_payment_unique_code_open ON payment_orders(amount) WHERE unique_code IS NOT NULL AND status IN ('pending','awaiting_verification','manual_review')");
        }
    }
    // ID transaksi merchant tidak boleh dipakai ulang untuk order lain.
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_payment_merchant_txn ON payment_orders(merchant_txn_id) WHERE merchant_txn_id IS NOT NULL");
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
    $pdo->exec("CREATE TABLE IF NOT EXISTS subscription_segments(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL,
        plan TEXT NOT NULL, starts_at TEXT NOT NULL, ends_at TEXT NOT NULL,
        order_id INTEGER, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sub_segments_account ON subscription_segments(account_id, starts_at, id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations(
        version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)");
    $pdo->prepare("INSERT OR IGNORE INTO schema_migrations(version, applied_at) VALUES(?,?)")
        ->execute(['2026.12.21.1', date('c')]);
    $hasMigration = static function (PDO $db, string $ver): bool {
        $st = $db->prepare("SELECT 1 FROM schema_migrations WHERE version=?");
        $st->execute([$ver]);
        $exists = (bool)$st->fetchColumn();
        $st->closeCursor();
        return $exists;
    };
    if (!$hasMigration($pdo, '2026.12.27.1')) {
        // Pindah dari QR dinamis manual per order ke QRIS statis kode unik.
        // Order manual lama yang masih terbuka tidak punya kode unik, jadi
        // ditutup dan pelanggan membuat order baru. Bukti lama yang berkasnya
        // masih ada didaftarkan hashnya agar tidak bisa dipakai ulang.
        $now = date('c');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!$hasMigration($pdo, '2026.12.27.1')) {
                $pdo->prepare("UPDATE payment_orders SET base_amount=amount WHERE base_amount IS NULL")
                    ->execute();
                $pdo->prepare("UPDATE payment_orders SET closed_at=updated_at
                    WHERE closed_at IS NULL AND status IN ('paid','rejected','expired')")
                    ->execute();
                $pdo->prepare("UPDATE payment_orders SET status='expired', closed_at=?, updated_at=?,
                        review_note='Order lama sebelum QRIS statis kode unik. Buat order baru.'
                    WHERE provider IN ('manual','manual_qris_shopeepay') AND unique_code IS NULL
                    AND status IN ('pending','awaiting_verification','manual_review')")
                    ->execute([$now, $now]);
                $legacyProofs = $pdo->query("SELECT id, account_id, proof_file FROM payment_orders
                    WHERE proof_file IS NOT NULL AND proof_file<>'' AND (proof_hash IS NULL OR proof_hash='')")->fetchAll();
                foreach ($legacyProofs as $legacy) {
                    $proofPath = storage_dir() . '/payment_proofs/' . basename((string)$legacy['proof_file']);
                    if (!is_file($proofPath)) continue;
                    $hash = hash_file('sha256', $proofPath);
                    if ($hash === false) continue;
                    $pdo->prepare("INSERT OR IGNORE INTO payment_proof_hashes(proof_hash,order_id,account_id,created_at) VALUES(?,?,?,?)")
                        ->execute([$hash, (int)$legacy['id'], (int)$legacy['account_id'], $now]);
                    $registered = $pdo->prepare("SELECT order_id FROM payment_proof_hashes WHERE proof_hash=?");
                    $registered->execute([$hash]);
                    $owner = $registered->fetch();
                    $registered->closeCursor();
                    if ($owner && (int)$owner['order_id'] === (int)$legacy['id']) {
                        $pdo->prepare("UPDATE payment_orders SET proof_hash=? WHERE id=?")
                            ->execute([$hash, (int)$legacy['id']]);
                    }
                }
                $pdo->prepare("INSERT INTO schema_migrations(version, applied_at) VALUES(?,?)")
                    ->execute(['2026.12.27.1', $now]);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $ex) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $ex;
        }
    }

    if (!$hasMigration($pdo, '2026.12.27.2')) {
        // Keputusan Bagus 27 Desember 2026 pukul 22.36 WIB: gratis full
        // 1 bulan, bukan 7 hari. Akun trial yang belum pernah membayar
        // diperpanjang sampai 30 hari sejak trial mulai, termasuk yang
        // trial 7 harinya baru berakhir, supaya perlakuan adil. Akun yang
        // sudah pernah membayar tidak diubah masa aktif berbayarnya.
        $now = date('c');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!$hasMigration($pdo, '2026.12.27.2')) {
                $rows = $pdo->query("SELECT id, trial_started_at, sub_until FROM accounts
                    WHERE role='tenant' AND trial_started_at IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM payment_orders p
                        WHERE p.account_id=accounts.id AND p.status='paid')")->fetchAll();
                foreach ($rows as $row) {
                    $until = trial_until_date((string)$row['trial_started_at']);
                    if ((string)$row['sub_until'] >= $until) continue;
                    $days = (int)floor((strtotime($until) - strtotime((string)$row['sub_until'])) / 86400);
                    $pdo->prepare("UPDATE accounts SET sub_until=? WHERE id=?")
                        ->execute([$until, (int)$row['id']]);
                    $pdo->prepare("INSERT INTO subscription_events(account_id,kind,days,until_date,note,actor_id,at) VALUES(?,?,?,?,?,?,?)")
                        ->execute([(int)$row['id'], 'trial_1_bulan', $days, $until,
                            'Gratis full 1 bulan keputusan Bagus 27 Desember 2026. Trial lama diperpanjang sampai 30 hari sejak trial mulai.',
                            null, $now]);
                    $pdo->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
                        ->execute([(int)$row['id'], 'trial_1_bulan',
                            'sub_until ' . $row['sub_until'] . ' menjadi ' . $until, $now]);
                }
                $pdo->prepare("INSERT INTO schema_migrations(version, applied_at) VALUES(?,?)")
                    ->execute(['2026.12.27.2', $now]);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $ex) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $ex;
        }
    }

    if (!$hasMigration($pdo, '2027.01.01.1')) {
        // Anti account pre-hijacking untuk akun yang sudah ada sebelum
        // perbaikan. Tenant belum terverifikasi bisa saja didaftarkan
        // orang lain memakai email korban, jadi kata sandi dan sesinya
        // dicabut sekali di sini. Sesudah migrasi ini, verifikasi
        // pertama juga mencabut kredensial pra-verifikasi di
        // mark_email_verified. Tenant yang sudah terverifikasi dan
        // admin tidak diubah migrasi ini.
        $now = date('c');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!$hasMigration($pdo, '2027.01.01.1')) {
                revoke_unverified_tenant_credentials($pdo);
                $pdo->prepare("INSERT INTO schema_migrations(version, applied_at) VALUES(?,?)")
                    ->execute(['2027.01.01.1', $now]);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $ex) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $ex;
        }
    }

    if (!$hasMigration($pdo, '2027.01.02.1')) {
        // Akun lama yang kata sandinya memang tidak diketahui pemilik.
        // Daftar Google dan klaim Google yang mencabut kredensial
        // pra-verifikasi meninggalkan hash acak. Verifikasi email tanpa
        // kata sandi baru juga begitu. Jangan tandai akun email kata
        // sandi yang kemudian menautkan Google, kata sandinya nyata.
        $now = date('c');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!$hasMigration($pdo, '2027.01.02.1')) {
                $pdo->exec("UPDATE accounts SET password_is_set=0
                    WHERE role='tenant' AND id IN (
                        SELECT account_id FROM audit_log
                        WHERE action='daftar_google'
                           OR (action IN ('google_login','email_verified')
                               AND detail LIKE '%kredensial_praverifikasi_dicabut%')
                           OR (action='email_verified'
                               AND detail LIKE '%tautan_reset_dikirim%')
                    ) AND id NOT IN (
                        SELECT account_id FROM audit_log
                        WHERE action IN ('password_change','password_reset_done','password_setup_done')
                    )");
                $pdo->prepare("INSERT INTO schema_migrations(version, applied_at) VALUES(?,?)")
                    ->execute(['2027.01.02.1', $now]);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $ex) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $ex;
        }
    }

    if (!$hasMigration($pdo, '2027.01.02.2')) {
        // Migrasi pending_plan lama ke tabel antrean subscription_segments
        // agar perubahan paket berlapis tidak saling menimpa.
        $now = date('c');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!$hasMigration($pdo, '2027.01.02.2')) {
                $rows = $pdo->query("SELECT id, plan, sub_until, pending_plan, pending_plan_at
                    FROM accounts WHERE role='tenant' AND pending_plan IS NOT NULL AND pending_plan<>''
                    AND pending_plan_at IS NOT NULL AND pending_plan_at<>''")->fetchAll();
                foreach ($rows as $row) {
                    $pendingAt = (string)$row['pending_plan_at'];
                    $subUntil = (string)$row['sub_until'];
                    if ($subUntil <= $pendingAt) continue;
                    $startsAt = date('Y-m-d', strtotime('+1 day', strtotime($pendingAt)));
                    $pdo->prepare("INSERT INTO subscription_segments(account_id,plan,starts_at,ends_at,order_id,created_at)
                        VALUES(?,?,?,?,NULL,?)")
                        ->execute([(int)$row['id'], (string)$row['pending_plan'], $startsAt, $subUntil, $now]);
                }
                $pdo->prepare("INSERT INTO schema_migrations(version, applied_at) VALUES(?,?)")
                    ->execute(['2027.01.02.2', $now]);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $ex) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            throw $ex;
        }
    }

    ensure_admin_from_env($pdo);
    return $pdo;
}
/**
 * Admin tunggal bersumber dari environment.
 *
 * Aturan rotasi yang ditegakkan di sini:
 * 1. Email admin environment yang belum punya akun dibuat sebagai admin.
 * 2. Admin lama lain mana pun dinonaktifkan pada saat yang sama, perannya
 *    diturunkan, statusnya disuspend, versi sesinya dinaikkan, dan token
 *    reset serta verifikasinya digugurkan. Mengganti email admin di
 *    environment karena itu tidak pernah meninggalkan admin kedua yang
 *    masih hidup.
 * 3. Kata sandi environment yang berubah untuk email admin yang sama
 *    mengganti hash kata sandi dan menaikkan versi sesi, jadi sesi admin
 *    lama ikut gugur. Perubahan dideteksi lewat sidik HMAC, bukan dengan
 *    memeriksa hash kata sandi pada setiap permintaan.
 * 4. Email environment yang ternyata milik akun tenant ditolak keras.
 *    Akun tenant tidak pernah naik menjadi admin diam diam.
 * 5. Admin yang disuspend manual tidak dihidupkan lagi oleh environment.
 *    Jalan keluarnya rotasi email admin lewat environment.
 * 6. Rotasi email menghapus TOTP dan recovery codes admin lama dan akun
 *    tujuan, jadi admin baru wajib aktivasi TOTP sendiri pada mode totp
 *    dan bekas admin tidak menyimpan faktor kedua yang bisa hidup lagi
 *    saat rotasi balik. Rotasi kata sandi untuk email yang sama
 *    mempertahankan TOTP, sesi lama tetap gugur lewat versi sesi.
 * 7. Rotasi email, pemulihan admin lama, penonaktifan admin lama, dan
 *    rotasi kata sandi admin lewat environment menghapus tautan Google
 *    akun terkait. Admin menautkan ulang Google hanya sesudah masuk
 *    dengan kata sandi dan memenuhi TOTP, jadi jalan pemulihan admin
 *    tidak bisa dilewati identitas Google lama.
 * Environment kosong tidak menghapus admin yang sudah ada, supaya salah
 * konfigurasi sesaat tidak mengunci panel. Prosedur rotasi aman ada di
 * docs/production-runbook.md.
 */
function delete_admin_totp_rows(PDO $pdo, int $accountId): void {
    $pdo->prepare("DELETE FROM admin_recovery_codes WHERE account_id=?")
        ->execute([$accountId]);
    $pdo->prepare("DELETE FROM admin_totp WHERE account_id=?")
        ->execute([$accountId]);
}
/**
 * Cabut kredensial semua tenant yang emailnya belum terverifikasi.
 * Dipakai migrasi anti account pre-hijacking satu kali: kata sandi
 * pendaftar pertama diacak, sesi lama gugur lewat session_version,
 * token reset dan verifikasi lama gugur, tautan Google lama dihapus.
 * Akun dan datanya tidak dihapus. Pemilik email tetap bisa masuk
 * lewat tautan verifikasi baru yang meminta kata sandi baru, tautan
 * reset, atau klaim Google. Mengembalikan jumlah akun yang dicabut.
 * Pemanggil wajib berada di dalam transaksi tulis.
 */
function revoke_unverified_tenant_credentials(PDO $pdo): int {
    $rows = $pdo->query("SELECT id FROM accounts
        WHERE role='tenant' AND email_verified_at IS NULL")->fetchAll();
    $now = date('c');
    foreach ($rows as $row) {
        $accountId = (int)$row['id'];
        $pdo->prepare("UPDATE accounts SET pass_hash=?, password_changed_at=?,
                password_is_set=0, session_version=session_version+1
            WHERE id=? AND role='tenant' AND email_verified_at IS NULL")
            ->execute([password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                $now, $accountId]);
        $pdo->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), $accountId]);
        $pdo->prepare("UPDATE email_verifications SET used_at=? WHERE account_id=? AND used_at IS NULL")
            ->execute([time(), $accountId]);
        delete_oauth_identity_rows($pdo, $accountId);
        $pdo->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
            ->execute([$accountId, 'kredensial_praverifikasi_dicabut',
                'migrasi anti pre-hijacking, pemilik masuk lewat verifikasi reset atau Google',
                $now]);
    }
    return count($rows);
}
function delete_oauth_identity_rows(PDO $pdo, int $accountId): void {
    $pdo->prepare("DELETE FROM oauth_identities WHERE account_id=?")
        ->execute([$accountId]);
}
function ensure_admin_from_env(PDO $pdo): void {
    $adminEmail = strtolower(trim(envv('MIKHMON_ADMIN_EMAIL')));
    $adminPass = envv('MIKHMON_ADMIN_PASSWORD');
    if ($adminEmail === '' || $adminPass === '') return;
    if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('MIKHMON_ADMIN_EMAIL tidak valid.');
    }
    if (strlen($adminPass) < 14 && app_env() === 'production') {
        throw new RuntimeException('MIKHMON_ADMIN_PASSWORD production minimal 14 karakter.');
    }
    if (strlen($adminPass) > 72) {
        throw new RuntimeException('MIKHMON_ADMIN_PASSWORD maksimal 72 byte.');
    }
    $fingerprint = hash_hmac('sha256', $adminPass, app_key_derived('admin-env-fingerprint'));
    // Jalur cepat baca saja. Keadaan yang sudah beres tidak membuka
    // transaksi tulis pada setiap permintaan.
    $st = $pdo->prepare("SELECT * FROM accounts WHERE email=?");
    $st->execute([$adminEmail]);
    $settled = $st->fetch() ?: null;
    $st->closeCursor();
    if ($settled && ($settled['role'] ?? '') === 'admin'
        && hash_equals((string)($settled['admin_env_fingerprint'] ?? ''), $fingerprint)) {
        $stOthers = $pdo->prepare("SELECT COUNT(*) c FROM accounts WHERE role='admin' AND id<>?");
        $stOthers->execute([(int)$settled['id']]);
        $otherAdmins = (int)($stOthers->fetch()['c'] ?? 0);
        $stOthers->closeCursor();
        if ($otherAdmins === 0) return;
    }
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $st = $pdo->prepare("SELECT * FROM accounts WHERE email=?");
        $st->execute([$adminEmail]);
        $current = $st->fetch() ?: null;
        $restoreFormerAdmin = false;
        if ($current && ($current['role'] ?? '') !== 'admin') {
            // Satu satunya pengecualian adalah admin lama yang pernah
            // dinonaktifkan rotasi environment dan masih suspend.
            // Rotasi balik ke email itu memulihkannya sebagai admin.
            // Akun tenant biasa tetap ditolak keras.
            $stMark = $pdo->prepare("SELECT COUNT(*) c FROM audit_log
                WHERE account_id=? AND action='admin_env_dinonaktifkan'");
            $stMark->execute([(int)$current['id']]);
            $restoreFormerAdmin = ($current['status'] ?? '') === 'suspended'
                && (int)$stMark->fetch()['c'] > 0;
            if (!$restoreFormerAdmin) {
                throw new RuntimeException(
                    'MIKHMON_ADMIN_EMAIL milik akun tenant. Pakai email khusus admin, akun tenant tidak dinaikkan menjadi admin.');
            }
        }
        $now = date('c');
        if (!$current) {
            $pdo->prepare("INSERT INTO accounts(name,business,email,pass_hash,role,plan,sub_until,created_at,email_verified_at,status,password_changed_at,password_is_set,admin_env_fingerprint) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute(['Admin Vandiza', 'Vandiza Tech', $adminEmail,
                    password_hash($adminPass, PASSWORD_DEFAULT), 'admin', 'admin',
                    '2999-12-31', $now, $now, 'active', $now, 1, $fingerprint]);
            $currentId = (int)$pdo->lastInsertId();
            delete_admin_totp_rows($pdo, $currentId);
            delete_oauth_identity_rows($pdo, $currentId);
            $pdo->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
                ->execute([$currentId, 'admin_env_dibuat', $adminEmail, $now]);
        } elseif ($restoreFormerAdmin) {
            $currentId = (int)$current['id'];
            // Akun tujuan rotasi email wajib aktivasi TOTP baru. Faktor
            // kedua lama akun ini tidak pernah dihidupkan kembali.
            delete_admin_totp_rows($pdo, $currentId);
            delete_oauth_identity_rows($pdo, $currentId);
            $pdo->prepare("UPDATE accounts SET role='admin', plan='admin', status='active',
                    sub_until='2999-12-31', pass_hash=?, password_changed_at=?, password_is_set=1,
                    session_version=session_version+1, admin_env_fingerprint=? WHERE id=?")
                ->execute([password_hash($adminPass, PASSWORD_DEFAULT), $now,
                    $fingerprint, $currentId]);
            $pdo->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
                ->execute([$currentId, 'admin_env_dipulihkan',
                    $adminEmail . ' dipulihkan lewat rotasi environment, sesi lama dicabut', $now]);
        } else {
            $currentId = (int)$current['id'];
            $storedFingerprint = (string)($current['admin_env_fingerprint'] ?? '');
            if (!hash_equals($storedFingerprint, $fingerprint)) {
                if (password_verify($adminPass, (string)$current['pass_hash'])) {
                    // Kata sandi sama, sidik baru pertama kali dicatat.
                    // Sesi yang berjalan tidak diganggu.
                    $pdo->prepare("UPDATE accounts SET admin_env_fingerprint=? WHERE id=?")
                        ->execute([$fingerprint, $currentId]);
                } else {
                    $pdo->prepare("UPDATE accounts SET pass_hash=?, password_changed_at=?, password_is_set=1,
                            session_version=session_version+1, admin_env_fingerprint=? WHERE id=?")
                        ->execute([password_hash($adminPass, PASSWORD_DEFAULT), $now,
                            $fingerprint, $currentId]);
                    $pdo->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
                        ->execute([time(), $currentId]);
                    delete_oauth_identity_rows($pdo, $currentId);
                    $pdo->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
                        ->execute([$currentId, 'admin_env_rotasi_kata_sandi',
                            $adminEmail . ' sesi lama dicabut', $now]);
                }
            }
        }
        $others = $pdo->prepare("SELECT id, email FROM accounts WHERE role='admin' AND id<>?");
        $others->execute([$currentId]);
        foreach ($others->fetchAll() as $old) {
            $oldId = (int)$old['id'];
            delete_admin_totp_rows($pdo, $oldId);
            delete_oauth_identity_rows($pdo, $oldId);
            $pdo->prepare("UPDATE accounts SET role='tenant', plan='standar', status='suspended',
                    sub_until=?, session_version=session_version+1, admin_env_fingerprint=NULL WHERE id=?")
                ->execute([date('Y-m-d', strtotime('-1 day')), $oldId]);
            $pdo->prepare("UPDATE password_resets SET used_at=? WHERE account_id=? AND used_at IS NULL")
                ->execute([time(), $oldId]);
            $pdo->prepare("UPDATE email_verifications SET used_at=? WHERE account_id=? AND used_at IS NULL")
                ->execute([time(), $oldId]);
            $pdo->prepare("INSERT INTO audit_log(account_id,action,detail,at) VALUES(?,?,?,?)")
                ->execute([$oldId, 'admin_env_dinonaktifkan',
                    'admin lama ' . $old['email'] . ' digantikan ' . $adminEmail
                    . ', sesi dicabut', $now]);
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
}

/**
 * Daftar proxy tepercaya dari MIKHMON_TRUSTED_PROXIES, dipisah koma,
 * tiap entri alamat IP atau CIDR IPv4 dan IPv6. Kosong berarti tidak
 * ada proxy yang dipercaya dan header forwarded selalu diabaikan.
 * Konfigurasi lama MIKHMON_TRUST_PROXY tidak lagi dipercaya, karena
 * nilai 1 saja tidak menyebut proxy mana yang boleh dipercaya.
 * Entri tidak valid dan rentang semua alamat ditolak keras supaya
 * salah konfigurasi terlihat saat deploy, bukan diam diam membuka
 * pemalsuan alamat IP klien.
 */
function trusted_proxy_cidrs(): array {
    static $parsed = null;
    static $parsedRaw = null;
    $raw = trim(envv('MIKHMON_TRUSTED_PROXIES'));
    if ($parsed !== null && $parsedRaw === $raw) return $parsed;
    $parsed = [];
    $parsedRaw = $raw;
    if ($raw === '') return $parsed;
    foreach (explode(',', $raw) as $entry) {
        $entry = trim($entry);
        if ($entry === '') continue;
        $parts = explode('/', $entry, 2);
        $ip = trim($parts[0]);
        $packed = inet_pton($ip);
        if ($packed === false) {
            throw new RuntimeException('MIKHMON_TRUSTED_PROXIES berisi entri tidak valid: ' . $entry);
        }
        $maxBits = strlen($packed) * 8;
        $bits = isset($parts[1]) ? trim($parts[1]) : (string)$maxBits;
        if (!preg_match('/^\d{1,3}$/', $bits) || (int)$bits > $maxBits) {
            throw new RuntimeException('MIKHMON_TRUSTED_PROXIES berisi CIDR tidak valid: ' . $entry);
        }
        if ((int)$bits === 0) {
            throw new RuntimeException('MIKHMON_TRUSTED_PROXIES tidak boleh mempercayai semua alamat.');
        }
        $parsed[] = ['packed' => $packed, 'bits' => (int)$bits];
    }
    return $parsed;
}
function ip_in_cidr(string $ip, array $cidr): bool {
    $packed = inet_pton($ip);
    if ($packed === false || strlen($packed) !== strlen($cidr['packed'])) return false;
    $bits = $cidr['bits'];
    $fullBytes = intdiv($bits, 8);
    if ($fullBytes > 0
        && substr($packed, 0, $fullBytes) !== substr($cidr['packed'], 0, $fullBytes)) {
        return false;
    }
    $restBits = $bits % 8;
    if ($restBits === 0) return true;
    $mask = (0xFF << (8 - $restBits)) & 0xFF;
    return (ord($packed[$fullBytes]) & $mask) === (ord($cidr['packed'][$fullBytes]) & $mask);
}
function ip_is_trusted_proxy(string $ip): bool {
    foreach (trusted_proxy_cidrs() as $cidr) {
        if (ip_in_cidr($ip, $cidr)) return true;
    }
    return false;
}
function remote_addr(): string {
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}
/**
 * Alamat IP klien yang benar di belakang Caddy.
 *
 * Header X-Forwarded-For hanya dibaca bila alamat TCP langsung,
 * REMOTE_ADDR, termasuk proxy tepercaya eksplisit. Rantai dibaca dari
 * kanan, entri proxy tepercaya dilewati, entri pertama yang bukan
 * proxy tepercaya adalah klien. Alamat palsu yang disisipkan klien di
 * kiri rantai karena itu tidak pernah dipakai. Header rusak, terlalu
 * panjang, atau proxy tidak tepercaya berarti alamat TCP langsung
 * yang dipakai.
 */
function canonical_ip(string $ip): string {
    $packed = @inet_pton($ip);
    if ($packed === false) return '';
    $norm = @inet_ntop($packed);
    return is_string($norm) ? $norm : '';
}
function client_ip(): string {
    $remoteRaw = remote_addr();
    $remote = canonical_ip($remoteRaw);
    if ($remote === '' || !ip_is_trusted_proxy($remote)) return $remote !== '' ? $remote : $remoteRaw;
    $header = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($header === '') return $remote;
    $chain = array_map('trim', explode(',', $header));
    // Baca murni dari kanan ke kiri agar entri palsu atau rusak yang
    // disisipkan klien di kiri rantai tidak pernah memaksa jatuhnya IP
    // ke alamat proxy. Batasi maksimal 10 hop proxy tepercaya dari kanan.
    $hops = 0;
    for ($i = count($chain) - 1; $i >= 0; $i--) {
        $entry = canonical_ip($chain[$i]);
        if ($entry === '') return $remote;
        if (!ip_is_trusted_proxy($entry)) return $entry;
        $hops++;
        if ($hops >= 10) return $remote;
    }
    return $remote;
}
/**
 * Permintaan datang lewat HTTPS langsung, atau lewat proxy tepercaya
 * yang menyatakan skema aslinya https. Nilai terakhir pada header
 * forwarded yang dipakai, sama seperti rantai alamat IP.
 */
function request_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    $remote = remote_addr();
    if ($remote === '' || !ip_is_trusted_proxy($remote)) return false;
    $proto = trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    if ($proto === '') return false;
    $parts = array_map('trim', explode(',', $proto));
    return strtolower((string)end($parts)) === 'https';
}

/**
 * Batas laju atomik untuk endpoint mahal dan sensitif.
 * $limits berisi daftar [kunci, maksimal, jendela detik] atau
 * [kunci, maksimal, jendela detik, bobot]. Mengembalikan true bila
 * permintaan boleh lanjut, dan mencatatnya dalam transaksi yang sama
 * dengan pemeriksaannya. Permintaan yang melewati batas tidak dicatat
 * lagi supaya jendelanya bisa benar benar lewat.
 */
function rate_limit_allow(array $limits): bool {
    if ($limits === []) return true;
    $db = central_db();
    $now = time();
    $db->exec('BEGIN IMMEDIATE');
    try {
        foreach ($limits as $limit) {
            [$key, $max, $window] = $limit;
            $weight = max(1, (int)($limit[3] ?? 1));
            $st = $db->prepare("SELECT COALESCE(SUM(weight),0) total FROM rate_limit_events WHERE bucket_key=? AND at>?");
            $st->execute([$key, $now - (int)$window]);
            if ((int)$st->fetch()['total'] + $weight > (int)$max) {
                $db->exec('ROLLBACK');
                return false;
            }
        }
        foreach ($limits as $limit) {
            [$key, $max, $window] = $limit;
            $weight = max(1, (int)($limit[3] ?? 1));
            $db->prepare("INSERT INTO rate_limit_events(bucket_key,weight,at) VALUES(?,?,?)")
                ->execute([$key, $weight, $now]);
        }
        $db->exec('COMMIT');
        return true;
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
}
/**
 * Kembalikan satu catatan rate_limit_allow untuk tiap bucket.
 * Dipakai login yang berhasil: gerbang burst tetap atomik saat
 * percobaan masuk, tetapi keberhasilan tidak ikut menghabiskan
 * jendela, jadi banyak operator sah di belakang NAT yang sama
 * tidak saling mengunci. Percobaan gagal tetap tercatat penuh.
 */
function rate_limit_refund(array $limits): void {
    if ($limits === []) return;
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        foreach ($limits as $limit) {
            $db->prepare("DELETE FROM rate_limit_events WHERE id = (
                SELECT id FROM rate_limit_events WHERE bucket_key=? ORDER BY at DESC, id DESC LIMIT 1)")
                ->execute([(string)$limit[0]]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
}
/**
 * Batas laju per akun dan per alamat IP klien sekaligus untuk satu
 * endpoint. Alamat IP di-hash pada kunci bucket.
 */
function expensive_rate_allow(string $bucket, int $accountId, int $accountMax,
        int $accountWindow, int $ipMax, int $ipWindow, int $weight = 1): bool {
    $ip = client_ip();
    return rate_limit_allow([
        [$bucket . ':akun:' . $accountId, $accountMax, $accountWindow, $weight],
        [$bucket . ':ip:' . hash('sha256', $ip), $ipMax, $ipWindow, $weight],
    ]);
}

/**
 * Generate voucher dibatasi jumlah permintaan dan jumlah vouchernya,
 * karena satu permintaan bisa membuat 5.000 voucher dan menyinkronkan
 * semuanya ke router.
 */
function generate_voucher_rate_allow(int $accountId, int $qty): bool {
    $ipKey = hash('sha256', client_ip());
    return rate_limit_allow([
        ['generate-voucher:akun:' . $accountId, 20, 3600],
        ['generate-voucher:ip:' . $ipKey, 60, 3600],
        ['generate-voucher-jumlah:akun:' . $accountId, 15000, 3600, max(1, $qty)],
        ['generate-voucher-jumlah:ip:' . $ipKey, 30000, 3600, max(1, $qty)],
    ]);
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
            $tmp = $f . '.tmp.' . bin2hex(random_bytes(4));
            if (file_put_contents($tmp, bin2hex(random_bytes(32)), LOCK_EX) !== false) {
                @chmod($tmp, 0600);
                if (!@rename($tmp, $f)) @unlink($tmp);
            }
        }
        $k = trim((string)@file_get_contents($f));
    }
    if (strlen($k) < 32 && app_env() === 'production') {
        throw new RuntimeException('MIKHMON_APP_KEY production minimal 32 karakter.');
    }
    return hash('sha256', $k, true);
}
function app_key_derived(string $context): string {
    return hash_hkdf('sha256', app_key(), 32, 'mikhmon:' . $context);
}
function is_encrypted_secret(string $value): bool {
    return str_starts_with($value, 'gcm2:') || str_starts_with($value, 'gcm:');
}
function encrypt_secret(string $plain, string $aad = ''): string {
    $iv = random_bytes(12); $tag = '';
    $key = app_key_derived('secret-enc-v2');
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
    if ($ct === false) throw new RuntimeException('Enkripsi secret gagal.');
    return 'gcm2:' . base64_encode($iv . $tag . $ct);
}
function decrypt_secret(string $enc, string $aad = ''): string {
    if (str_starts_with($enc, 'gcm2:')) {
        $raw = base64_decode(substr($enc, 5), true);
        if ($raw === false || strlen($raw) < 28) return '';
        $key = app_key_derived('secret-enc-v2');
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16), $aad);
        return $pt === false ? '' : $pt;
    }
    if (str_starts_with($enc, 'gcm:')) {
        $raw = base64_decode(substr($enc, 4), true);
        if ($raw === false || strlen($raw) < 28) return '';
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16));
        return $pt === false ? '' : $pt;
    }
    // Ciphertext non-GCM tanpa autentikasi (CBC lama) ditolak demi keamanan.
    return '';
}
/**
 * Denylist eksplisit alamat tujuan router. FILTER_FLAG_NO_PRIV_RANGE
 * PHP tidak mencakup CGNAT 100.64.0.0/10 dan beberapa rentang khusus
 * lain, jadi rentang di bawah ini ditolak sendiri, tidak bergantung
 * pada definisi privat PHP. Mencakup privat, loopback, link-local,
 * CGNAT, multicast, reserved, dokumentasi, benchmark, NAT64, 6to4,
 * Teredo, ORCHID, dan alamat metadata cloud yang dikenal.
 */
function ip_is_denied_for_router(string $ip): bool {
    $packed = inet_pton($ip);
    if ($packed === false) return true;
    // IPv4-mapped dan IPv4-compatible IPv6 dinilai dari IPv4 di dalamnya.
    if (strlen($packed) === 16
        && (substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"
            || substr($packed, 0, 12) === str_repeat("\x00", 12))) {
        $ip = long2ip(unpack("N", substr($packed, 12))[1]);
        $packed = inet_pton($ip);
    }
    $cidrs = strlen($packed) === 4 ? [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
        '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4',
    ] : [
        '::1/128', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64',
        '2001::/32', '2001:db8::/32', '2001:10::/28', '2001:20::/28',
        '2002::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];
    foreach ($cidrs as $cidr) {
        [$net, $bits] = explode('/', $cidr);
        if (ip_in_cidr($ip, ['packed' => inet_pton($net), 'bits' => (int)$bits])) {
            return true;
        }
    }
    // Alamat metadata cloud, sebagian sudah tertutup rentang di atas,
    // disebut eksplisit agar tidak lolos bila rentang berubah.
    if (in_array($ip, ['169.254.169.254', '169.254.170.2',
        '100.100.100.200', 'fd00:ec2::254'], true)) return true;
    // Alamat host dan container sendiri tidak boleh menjadi tujuan
    // router. MIKHMON_OWN_IPS diisi deploy dengan IP publik host dan
    // IP container atau jaringan internal yang dikenal.
    foreach (own_host_ips() as $own) {
        if (inet_pton($own) === $packed) return true;
    }
    // Lapisan kedua definisi privat dan reserved PHP.
    return !filter_var($ip, FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}
/**
 * Alamat host sendiri dari MIKHMON_OWN_IPS yang bentuknya IP valid.
 * Dipakai penolakan SSRF dan peringatan /readyz production. Nilai
 * kosong, hanya koma atau spasi, dan nilai bukan IP menghasilkan
 * daftar kosong, jadi konfigurasi rusak terlihat sebagai belum diisi.
 */
function configured_own_ips(): array {
    $ips = [];
    foreach (explode(',', envv('MIKHMON_OWN_IPS')) as $candidate) {
        $candidate = trim($candidate);
        if (filter_var($candidate, FILTER_VALIDATE_IP)) $ips[] = $candidate;
    }
    return array_values(array_unique($ips));
}
function own_host_ips(): array {
    static $hostIps = null;
    if ($hostIps === null) {
        $hostIps = [];
        $hostname = gethostname();
        if ($hostname !== false && $hostname !== '') {
            foreach (gethostbynamel($hostname) ?: [] as $candidate) $hostIps[] = $candidate;
        }
    }
    $ips = array_merge($hostIps, configured_own_ips());
    $serverAddr = trim((string)($_SERVER['SERVER_ADDR'] ?? ''));
    if (filter_var($serverAddr, FILTER_VALIDATE_IP)) $ips[] = $serverAddr;
    return array_values(array_unique($ips));
}
function resolve_public_ips(string $host): array {
    $host = trim($host);
    if ($host === '' || preg_match('/\s/', $host)) return [];
    $lower = strtolower(rtrim($host, '.'));
    if (in_array($lower, ['localhost', 'metadata.google.internal',
        'metadata.goog'], true)) return [];
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) $ips = [$host];
    else {
        if (!preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/i', $host)) {
            return [];
        }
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
    if ($ips === []) return [];
    // Satu alamat hasil resolusi yang ditolak menggugurkan semuanya,
    // agar DNS yang mencampur alamat publik dan internal tidak bisa
    // dipakai memilih alamat internal pada koneksi berikutnya.
    foreach ($ips as $ip) {
        if (ip_is_denied_for_router($ip)) return [];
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
function queue_email(string $recipient, string $subject, string $body,
        string $kind = 'general', ?int $sensitiveExpiresAt = null): void {
    if (!in_array($kind, ['general', 'email_verification', 'password_reset', 'password_setup'], true)) {
        $kind = 'general';
    }
    $storedBody = in_array($kind, sensitive_email_kinds(), true)
        ? encrypt_secret($body, 'outbox:' . $kind)
        : $body;
    central_db()->prepare("INSERT INTO email_outbox(recipient,subject,body,status,available_at,created_at,kind,sensitive_expires_at)
        VALUES(?,?,?,'pending',?,?,?,?)")
        ->execute([$recipient, $subject, $storedBody, time(), date('c'), $kind,
            $kind === 'general' ? null : $sensitiveExpiresAt]);
}
function email_outbox_decrypt_body(string $storedBody, string $kind): string {
    if (is_encrypted_secret($storedBody)) {
        $plain = decrypt_secret($storedBody, 'outbox:' . $kind);
        if ($plain !== '') return $plain;
        return decrypt_secret($storedBody);
    }
    return $storedBody;
}
function sensitive_email_kinds(): array {
    return ['email_verification', 'password_reset', 'password_setup'];
}
function email_outbox_scrubbed_body(): string {
    return '[isi email berisi tautan token sudah dihapus dari outbox]';
}
/**
 * Hapus isi email bertoken yang sudah terkirim, sudah mati, atau tokennya
 * sudah kedaluwarsa. Baris metadata tetap ada untuk audit pengiriman,
 * tetapi tautan token tidak tinggal di database sesudah tidak dibutuhkan.
 */
function purge_sensitive_email_outbox(?int $now = null): int {
    $now ??= time();
    $db = central_db();
    $st = $db->prepare("UPDATE email_outbox
        SET body=?, last_error=NULL,
            status=CASE WHEN status IN ('pending','failed') THEN 'dead' ELSE status END
        WHERE kind IN ('email_verification','password_reset','password_setup')
          AND body<>?
          AND (status IN ('sent','dead')
               OR (sensitive_expires_at IS NOT NULL AND sensitive_expires_at<=?))");
    $st->execute([email_outbox_scrubbed_body(), email_outbox_scrubbed_body(), $now]);
    return $st->rowCount();
}
/** Admin dianggap terverifikasi. Tenant wajib punya email_verified_at. */
function account_email_verified(array $account): bool {
    return ($account['role'] ?? '') === 'admin'
        || !empty($account['email_verified_at']);
}
function production_base_url(): string {
    return 'https://mikhmon.vandiza.com';
}
function public_base_url(): string {
    $configured = rtrim(envv('MIKHMON_BASE_URL'), '/');
    if (app_env() === 'production') {
        // Base URL production dikunci ke domain resmi. Header Host dari
        // permintaan tidak pernah dipakai, jadi tautan verifikasi dan reset
        // tidak bisa diarahkan ke domain penyerang lewat Host palsu.
        if ($configured !== production_base_url()) {
            throw new RuntimeException(
                'MIKHMON_BASE_URL production wajib persis ' . production_base_url() . '.');
        }
        return $configured;
    }
    if ($configured !== '') {
        $parts = parse_url($configured);
        if (!in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('MIKHMON_BASE_URL tidak valid.');
        }
        return $configured;
    }
    $https = request_is_https();
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-]+(?::[0-9]{1,5})?$/', $host)) $host = 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host;
}
