<?php
declare(strict_types=1);

function voucher_themes(): array
{
    return [
        ['slug' => 'klasik-rapi', 'nama' => 'Klasik Rapi', 'deskripsi' => 'Kepala berwarna dengan baris data tersusun seperti tabel layanan.'],
        ['slug' => 'tiket-sobek', 'nama' => 'Tiket Sobek', 'deskripsi' => 'Bagian utama di kiri dan potongan harga di kanan dengan garis sobek.'],
        ['slug' => 'kartu-gelap', 'nama' => 'Kartu Gelap', 'deskripsi' => 'Latar gelap dengan kode besar di tengah dan data ringkas di bawah.'],
        ['slug' => 'minimal-putih', 'nama' => 'Minimal Putih', 'deskripsi' => 'Ruang lega dan garis tipis dengan harga kecil di sudut atas.'],
        ['slug' => 'warna-berani', 'nama' => 'Warna Berani', 'deskripsi' => 'Kepala gradasi mencolok dengan lingkaran harga yang menonjol.'],
        ['slug' => 'tabel-hemat-tinta', 'nama' => 'Tabel Hemat Tinta', 'deskripsi' => 'Tabel padat hitam putih untuk cetak banyak dengan tinta sedikit.'],
    ];
}

function voucher_e($value): string
{
    return htmlspecialchars(str_replace('$(', '$ (', (string) $value), ENT_QUOTES, 'UTF-8');
}

function voucher_rupiah(int $price): string
{
    return 'Rp' . number_format($price, 0, ',', '.');
}

function voucher_code_box(string $code, bool $dark = false): string
{
    $seed = crc32($code);
    $cells = '';
    for ($i = 0; $i < 49; $i++) {
        $filled = (($seed >> ($i % 24)) & 1) === 1 || $i % 9 === 0;
        $color = $filled ? ($dark ? '#ffffff' : '#12303c') : 'transparent';
        $cells .= '<span style="display:block;width:7px;height:7px;background:' . $color . ';"></span>';
    }
    $border = $dark ? '#3d6b7a' : '#c9dde3';
    $labelColor = $dark ? '#bfe3ee' : '#55707a';
    return '<div style="text-align:center;">'
        . '<div style="display:grid;grid-template-columns:repeat(7,7px);gap:1px;width:55px;margin:0 auto;padding:5px;border:1px solid ' . $border . ';border-radius:6px;">' . $cells . '</div>'
        . '<div style="font-size:9px;letter-spacing:1px;text-transform:uppercase;color:' . $labelColor . ';margin-top:4px;">Kode voucher</div>'
        . '<div style="font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12px;font-weight:700;letter-spacing:1px;">' . voucher_e($code) . '</div>'
        . '</div>';
}

function render_voucher(string $slug, array $v, array $brand): string
{
    $username = voucher_e($v['username'] ?? '');
    $password = voucher_e($v['password'] ?? '');
    $profile = voucher_e($v['profile'] ?? '');
    $validity = voucher_e($v['validity'] ?? '');
    $code = (string) ($v['code'] ?? '');
    $price = voucher_rupiah((int) ($v['price'] ?? 0));
    $name = voucher_e($brand['name'] ?? 'Mikhmon');
    $phone = voucher_e($brand['phone'] ?? '');
    $font = 'font-family:Arial,Helvetica,sans-serif;box-sizing:border-box;';
    $mono = 'font-family:ui-monospace,Menlo,Consolas,monospace;';

    if ($slug === 'tiket-sobek') {
        return '<div style="' . $font . 'width:88mm;min-height:42mm;display:flex;background:#ffffff;color:#17333d;border:1px solid #c9dde3;border-radius:10px;overflow:hidden;page-break-inside:avoid;">'
            . '<div style="flex:1;padding:12px 14px;">'
            . '<div style="font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#0b7ea4;font-weight:700;">Voucher internet</div>'
            . '<div style="font-size:17px;font-weight:800;margin:3px 0 8px;">' . $name . '</div>'
            . '<div style="font-size:11px;color:#55707a;">Pengguna</div>'
            . '<div style="' . $mono . 'font-size:16px;font-weight:700;">' . $username . '</div>'
            . '<div style="font-size:11px;color:#55707a;margin-top:6px;">Kata sandi</div>'
            . '<div style="' . $mono . 'font-size:16px;font-weight:700;">' . $password . '</div>'
            . '<div style="font-size:11px;margin-top:8px;">' . $profile . ' &middot; Berlaku ' . $validity . '</div>'
            . '<div style="font-size:11px;color:#55707a;">Bantuan ' . $phone . '</div>'
            . '</div>'
            . '<div style="width:26mm;border-left:2px dashed #9fc6d2;background:#eef7fa;padding:12px 8px;display:flex;flex-direction:column;align-items:center;justify-content:space-between;text-align:center;">'
            . '<div style="font-size:10px;letter-spacing:1px;text-transform:uppercase;color:#55707a;">Harga</div>'
            . '<div style="font-size:16px;font-weight:800;color:#0b7ea4;">' . $price . '</div>'
            . voucher_code_box($code)
            . '</div></div>';
    }

    if ($slug === 'kartu-gelap') {
        return '<div style="' . $font . 'width:85mm;min-height:52mm;background:#102a33;color:#ffffff;border-radius:14px;padding:16px 18px;page-break-inside:avoid;">'
            . '<div style="display:flex;justify-content:space-between;align-items:flex-start;">'
            . '<div><div style="font-size:16px;font-weight:800;">' . $name . '</div>'
            . '<div style="font-size:11px;color:#9fc6d2;">' . $profile . ' &middot; Berlaku ' . $validity . '</div></div>'
            . '<div style="background:#0b7ea4;border-radius:999px;padding:5px 11px;font-size:13px;font-weight:800;">' . $price . '</div></div>'
            . '<div style="text-align:center;margin:16px 0 6px;">'
            . '<div style="font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#9fc6d2;">Kode masuk</div>'
            . '<div style="' . $mono . 'font-size:26px;font-weight:800;letter-spacing:3px;margin:4px 0;">' . voucher_e($code) . '</div></div>'
            . '<div style="display:flex;justify-content:space-between;align-items:flex-end;border-top:1px solid #2b4a55;padding-top:12px;">'
            . '<div style="font-size:12px;line-height:1.7;">Pengguna <strong style="' . $mono . '">' . $username . '</strong><br>'
            . 'Kata sandi <strong style="' . $mono . '">' . $password . '</strong><br>'
            . '<span style="color:#9fc6d2;">Bantuan ' . $phone . '</span></div>'
            . voucher_code_box($code, true)
            . '</div></div>';
    }

    if ($slug === 'minimal-putih') {
        return '<div style="' . $font . 'width:85mm;min-height:50mm;background:#ffffff;color:#1c2b31;border:1px solid #e3ebee;border-radius:4px;padding:20px 22px;page-break-inside:avoid;">'
            . '<div style="display:flex;justify-content:space-between;align-items:baseline;">'
            . '<div style="font-size:15px;font-weight:700;letter-spacing:1px;">' . $name . '</div>'
            . '<div style="font-size:13px;color:#0b7ea4;font-weight:700;">' . $price . '</div></div>'
            . '<div style="height:2px;background:#0b7ea4;width:36px;margin:12px 0 16px;"></div>'
            . '<div style="' . $mono . 'font-size:20px;font-weight:700;letter-spacing:2px;">' . $username . '</div>'
            . '<div style="font-size:12px;color:#6b7d84;margin:4px 0 14px;">Kata sandi <span style="' . $mono . 'color:#1c2b31;font-weight:700;">' . $password . '</span></div>'
            . '<div style="display:flex;justify-content:space-between;align-items:flex-end;font-size:11px;color:#6b7d84;">'
            . '<div>' . $profile . '<br>Berlaku ' . $validity . '<br>Bantuan ' . $phone . '</div>'
            . voucher_code_box($code)
            . '</div></div>';
    }

    if ($slug === 'warna-berani') {
        return '<div style="' . $font . 'width:85mm;min-height:52mm;background:#ffffff;color:#17333d;border:1px solid #c9dde3;border-radius:16px;overflow:hidden;page-break-inside:avoid;">'
            . '<div style="background:linear-gradient(120deg,#0b7ea4,#12b5a5);color:#ffffff;padding:14px 18px;display:flex;justify-content:space-between;align-items:center;">'
            . '<div><div style="font-size:18px;font-weight:900;">' . $name . '</div>'
            . '<div style="font-size:11px;opacity:.9;">' . $profile . ' &middot; Berlaku ' . $validity . '</div></div>'
            . '<div style="background:#ffffff;color:#0b7ea4;border-radius:50%;width:58px;height:58px;display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:900;text-align:center;padding:4px;box-sizing:border-box;">' . $price . '</div></div>'
            . '<div style="padding:14px 18px;display:flex;justify-content:space-between;align-items:center;">'
            . '<div><div style="font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#0b7ea4;font-weight:800;">Pengguna</div>'
            . '<div style="' . $mono . 'font-size:19px;font-weight:800;">' . $username . '</div>'
            . '<div style="font-size:10px;letter-spacing:2px;text-transform:uppercase;color:#0b7ea4;font-weight:800;margin-top:8px;">Kata sandi</div>'
            . '<div style="' . $mono . 'font-size:19px;font-weight:800;">' . $password . '</div>'
            . '<div style="font-size:11px;color:#55707a;margin-top:8px;">Bantuan ' . $phone . '</div></div>'
            . voucher_code_box($code)
            . '</div></div>';
    }

    if ($slug === 'tabel-hemat-tinta') {
        $row = static function (string $label, string $value) use ($mono): string {
            return '<tr><td style="border:1px solid #999999;padding:4px 7px;font-size:11px;width:34%;">' . $label . '</td>'
                . '<td style="border:1px solid #999999;padding:4px 7px;font-size:12px;font-weight:700;' . $mono . '">' . $value . '</td></tr>';
        };
        return '<div style="' . $font . 'width:82mm;background:#ffffff;color:#111111;border:1px solid #666666;padding:10px 12px;page-break-inside:avoid;">'
            . '<div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:8px;">'
            . '<strong style="font-size:14px;">' . $name . '</strong><span style="font-size:12px;">' . $price . '</span></div>'
            . '<table style="border-collapse:collapse;width:100%;">'
            . $row('Pengguna', $username)
            . $row('Kata sandi', $password)
            . $row('Paket', $profile)
            . $row('Berlaku', $validity)
            . $row('Kode', voucher_e($code))
            . $row('Bantuan', $phone)
            . '</table></div>';
    }

    return '<div style="' . $font . 'width:85mm;min-height:50mm;background:#ffffff;color:#17333d;border:1px solid #c9dde3;border-radius:12px;overflow:hidden;page-break-inside:avoid;">'
        . '<div style="background:#0b7ea4;color:#ffffff;padding:12px 16px;display:flex;justify-content:space-between;align-items:center;">'
        . '<div><div style="font-size:16px;font-weight:800;">' . $name . '</div>'
        . '<div style="font-size:11px;opacity:.92;">Voucher internet ' . $profile . '</div></div>'
        . '<div style="font-size:16px;font-weight:800;">' . $price . '</div></div>'
        . '<div style="padding:14px 16px;display:flex;justify-content:space-between;gap:14px;">'
        . '<table style="border-collapse:collapse;font-size:12px;line-height:1.5;">'
        . '<tr><td style="color:#55707a;padding:2px 10px 2px 0;">Pengguna</td><td style="' . $mono . 'font-weight:800;font-size:15px;">' . $username . '</td></tr>'
        . '<tr><td style="color:#55707a;padding:2px 10px 2px 0;">Kata sandi</td><td style="' . $mono . 'font-weight:800;font-size:15px;">' . $password . '</td></tr>'
        . '<tr><td style="color:#55707a;padding:2px 10px 2px 0;">Berlaku</td><td>' . $validity . '</td></tr>'
        . '<tr><td style="color:#55707a;padding:2px 10px 2px 0;">Bantuan</td><td>' . $phone . '</td></tr>'
        . '</table>'
        . voucher_code_box($code)
        . '</div></div>';
}
