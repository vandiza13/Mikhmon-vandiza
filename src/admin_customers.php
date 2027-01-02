<?php
declare(strict_types=1);

/** Manajemen pelanggan untuk panel admin Vandiza. */

function customer_schema(): PDO {
    $db = central_db();
    $db->exec("CREATE TABLE IF NOT EXISTS subscription_events(
        id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL,
        kind TEXT NOT NULL, days INTEGER, until_date TEXT, note TEXT,
        actor_id INTEGER, at TEXT NOT NULL)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_subscription_events_account ON subscription_events(account_id, id)");
    return $db;
}

function customer_days_left(array $r): int {
    return (int)floor((strtotime((string)$r['sub_until']) - strtotime(date('Y-m-d'))) / 86400);
}

/**
 * Status pelanggan. Berbayar ditentukan dari order lunas, bukan dari tanggal saja.
 * Baris $r perlu kolom paid_count dan awaiting_count bila tersedia.
 */
function customer_status(array $r): array {
    $days = customer_days_left($r);
    $paid = (int)($r['paid_count'] ?? 0) > 0;
    if (($r['status'] ?? 'active') !== 'active') {
        return ['key' => 'suspend', 'label' => 'Suspend', 'badge' => 'bad', 'days_left' => $days, 'paid' => $paid];
    }
    if (empty($r['email_verified_at'])) {
        return ['key' => 'belum_verifikasi', 'label' => 'Belum verifikasi email', 'badge' => 'warn', 'days_left' => $days, 'paid' => $paid];
    }
    if ($days < 0) {
        return ['key' => 'kedaluwarsa', 'label' => 'Kedaluwarsa', 'badge' => 'bad', 'days_left' => $days, 'paid' => $paid];
    }
    if (!$paid) {
        return ['key' => 'trial', 'label' => 'Trial', 'badge' => 'warn', 'days_left' => $days, 'paid' => false];
    }
    if ($days <= 7) {
        return ['key' => 'berakhir_segera', 'label' => 'Berakhir segera', 'badge' => 'warn', 'days_left' => $days, 'paid' => true];
    }
    return ['key' => 'aktif', 'label' => 'Aktif', 'badge' => 'good', 'days_left' => $days, 'paid' => true];
}

function customer_paid_exists_sql(): string {
    return "EXISTS (SELECT 1 FROM payment_orders p WHERE p.account_id = accounts.id AND p.status = 'paid')";
}

function customer_summary(): array {
    $db = customer_schema();
    $today = date('Y-m-d');
    $in7 = date('Y-m-d', strtotime('+7 days'));
    $paid = customer_paid_exists_sql();
    $row = $db->query("SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status='active' AND email_verified_at IS NOT NULL AND sub_until >= '$today' AND NOT $paid THEN 1 ELSE 0 END) AS trial,
        SUM(CASE WHEN status='active' AND email_verified_at IS NOT NULL AND sub_until >= '$today' AND $paid THEN 1 ELSE 0 END) AS berbayar_aktif,
        SUM(CASE WHEN status='active' AND email_verified_at IS NOT NULL AND sub_until >= '$today' AND sub_until <= '$in7' THEN 1 ELSE 0 END) AS berakhir_7,
        SUM(CASE WHEN status='active' AND email_verified_at IS NOT NULL AND sub_until < '$today' THEN 1 ELSE 0 END) AS kedaluwarsa,
        SUM(CASE WHEN status='active' AND email_verified_at IS NULL THEN 1 ELSE 0 END) AS belum_verifikasi,
        SUM(CASE WHEN status <> 'active' THEN 1 ELSE 0 END) AS suspend,
        SUM(CASE WHEN EXISTS (SELECT 1 FROM payment_orders p WHERE p.account_id = accounts.id AND p.status IN ('awaiting_verification','manual_review')) THEN 1 ELSE 0 END) AS menunggu_verifikasi
        FROM accounts WHERE role = 'tenant'")->fetch();
    $out = [];
    foreach (['total','trial','berbayar_aktif','berakhir_7','kedaluwarsa','belum_verifikasi','suspend','menunggu_verifikasi'] as $k) {
        $out[$k] = (int)($row[$k] ?? 0);
    }
    return $out;
}

function customer_list(string $q, string $status, string $plan, int $page, int $perPage = 10): array {
    $db = customer_schema();
    $today = date('Y-m-d');
    $in7 = date('Y-m-d', strtotime('+7 days'));
    $paid = customer_paid_exists_sql();
    $where = ["role = 'tenant'"];
    $params = [];
    $q = trim($q);
    if ($q !== '') {
        $where[] = "(business LIKE ? ESCAPE '\\' OR name LIKE ? ESCAPE '\\' OR email LIKE ? ESCAPE '\\')";
        $like = '%' . strtr($q, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        array_push($params, $like, $like, $like);
    }
    if (in_array($plan, ['standar', 'plus'], true)) {
        $where[] = 'plan = ?';
        $params[] = $plan;
    }
    switch ($status) {
        case 'belum_verifikasi':
            $where[] = "status = 'active' AND email_verified_at IS NULL";
            break;
        case 'trial':
            $where[] = "status = 'active' AND email_verified_at IS NOT NULL AND sub_until >= '$today' AND NOT $paid";
            break;
        case 'aktif':
            $where[] = "status = 'active' AND email_verified_at IS NOT NULL AND sub_until >= '$today' AND $paid";
            break;
        case 'berakhir_segera':
            $where[] = "status = 'active' AND email_verified_at IS NOT NULL AND sub_until >= '$today' AND sub_until <= '$in7'";
            break;
        case 'kedaluwarsa':
            $where[] = "status = 'active' AND email_verified_at IS NOT NULL AND sub_until < '$today'";
            break;
        case 'suspend':
            $where[] = "status <> 'active'";
            break;
        case 'menunggu_verifikasi':
            $where[] = "EXISTS (SELECT 1 FROM payment_orders p WHERE p.account_id = accounts.id AND p.status IN ('awaiting_verification','manual_review'))";
            break;
    }
    $whereSql = implode(' AND ', $where);
    $st = $db->prepare("SELECT COUNT(*) c FROM accounts WHERE $whereSql");
    $st->execute($params);
    $total = (int)$st->fetch()['c'];
    $pages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * $perPage;
    $st = $db->prepare("SELECT accounts.*,
        (SELECT COUNT(*) FROM payment_orders p WHERE p.account_id = accounts.id AND p.status = 'paid') AS paid_count,
        (SELECT COUNT(*) FROM payment_orders p WHERE p.account_id = accounts.id AND p.status IN ('awaiting_verification','manual_review')) AS awaiting_count,
        (SELECT MAX(p.paid_at) FROM payment_orders p WHERE p.account_id = accounts.id AND p.status = 'paid') AS last_paid_at
        FROM accounts WHERE $whereSql ORDER BY sub_until ASC, id ASC LIMIT $perPage OFFSET $offset");
    $st->execute($params);
    return ['rows' => $st->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
}

function customer_by_id(int $id): ?array {
    $db = customer_schema();
    $st = $db->prepare("SELECT accounts.*,
        (SELECT COUNT(*) FROM payment_orders p WHERE p.account_id = accounts.id AND p.status = 'paid') AS paid_count,
        (SELECT COUNT(*) FROM payment_orders p WHERE p.account_id = accounts.id AND p.status IN ('awaiting_verification','manual_review')) AS awaiting_count,
        (SELECT MAX(p.paid_at) FROM payment_orders p WHERE p.account_id = accounts.id AND p.status = 'paid') AS last_paid_at
        FROM accounts WHERE id = ? AND role = 'tenant'");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function customer_record_event(int $accountId, string $kind, ?int $days, ?string $until, string $note, int $actorId): void {
    customer_schema()->prepare("INSERT INTO subscription_events(account_id,kind,days,until_date,note,actor_id,at) VALUES(?,?,?,?,?,?,?)")
        ->execute([$accountId, $kind, $days, $until, mb_substr(trim($note), 0, 300), $actorId, date('c')]);
}

function admin_extend_customer(int $id, int $days, string $note, int $actorId): array {
    $days = max(1, min(730, $days));
    $note = trim($note);
    if ($note === '') return ['ok' => false, 'message' => 'Catatan perpanjangan wajib diisi.'];
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $target = customer_by_id($id);
        if (!$target) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Pelanggan tidak ditemukan.'];
        }
        $base = max(strtotime((string)$target['sub_until']), strtotime(date('Y-m-d')));
        $until = date('Y-m-d', strtotime("+$days days", $base));
        $db->prepare("UPDATE accounts SET sub_until = ? WHERE id = ?")->execute([$until, $id]);
        customer_record_event($id, 'perpanjang', $days, $until, $note, $actorId);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit($id, 'admin_perpanjang', "admin $actorId tambah $days hari sampai $until, catatan: " . mb_substr($note, 0, 200));
    return ['ok' => true, 'message' => 'Langganan ' . $target['business'] . ' diperpanjang ' . $days . ' hari sampai ' . $until . '.', 'until' => $until];
}

function admin_expire_customer(int $id, int $actorId): array {
    $until = date('Y-m-d', strtotime('-1 day'));
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $target = customer_by_id($id);
        if (!$target) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Pelanggan tidak ditemukan.'];
        }
        $db->prepare("UPDATE accounts SET sub_until = ?, pending_plan = NULL, pending_plan_at = NULL WHERE id = ?")
            ->execute([$until, $id]);
        $db->prepare("DELETE FROM subscription_segments WHERE account_id = ?")->execute([$id]);
        customer_record_event($id, 'kedaluwarsa', null, $until, 'Ditandai kedaluwarsa oleh admin.', $actorId);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit($id, 'admin_kedaluwarsa', "admin $actorId menandai kedaluwarsa");
    return ['ok' => true, 'message' => 'Langganan ' . $target['business'] . ' ditandai kedaluwarsa.'];
}

function admin_set_customer_suspend(int $id, bool $suspend, int $actorId): array {
    $status = $suspend ? 'suspended' : 'active';
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $target = customer_by_id($id);
        if (!$target) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Pelanggan tidak ditemukan.'];
        }
        if ($suspend) {
            // Suspend mencabut sesi yang sedang berjalan dengan menaikkan
            // versi sesi, dan menggugurkan token reset serta verifikasi
            // yang belum dipakai. Mengaktifkan kembali tidak menghidupkan
            // sesi lama, pelanggan masuk lagi dengan kata sandinya.
            $db->prepare("UPDATE accounts SET status = ?, session_version = session_version + 1 WHERE id = ?")
                ->execute([$status, $id]);
            $db->prepare("UPDATE password_resets SET used_at = ? WHERE account_id = ? AND used_at IS NULL")
                ->execute([time(), $id]);
            $db->prepare("UPDATE email_verifications SET used_at = ? WHERE account_id = ? AND used_at IS NULL")
                ->execute([time(), $id]);
        } else {
            $db->prepare("UPDATE accounts SET status = ? WHERE id = ?")->execute([$status, $id]);
        }
        customer_record_event($id, $suspend ? 'suspend' : 'aktifkan', null, (string)$target['sub_until'],
            $suspend ? 'Akun disuspend admin, sesi dicabut, login ditolak, dan VPN dibekukan.' : 'Akun diaktifkan kembali oleh admin.', $actorId);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit($id, $suspend ? 'admin_suspend' : 'admin_aktifkan', "admin $actorId");
    return ['ok' => true, 'message' => $suspend
        ? 'Akun ' . $target['business'] . ' disuspend. Sesi dicabut, login ditolak, VPN dibekukan.'
        : 'Akun ' . $target['business'] . ' aktif kembali.'];
}

function admin_change_customer_plan(int $id, string $plan, int $actorId): array {
    $plan = $plan === 'plus' ? 'plus' : 'standar';
    $db = central_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $target = customer_by_id($id);
        if (!$target) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'message' => 'Pelanggan tidak ditemukan.'];
        }
        $db->prepare("UPDATE accounts SET plan = ?, pending_plan = NULL, pending_plan_at = NULL WHERE id = ?")
            ->execute([$plan, $id]);
        $db->prepare("DELETE FROM subscription_segments WHERE account_id = ?")->execute([$id]);
        customer_record_event($id, 'ganti_paket', null, (string)$target['sub_until'],
            'Paket ' . plan_label((string)$target['plan']) . ' menjadi ' . plan_label($plan) . '.', $actorId);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        throw $ex;
    }
    audit($id, 'admin_ganti_paket', "admin $actorId paket {$target['plan']} menjadi $plan");
    return ['ok' => true, 'message' => 'Paket ' . $target['business'] . ' diubah menjadi ' . plan_label($plan) . '.'];
}

function admin_send_customer_reset(int $id, int $actorId): array {
    $target = customer_by_id($id);
    if (!$target) return ['ok' => false, 'message' => 'Pelanggan tidak ditemukan.'];
    if (!issue_password_reset($target, true)) {
        return ['ok' => false, 'message' => 'Tautan reset belum bisa dikirim untuk akun ini.'];
    }
    return ['ok' => true, 'message' => 'Tautan reset kata sandi dikirim ke ' . $target['email'] . ', berlaku 30 menit.'];
}

function admin_send_customer_verification(int $id, int $actorId): array {
    $target = customer_by_id($id);
    if (!$target) return ['ok' => false, 'message' => 'Pelanggan tidak ditemukan.'];
    if (!empty($target['email_verified_at'])) {
        return ['ok' => false, 'message' => 'Email pelanggan ini sudah terverifikasi.'];
    }
    if (!issue_email_verification($target, 'admin')) {
        return ['ok' => false, 'message' => 'Tautan verifikasi belum bisa dikirim untuk akun ini.'];
    }
    audit($id, 'admin_kirim_verifikasi', "admin $actorId mengirim tautan verifikasi email");
    return ['ok' => true, 'message' => 'Tautan verifikasi email dikirim ke ' . $target['email'] . ', berlaku 24 jam.'];
}

function customer_fmt_date(?string $value): string {
    if (!$value) return '-';
    $ts = strtotime($value);
    if ($ts === false) return (string)$value;
    $bulan = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Agu',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

function customer_fmt_datetime(?string $value): string {
    if (!$value) return '-';
    $ts = strtotime($value);
    if ($ts === false) return (string)$value;
    return customer_fmt_date($value) . ' ' . date('H:i', $ts) . ' WIB';
}

function customer_days_label(int $days): string {
    if ($days < 0) return 'lewat ' . abs($days) . ' hari';
    if ($days === 0) return 'berakhir hari ini';
    return $days . ' hari lagi';
}

function customer_admin_url(array $params): string {
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null && $v !== 0 && $v !== '0');
    return '/admin' . ($params ? '?' . http_build_query($params) : '') . '#pelanggan';
}

/** Kartu ringkasan, filter, dan tabel pelanggan pada panel admin. */
function admin_customers_section(array $get): string {
    $q = trim((string)($get['q'] ?? ''));
    $status = (string)($get['status'] ?? '');
    if (!in_array($status, ['trial','aktif','berakhir_segera','kedaluwarsa','belum_verifikasi','suspend','menunggu_verifikasi'], true)) $status = '';
    $plan = (string)($get['plan'] ?? '');
    if (!in_array($plan, ['standar','plus'], true)) $plan = '';
    $page = max(1, (int)($get['page'] ?? 1));
    $summary = customer_summary();
    $list = customer_list($q, $status, $plan, $page, 10);

    $cards = [
        ['', 'Total pelanggan', $summary['total'], 'Semua akun terdaftar'],
        ['trial', 'Trial', $summary['trial'], 'Belum pernah bayar'],
        ['aktif', 'Berbayar aktif', $summary['berbayar_aktif'], 'Order lunas, masa aktif jalan'],
        ['berakhir_segera', 'Berakhir 7 hari', $summary['berakhir_7'], 'Perlu ditagih atau diingatkan'],
        ['kedaluwarsa', 'Kedaluwarsa', $summary['kedaluwarsa'], 'Akses operasional terkunci'],
        ['belum_verifikasi', 'Belum verifikasi email', $summary['belum_verifikasi'], 'Trial belum mulai'],
        ['menunggu_verifikasi', 'Menunggu verifikasi', $summary['menunggu_verifikasi'], 'Bukti bayar menunggu dicek'],
        ['suspend', 'Suspend', $summary['suspend'], 'Login ditolak admin'],
    ];
    $html = '<div class="card" id="pelanggan"><div class="card-head"><h2>Manajemen Pelanggan</h2>'
        . '<span class="muted small">Urutan masa aktif berakhir terdekat</span></div>'
        . '<div class="summary-grid">';
    foreach ($cards as [$key, $label, $num, $sub]) {
        $activeCard = $status === $key && ($key !== '' || $q === '' && $plan === '');
        $html .= '<a class="summary-card' . ($activeCard ? ' active-filter' : '') . '" href="'
            . e(customer_admin_url(['status' => $key])) . '"><span class="summary-num">' . (int)$num . '</span>'
            . '<span class="summary-label">' . e($label) . '</span>'
            . '<span class="summary-sub">' . e($sub) . '</span></a>';
    }
    $html .= '</div>';

    $statusOptions = ['' => 'Semua status', 'trial' => 'Trial', 'aktif' => 'Aktif berbayar',
        'berakhir_segera' => 'Berakhir segera', 'kedaluwarsa' => 'Kedaluwarsa',
        'belum_verifikasi' => 'Belum verifikasi email',
        'suspend' => 'Suspend', 'menunggu_verifikasi' => 'Menunggu verifikasi'];
    $html .= '<form method="get" action="/admin" class="filter-grid">'
        . '<div><label>Cari usaha, nama, atau email</label><input name="q" value="' . e($q) . '" placeholder="Cari pelanggan"></div>'
        . '<div><label>Status</label><select name="status">';
    foreach ($statusOptions as $value => $label) {
        $html .= '<option value="' . e($value) . '"' . ($status === $value ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    $html .= '</select></div><div><label>Paket</label><select name="plan">'
        . '<option value="">Semua paket</option>'
        . '<option value="standar"' . ($plan === 'standar' ? ' selected' : '') . '>Standar Rp10.000</option>'
        . '<option value="plus"' . ($plan === 'plus' ? ' selected' : '') . '>Plus Remote Rp15.000</option>'
        . '</select></div>'
        . '<div class="filter-actions"><button class="btn" type="submit">Terapkan</button>'
        . '<a class="btn ghost" href="/admin#pelanggan">Reset</a></div></form>';

    $html .= '<p class="muted small">Menampilkan ' . count($list['rows']) . ' dari ' . $list['total'] . ' pelanggan.</p>'
        . '<div class="table-wrap"><table><tr><th>Pelanggan</th><th>Paket</th><th>Status</th>'
        . '<th>Daftar dan mulai</th><th>Berakhir</th><th>Login terakhir</th><th></th></tr>';
    if (!$list['rows']) {
        $html .= '<tr><td colspan="7" class="muted">Tidak ada pelanggan pada filter ini.</td></tr>';
    }
    foreach ($list['rows'] as $r) {
        $st = customer_status($r);
        $mulai = $r['trial_started_at'] ?: $r['created_at'];
        $html .= '<tr><td><strong>' . e($r['business']) . '</strong><br><span class="muted small">'
            . e($r['name']) . ' · ' . e($r['email']) . '</span>'
            . ((int)$r['awaiting_count'] > 0 ? '<br><span class="badge warn">Bukti bayar menunggu</span>' : '')
            . '</td><td>' . e(plan_label((string)$r['plan'])) . '<br><span class="muted small">' . rupiah(plan_price((string)$r['plan'])) . ' per bulan</span></td>'
            . '<td><span class="badge ' . e($st['badge']) . '">' . e($st['label']) . '</span>'
            . '<br><span class="muted small">' . ($st['paid'] ? 'Sudah pernah bayar' : 'Belum pernah bayar') . '</span></td>'
            . '<td>' . e(customer_fmt_date((string)$r['created_at'])) . '<br><span class="muted small">Mulai ' . e(customer_fmt_date((string)$mulai)) . '</span></td>'
            . '<td>' . e(customer_fmt_date((string)$r['sub_until'])) . '<br><span class="muted small">' . e(customer_days_label($st['days_left'])) . '</span></td>'
            . '<td>' . e(customer_fmt_datetime($r['last_login_at'] ?? null)) . '</td>'
            . '<td><a class="btn ghost small" href="/admin/pelanggan?id=' . (int)$r['id'] . '">Detail</a></td></tr>';
    }
    $html .= '</table></div>';

    if ($list['pages'] > 1) {
        $html .= '<nav class="pagination" aria-label="Halaman pelanggan">';
        for ($i = 1; $i <= $list['pages']; $i++) {
            $url = customer_admin_url(['q' => $q, 'status' => $status, 'plan' => $plan, 'page' => $i > 1 ? $i : '']);
            $html .= '<a class="btn ghost small' . ($i === $list['page'] ? ' current' : '') . '" href="' . e($url) . '">' . $i . '</a>';
        }
        $html .= '</nav>';
    }
    return $html . '</div>';
}

function customer_routers(int $id): array {
    $path = storage_dir() . '/tenants/tenant_' . $id . '.sqlite';
    if (!is_file($path)) return [];
    try {
        $pdo = new PDO('sqlite:file:' . $path . '?mode=ro');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return $pdo->query("SELECT name, host, api_port, mode, identity, routeros_version, last_status, last_seen_at FROM routers ORDER BY id")->fetchAll();
    } catch (Throwable $ex) {
        return [];
    }
}

/** Halaman detail satu pelanggan beserta aksi admin. */
function admin_customer_detail_section(array $r): string {
    $db = customer_schema();
    $id = (int)$r['id'];
    $st = customer_status($r);
    $mulai = $r['trial_started_at'] ?: $r['created_at'];
    $suspended = ($r['status'] ?? 'active') !== 'active';

    $html = '<p><a href="/admin#pelanggan">Kembali ke Manajemen Pelanggan</a></p>'
        . '<div class="page-head"><div><h1>' . e($r['business']) . '</h1>'
        . '<p class="muted">' . e($r['name']) . ' · ' . e($r['email']) . '</p></div>'
        . '<span class="badge ' . e($st['badge']) . '">' . e($st['label']) . '</span></div>'
        . '<div class="detail-grid">'
        . '<div><span>Paket</span><strong>' . e(plan_label((string)$r['plan'])) . ' · ' . rupiah(plan_price((string)$r['plan'])) . '</strong></div>'
        . '<div><span>Pembayaran</span><strong>' . ($st['paid'] ? 'Sudah pernah bayar' : 'Belum pernah bayar, masih trial') . '</strong></div>'
        . '<div><span>Tanggal daftar</span><strong>' . e(customer_fmt_datetime((string)$r['created_at'])) . '</strong></div>'
        . '<div><span>Mulai langganan</span><strong>' . e(customer_fmt_datetime((string)$mulai)) . '</strong></div>'
        . '<div><span>Berakhir</span><strong>' . e(customer_fmt_date((string)$r['sub_until'])) . ' · ' . e(customer_days_label($st['days_left'])) . '</strong></div>'
        . '<div><span>Login terakhir</span><strong>' . e(customer_fmt_datetime($r['last_login_at'] ?? null)) . '</strong></div>'
        . '<div><span>Bayar terakhir</span><strong>' . e(customer_fmt_datetime($r['last_paid_at'] ?? null)) . '</strong></div>'
        . '<div><span>Status akun</span><strong>' . ($suspended ? 'Suspend, login ditolak' : 'Aktif') . '</strong></div>'
        . '<div><span>Email</span><strong>' . (!empty($r['email_verified_at'])
            ? 'Terverifikasi ' . e(customer_fmt_datetime((string)$r['email_verified_at']))
            : 'Belum terverifikasi, trial dan pembayaran terkunci') . '</strong></div>'
        . '</div>';

    $hidden = csrf_field() . '<input type="hidden" name="account_id" value="' . $id . '">'
        . '<input type="hidden" name="back" value="detail">';
    $html .= '<div class="card"><h2>Aksi admin</h2><div class="split">'
        . '<form method="post">' . $hidden . '<h3>Perpanjang masa aktif</h3>'
        . '<label>Tambah hari</label><input name="days" type="number" min="1" max="730" value="30" required>'
        . '<label>Catatan</label><input name="note" required maxlength="300" placeholder="Contoh kompensasi gangguan, pembayaran tunai">'
        . '<p><button class="btn" name="action" value="perpanjang_bebas">Perpanjang</button></p></form>'
        . '<div><h3>Paket dan akun</h3>'
        . '<form method="post" class="row">' . $hidden
        . '<select name="plan" style="width:auto"><option value="standar"' . ($r['plan'] === 'standar' ? ' selected' : '') . '>Standar</option>'
        . '<option value="plus"' . ($r['plan'] === 'plus' ? ' selected' : '') . '>Plus Remote</option></select>'
        . '<button class="btn ghost" name="action" value="paket">Simpan paket</button></form>'
        . '<form method="post" class="row" style="margin-top:12px">' . $hidden
        . '<button class="btn ghost" name="action" value="kirim_reset">Kirim tautan reset kata sandi</button>'
        . (empty($r['email_verified_at'])
            ? '<button class="btn ghost" name="action" value="kirim_verifikasi">Kirim tautan verifikasi email</button>' : '')
        . '<button class="btn ghost" name="action" value="kedaluwarsa">Tandai kedaluwarsa</button>'
        . ($suspended
            ? '<button class="btn" name="action" value="aktifkan">Aktifkan akun</button>'
            : '<button class="btn danger" name="action" value="suspend">Suspend akun</button>')
        . '</form><p class="muted small">Suspend mencabut sesi berjalan, menolak login, dan membekukan VPN. Data pelanggan tetap aman.</p></div>'
        . '</div></div>';

    $stOrders = $db->prepare("SELECT * FROM payment_orders WHERE account_id = ? ORDER BY id DESC LIMIT 50");
    $stOrders->execute([$id]);
    $orders = $stOrders->fetchAll();
    $html .= '<div class="card"><h2>Riwayat order pembayaran</h2><div class="table-wrap"><table>'
        . '<tr><th>Referensi</th><th>Paket dan nominal</th><th>Status</th><th>Waktu</th><th>Bukti</th></tr>';
    if (!$orders) $html .= '<tr><td colspan="5" class="muted">Belum ada order pembayaran. Pelanggan ini masih trial.</td></tr>';
    foreach ($orders as $pay) {
        $html .= '<tr><td><strong>' . e($pay['reference']) . '</strong><br><span class="muted small">' . e(payment_provider_label((string)$pay['provider'])) . '</span>'
            . (!empty($pay['payer_name']) ? '<br><span class="muted small">Nama pembayar: ' . e($pay['payer_name']) . '</span>' : '')
            . (!empty($pay['merchant_txn_id']) ? '<br><span class="muted small">ID merchant: ' . e($pay['merchant_txn_id']) . '</span>' : '') . '</td>'
            . '<td>' . e(plan_label((string)$pay['plan'])) . ' ' . (int)$pay['months'] . ' bulan<br><strong>' . rupiah((int)$pay['amount']) . '</strong>'
            . (!empty($pay['unique_code']) ? '<br><span class="muted small">' . rupiah((int)($pay['base_amount'] ?? 0)) . ' + kode unik ' . rupiah((int)$pay['unique_code']) . '</span>' : '') . '</td>'
            . '<td><span class="badge">' . e(payment_status_label((string)$pay['status'])) . '</span>'
            . (!empty($pay['review_note']) ? '<br><span class="muted small">' . e($pay['review_note']) . '</span>' : '') . '</td>'
            . '<td>Dibuat ' . e(customer_fmt_datetime((string)$pay['created_at']))
            . (!empty($pay['proof_uploaded_at']) ? '<br>Bukti ' . e(customer_fmt_datetime((string)$pay['proof_uploaded_at'])) : '')
            . (!empty($pay['matched_paid_at']) ? '<br>Transaksi ' . e(customer_fmt_datetime((string)$pay['matched_paid_at'])) : '')
            . (!empty($pay['paid_at']) ? '<br>Lunas ' . e(customer_fmt_datetime((string)$pay['paid_at'])) : '') . '</td>'
            . '<td>' . (!empty($pay['proof_file'])
                ? '<a class="btn ghost small" target="_blank" href="/admin/payment-file?kind=proof&reference=' . e(urlencode((string)$pay['reference'])) . '">Lihat bukti</a>'
                : '<span class="muted small">Belum ada</span>') . '</td></tr>';
    }
    $html .= '</table></div></div>';

    $stEvents = $db->prepare("SELECT * FROM subscription_events WHERE account_id = ? ORDER BY id DESC LIMIT 50");
    $stEvents->execute([$id]);
    $events = $stEvents->fetchAll();
    $kindLabel = ['perpanjang' => 'Perpanjangan', 'kedaluwarsa' => 'Ditandai kedaluwarsa',
        'suspend' => 'Suspend', 'aktifkan' => 'Diaktifkan', 'ganti_paket' => 'Ganti paket'];
    $html .= '<div class="card"><h2>Riwayat perpanjangan dan perubahan langganan</h2><div class="table-wrap"><table>'
        . '<tr><th>Waktu</th><th>Perubahan</th><th>Masa aktif sampai</th><th>Catatan</th></tr>';
    if (!$events) $html .= '<tr><td colspan="4" class="muted">Belum ada perubahan langganan oleh admin.</td></tr>';
    foreach ($events as $ev) {
        $html .= '<tr><td>' . e(customer_fmt_datetime((string)$ev['at'])) . '</td>'
            . '<td>' . e($kindLabel[$ev['kind']] ?? $ev['kind']) . ($ev['days'] ? ' ' . (int)$ev['days'] . ' hari' : '') . '</td>'
            . '<td>' . e(customer_fmt_date($ev['until_date'])) . '</td>'
            . '<td>' . e($ev['note'] ?? '') . '</td></tr>';
    }
    $html .= '</table></div></div>';

    $routers = customer_routers($id);
    $html .= '<div class="card"><h2>Router pelanggan</h2><div class="table-wrap"><table>'
        . '<tr><th>Nama</th><th>Alamat</th><th>Mode</th><th>Status terakhir</th><th>Terlihat terakhir</th></tr>';
    if (!$routers) $html .= '<tr><td colspan="5" class="muted">Pelanggan belum mendaftarkan router.</td></tr>';
    foreach ($routers as $router) {
        $html .= '<tr><td><strong>' . e($router['name']) . '</strong>'
            . (!empty($router['identity']) ? '<br><span class="muted small">' . e($router['identity']) . '</span>' : '') . '</td>'
            . '<td>' . e($router['host']) . ':' . (int)$router['api_port'] . '</td>'
            . '<td>' . e($router['mode']) . (!empty($router['routeros_version']) ? '<br><span class="muted small">RouterOS ' . e($router['routeros_version']) . '</span>' : '') . '</td>'
            . '<td>' . e($router['last_status'] ?: 'Belum diuji') . '</td>'
            . '<td>' . e(customer_fmt_datetime($router['last_seen_at'] ?? null)) . '</td></tr>';
    }
    $html .= '</table></div>';

    vpn_schema();
    $allocation = vpn_allocation($id);
    if (!$allocation) {
        $html .= '<p class="muted">VPN tenant belum dibuat.</p></div>';
    } else {
        $stPeers = $db->prepare("SELECT kind, protocol, address, status, last_handshake_at FROM vpn_peers WHERE account_id = ? AND status <> 'revoked' ORDER BY kind");
        $stPeers->execute([$id]);
        $peers = $stPeers->fetchAll();
        $html .= '<h3>VPN tenant</h3><p>Status <span class="badge">' . e($allocation['status']) . '</span> '
            . '<span class="muted small">Router ' . e($allocation['router_ip']) . ':' . (int)$allocation['api_port']
            . ' · Owner ' . e($allocation['owner_ip']) . ' · ' . e($allocation['protocol']) . '</span></p>';
        if ($peers) {
            $html .= '<div class="table-wrap"><table><tr><th>Peer</th><th>Protokol</th><th>Alamat</th><th>Status</th><th>Handshake terakhir</th></tr>';
            foreach ($peers as $peer) {
                $html .= '<tr><td>' . e($peer['kind']) . '</td><td>' . e($peer['protocol']) . '</td>'
                    . '<td>' . e($peer['address']) . '</td><td><span class="badge">' . e($peer['status']) . '</span></td>'
                    . '<td>' . e(customer_fmt_datetime($peer['last_handshake_at'] ?? null)) . '</td></tr>';
            }
            $html .= '</table></div>';
        }
        $html .= '</div>';
    }

    $stAudit = $db->prepare("SELECT * FROM audit_log WHERE account_id = ? OR detail = ? OR detail LIKE ? ORDER BY id DESC LIMIT 50");
    $stAudit->execute([$id, 'tenant ' . $id, 'tenant ' . $id . ' %']);
    $audits = $stAudit->fetchAll();
    $html .= '<div class="card"><h2>Audit terakhir</h2><div class="table-wrap"><table>'
        . '<tr><th>Waktu</th><th>Aktivitas</th><th>Detail</th></tr>';
    if (!$audits) $html .= '<tr><td colspan="3" class="muted">Belum ada audit.</td></tr>';
    foreach ($audits as $log) {
        $html .= '<tr><td>' . e(customer_fmt_datetime((string)$log['at'])) . '</td>'
            . '<td>' . e($log['action']) . '</td><td>' . e($log['detail'] ?? '') . '</td></tr>';
    }
    return $html . '</table></div></div>';
}
