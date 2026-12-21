<?php
declare(strict_types=1);

function hotspot_themes(): array
{
    return [
        ['slug' => 'terang-bersih', 'nama' => 'Terang Bersih', 'deskripsi' => 'Kartu putih di tengah layar dengan isian kotak membulat.'],
        ['slug' => 'gelap-fokus', 'nama' => 'Gelap Fokus', 'deskripsi' => 'Latar gelap penuh dengan kartu terang dan tombol besar.'],
        ['slug' => 'belah-dua', 'nama' => 'Belah Dua', 'deskripsi' => 'Panel merek di kiri dan formulir di kanan lalu bertumpuk di ponsel.'],
        ['slug' => 'bilah-atas', 'nama' => 'Bilah Atas', 'deskripsi' => 'Bilah merek membentang di atas dan formulir rata kiri di bawahnya.'],
        ['slug' => 'gradasi-melayang', 'nama' => 'Gradasi Melayang', 'deskripsi' => 'Latar gradasi biru teal dengan kartu melayang dan bayangan lembut.'],
        ['slug' => 'minimal-teks', 'nama' => 'Minimal Teks', 'deskripsi' => 'Tanpa kartu dengan judul besar dan isian bergaris bawah saja.'],
    ];
}

function hotspot_e($value): string
{
    $value = str_replace('$(', '$ (', (string) $value);
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function hotspot_form(): string
{
    return '$(if chap-id)'
        . '<form name="sendin" method="post" action="$(link-login-only)">'
        . '<input type="hidden" name="username"><input type="hidden" name="password">'
        . '<input type="hidden" name="dst" value="$(link-orig)"><input type="hidden" name="popup" value="true"></form>'
        . '<script src="/md5.js"></script>'
        . '<script>function doLogin(){if(typeof hexMD5!==\'function\')return true;document.sendin.username.value=document.login.username.value;'
        . 'document.sendin.password.value=hexMD5(\'$(chap-id)\'+document.login.password.value+\'$(chap-challenge)\');'
        . 'document.sendin.submit();return false;}</script>$(endif)'
        . '$(if error)<div class="error" role="alert">$(error)</div>$(endif)'
        . '<form name="login" method="post" action="$(link-login-only)" onsubmit="return typeof doLogin===\'function\'?doLogin():true">'
        . '<input type="hidden" name="dst" value="$(link-orig)">'
        . '<input type="hidden" name="popup" value="true">'
        . '<label for="username">Nama pengguna</label>'
        . '<input id="username" name="username" type="text" autocomplete="username" autocapitalize="none" placeholder="Tulis nama pengguna voucher">'
        . '<label for="password">Kata sandi</label>'
        . '<input id="password" name="password" type="password" autocomplete="current-password" placeholder="Tulis kata sandi voucher">'
        . '<button type="submit">Masuk internet</button>'
        . '</form>'
        . '<div class="links">'
        . '<a href="$(link-status)">Lihat status koneksi</a>'
        . '$(if trial == \'yes\')<a href="$(link-login-only)?dst=$(link-orig-esc)&username=T-$(mac-esc)">Coba gratis sebentar</a>$(endif)'
        . '</div>';
}

function hotspot_document(string $title, string $css, string $body): string
{
    return '<!DOCTYPE html>' . "\n"
        . '<html lang="id">' . "\n"
        . '<head>' . "\n"
        . '<meta charset="utf-8">' . "\n"
        . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '<title>Masuk internet ' . $title . '</title>' . "\n"
        . '<style>' . $css . '</style>' . "\n"
        . '</head>' . "\n"
        . '<body>' . $body . '</body>' . "\n"
        . '</html>' . "\n";
}

function render_hotspot_login(string $slug, array $brand): string
{
    $name = hotspot_e($brand['name'] ?? 'Mikhmon');
    $phone = hotspot_e($brand['phone'] ?? '');
    $tagline = hotspot_e($brand['tagline'] ?? 'Internet cepat untuk warga sekitar.');
    $form = hotspot_form();
    $help = '<p class="help">Butuh bantuan? Hubungi <strong>' . $phone . '</strong></p>';

    $base = '*{box-sizing:border-box}body{margin:0;font-family:Arial,Helvetica,sans-serif;}'
        . 'label{display:block;font-size:14px;font-weight:700;margin:16px 0 7px;}'
        . 'input{width:100%;font-size:16px;}button{width:100%;cursor:pointer;font-size:16px;font-weight:800;}'
        . '.error{background:#fdecec;color:#8c1d18;border:1px solid #f3b8b3;border-radius:10px;padding:12px 14px;font-size:14px;line-height:1.5;}'
        . '.links{display:flex;flex-wrap:wrap;gap:10px 22px;margin-top:18px;font-size:14px;}'
        . '.links a{color:#0b7ea4;font-weight:700;text-decoration:none;}'
        . '.help{font-size:14px;line-height:1.6;margin:18px 0 0;}';

    if ($slug === 'gelap-fokus') {
        $css = $base
            . 'body{background:#0d222b;color:#ffffff;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px 16px;}'
            . '.card{width:100%;max-width:420px;}'
            . '.mark{width:52px;height:52px;border-radius:16px;background:#0b7ea4;display:flex;align-items:center;justify-content:center;font-size:24px;font-weight:900;margin-bottom:20px;}'
            . 'h1{font-size:32px;line-height:1.15;margin:0 0 8px;}.tag{color:#a9cbd6;line-height:1.6;margin:0 0 24px;}'
            . '.panel{background:#ffffff;color:#17333d;border-radius:20px;padding:24px;}'
            . 'input{padding:14px;border:1px solid #c9dde3;border-radius:12px;background:#f4fafc;}'
            . 'button{margin-top:22px;padding:15px;border:0;border-radius:12px;background:#0b7ea4;color:#ffffff;}'
            . '.help{color:#a9cbd6;}.help strong{color:#ffffff;}';
        $body = '<main class="card"><div class="mark">' . hotspot_e(substr((string) ($brand['name'] ?? 'M'), 0, 1)) . '</div>'
            . '<h1>' . $name . '</h1><p class="tag">' . $tagline . '</p>'
            . '<section class="panel">' . $form . '</section>' . $help . '</main>';
        return hotspot_document($name, $css, $body);
    }

    if ($slug === 'belah-dua') {
        $css = $base
            . 'body{background:#ffffff;color:#17333d;min-height:100vh;}'
            . '.wrap{display:grid;grid-template-columns:1fr 1fr;min-height:100vh;}'
            . '.side{background:#0b7ea4;color:#ffffff;padding:56px 44px;display:flex;flex-direction:column;justify-content:center;}'
            . '.side h1{font-size:40px;line-height:1.1;margin:0 0 14px;}.side p{font-size:17px;line-height:1.7;opacity:.94;margin:0;}'
            . '.main{padding:56px 44px;display:flex;flex-direction:column;justify-content:center;max-width:560px;width:100%;margin:0 auto;}'
            . '.main h2{font-size:26px;margin:0 0 6px;}.main .sub{color:#55707a;line-height:1.6;margin:0 0 10px;}'
            . 'input{padding:14px;border:2px solid #d7e6eb;border-radius:10px;}input:focus{outline:3px solid #bfe3ee;border-color:#0b7ea4;}'
            . 'button{margin-top:24px;padding:15px;border:0;border-radius:10px;background:#17333d;color:#ffffff;}'
            . '.help{color:#55707a;}'
            . '@media (max-width:720px){.wrap{grid-template-columns:1fr;min-height:auto;}.side{padding:34px 24px;}.side h1{font-size:30px;}.main{padding:30px 24px 40px;}}';
        $body = '<div class="wrap"><aside class="side"><h1>' . $name . '</h1><p>' . $tagline . '</p></aside>'
            . '<main class="main"><h2>Selamat datang</h2><p class="sub">Masukkan data voucher untuk mulai terhubung.</p>'
            . $form . $help . '</main></div>';
        return hotspot_document($name, $css, $body);
    }

    if ($slug === 'bilah-atas') {
        $css = $base
            . 'body{background:#f2f7f9;color:#17333d;min-height:100vh;}'
            . 'header{background:#ffffff;border-bottom:4px solid #0b7ea4;padding:18px 24px;display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;}'
            . 'header .brand{font-size:21px;font-weight:900;}header .phone{font-size:14px;color:#55707a;}'
            . 'main{max-width:520px;margin:0 auto;padding:44px 24px 56px;}'
            . 'h1{font-size:34px;line-height:1.15;margin:0 0 10px;}.tag{color:#55707a;line-height:1.7;margin:0 0 26px;font-size:16px;}'
            . 'input{padding:15px 16px;border:1px solid #c9dde3;border-radius:8px;background:#ffffff;}'
            . 'button{margin-top:24px;padding:16px;border:0;border-radius:8px;background:#0b7ea4;color:#ffffff;}'
            . '.help{color:#55707a;}';
        $body = '<header><div class="brand">' . $name . '</div><div class="phone">Bantuan ' . $phone . '</div></header>'
            . '<main><h1>Masuk ke internet</h1><p class="tag">' . $tagline . '</p>'
            . $form . '</main>';
        return hotspot_document($name, $css, $body);
    }

    if ($slug === 'gradasi-melayang') {
        $css = $base
            . 'body{background:linear-gradient(155deg,#0b7ea4 0%,#0a5d7d 55%,#12303c 100%);color:#17333d;min-height:100vh;display:flex;align-items:flex-end;justify-content:center;padding:36px 16px;}'
            . '.card{background:#ffffff;width:100%;max-width:440px;border-radius:28px;padding:32px 30px;box-shadow:0 24px 60px rgba(6,42,56,.35);}'
            . '.pill{display:inline-block;background:#e6f4f8;color:#0b7ea4;border-radius:999px;padding:6px 12px;font-size:12px;font-weight:800;letter-spacing:1px;text-transform:uppercase;}'
            . 'h1{font-size:30px;margin:16px 0 8px;}.tag{color:#55707a;line-height:1.65;margin:0 0 8px;}'
            . 'input{padding:14px 16px;border:0;border-radius:14px;background:#eef6f8;}'
            . 'button{margin-top:24px;padding:16px;border:0;border-radius:999px;background:linear-gradient(90deg,#0b7ea4,#12b5a5);color:#ffffff;}'
            . '.help{color:#55707a;text-align:center;}'
            . '@media (max-width:560px){body{align-items:center;padding:20px 12px;}.card{padding:26px 22px;border-radius:22px;}}';
        $body = '<main class="card"><span class="pill">Voucher internet</span>'
            . '<h1>' . $name . '</h1><p class="tag">' . $tagline . '</p>'
            . $form . $help . '</main>';
        return hotspot_document($name, $css, $body);
    }

    if ($slug === 'minimal-teks') {
        $css = $base
            . 'body{background:#ffffff;color:#14262d;min-height:100vh;}'
            . 'main{max-width:560px;margin:0 auto;padding:64px 28px 56px;}'
            . '.rule{width:54px;height:5px;background:#0b7ea4;margin-bottom:28px;}'
            . 'h1{font-size:44px;line-height:1.05;margin:0 0 14px;letter-spacing:-1px;}'
            . '.tag{font-size:17px;color:#5b7078;line-height:1.7;margin:0 0 34px;}'
            . 'label{font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#0b7ea4;margin-top:26px;}'
            . 'input{padding:10px 2px;border:0;border-bottom:2px solid #d7e6eb;border-radius:0;background:transparent;}'
            . 'input:focus{outline:none;border-bottom-color:#0b7ea4;}'
            . 'button{margin-top:34px;padding:16px;border:2px solid #14262d;border-radius:0;background:#14262d;color:#ffffff;}'
            . '.help{color:#5b7078;}'
            . '@media (max-width:560px){main{padding:42px 22px;}h1{font-size:36px;}}';
        $body = '<main><div class="rule"></div><h1>' . $name . '</h1><p class="tag">' . $tagline . '</p>'
            . $form . $help . '</main>';
        return hotspot_document($name, $css, $body);
    }

    $css = $base
        . 'body{background:#eef6f8;color:#17333d;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:28px 16px;}'
        . '.card{background:#ffffff;width:100%;max-width:430px;border:1px solid #d7e6eb;border-radius:20px;padding:34px 32px;}'
        . 'h1{font-size:29px;margin:0 0 8px;text-align:center;}.tag{color:#55707a;line-height:1.65;margin:0 0 10px;text-align:center;}'
        . 'input{padding:14px 16px;border:1px solid #c9dde3;border-radius:12px;background:#ffffff;}'
        . 'input:focus{outline:3px solid #bfe3ee;border-color:#0b7ea4;}'
        . 'button{margin-top:24px;padding:15px;border:0;border-radius:12px;background:#0b7ea4;color:#ffffff;}'
        . '.help{color:#55707a;text-align:center;}';
    $body = '<main class="card"><h1>' . $name . '</h1><p class="tag">' . $tagline . '</p>'
        . $form . $help . '</main>';
    return hotspot_document($name, $css, $body);
}
