<?php
/**
 * Vandivansi Media · Online çekiliş mail gönderici
 *
 * GET  → {"hazir": true|false}  (sayfa, mail sisteminin açık olup olmadığını buradan anlar)
 * POST → eşleşmeleri alır, her katılımcıya kime hediye alacağını yazan maili gönderir.
 *
 * Ayarlar aynı klasördeki ayar.php dosyasındadır (GitHub'a yüklenmez).
 * Örnek: ayar.ornek.php
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function cevap(int $kod, array $veri): void
{
    http_response_code($kod);
    echo json_encode($veri, JSON_UNESCAPED_UNICODE);
    exit;
}

function temiz(mixed $s, int $max): string
{
    if (!is_string($s)) {
        return '';
    }
    // Kontrol karakterlerini (satır sonları dahil) sil: başlık enjeksiyonunu önler
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    return mb_substr($s, 0, $max);
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function baslik(string $s): string
{
    return '=?UTF-8?B?' . base64_encode($s) . '?=';
}

/**
 * Basit SMTP istemcisi (STARTTLS + AUTH LOGIN). Hetzner 25. portu kapalı tuttuğu için
 * mailler bir gönderim servisi (ör. Brevo, 587) üzerinden gider.
 */
final class Smtp
{
    /** @var resource */
    private $s;

    public function __construct(private array $c)
    {
        $s = @stream_socket_client("tcp://{$c['host']}:" . (int) ($c['port'] ?? 587), $no, $msg, 15);
        if (!$s) {
            throw new RuntimeException('SMTP bağlantısı kurulamadı');
        }
        stream_set_timeout($s, 20);
        $this->s = $s;
        $this->bekle(220);
        $this->komut('EHLO ' . ($c['ehlo'] ?? 'localhost'), 250);
        $this->komut('STARTTLS', 220);
        if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
            throw new RuntimeException('TLS açılamadı');
        }
        $this->komut('EHLO ' . ($c['ehlo'] ?? 'localhost'), 250);
        $this->komut('AUTH LOGIN', 334);
        $this->komut(base64_encode((string) $c['kullanici']), 334);
        $this->komut(base64_encode((string) $c['sifre']), 235);
    }

    private function bekle(int $kod): void
    {
        $son = '';
        while (($satir = fgets($this->s, 1024)) !== false) {
            $son = $satir;
            if (strlen($satir) < 4 || $satir[3] !== '-') {
                break;
            }
        }
        if ((int) substr($son, 0, 3) !== $kod) {
            throw new RuntimeException('SMTP hata: ' . trim($son));
        }
    }

    private function komut(string $k, int $kod): void
    {
        fwrite($this->s, $k . "\r\n");
        $this->bekle($kod);
    }

    public function gonder(string $from, string $to, string $ham): bool
    {
        try {
            $this->komut("MAIL FROM:<$from>", 250);
            $this->komut("RCPT TO:<$to>", 250);
            $this->komut('DATA', 354);
            // Nokta ile başlayan satırları çiftle (SMTP kuralı)
            $ham = preg_replace('/^\./m', '..', $ham) ?? $ham;
            fwrite($this->s, $ham . "\r\n.\r\n");
            $this->bekle(250);
            return true;
        } catch (RuntimeException) {
            @fwrite($this->s, "RSET\r\n");
            @fgets($this->s, 1024);
            return false;
        }
    }

    public function __destruct()
    {
        if (is_resource($this->s)) {
            @fwrite($this->s, "QUIT\r\n");
            @fclose($this->s);
        }
    }
}

$ayarDosya = __DIR__ . '/ayar.php';
$ayar = is_file($ayarDosya) ? require $ayarDosya : null;
$smtpVar = is_array($ayar) && !empty($ayar['smtp']['host']) && !empty($ayar['smtp']['kullanici']) && !empty($ayar['smtp']['sifre']);
$hazir = is_array($ayar)
    && ($smtpVar || function_exists('mail'))
    && !empty($ayar['gonderen'])
    && filter_var($ayar['gonderen'], FILTER_VALIDATE_EMAIL);
// Erişim kodu isteğe bağlı: ayar.php'de 'kodlar' boşsa kod sorulmaz
$kodGerekli = is_array($ayar) && !empty($ayar['kodlar']) && is_array($ayar['kodlar']);

$yontem = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($yontem === 'GET') {
    cevap(200, ['hazir' => $hazir]);
}
if ($yontem !== 'POST') {
    cevap(405, ['hata' => 'Bu işlem desteklenmiyor.']);
}
if (!$hazir) {
    cevap(503, ['hata' => 'Mail sistemi henüz kurulmadı.']);
}

// Sadece kendi sitemizden gelen istekler
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '') ?? '');
if ($origin !== '' && strtolower((string) parse_url($origin, PHP_URL_HOST)) !== $host) {
    cevap(403, ['hata' => 'İzin verilmeyen kaynak.']);
}
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    cevap(415, ['hata' => 'Geçersiz istek.']);
}

// Hız sınırı: aynı IP'den saatte en fazla N deneme (yanlış kod denemeleri dahil)
$sinir = (int) ($ayar['saatlik_sinir'] ?? 6);
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$sayacKlasor = rtrim(sys_get_temp_dir(), '/\\');
if (!@is_writable($sayacKlasor)) {
    $sayacKlasor = __DIR__; // Bazı paylaşımlı hostinglerde geçici klasör kapalıdır
}
$sayacDosya = $sayacKlasor . '/vm-cekilis-' . hash('sha256', $ip . __DIR__) . '.json';
$simdi = time();
$kayit = [];
if (is_file($sayacDosya)) {
    $kayit = json_decode((string) file_get_contents($sayacDosya), true) ?: [];
}
$kayit = array_values(array_filter($kayit, fn ($t) => is_int($t) && $t > $simdi - 3600));
if (count($kayit) >= $sinir) {
    cevap(429, ['hata' => 'Çok fazla deneme yapıldı. Lütfen bir saat sonra tekrar deneyin.']);
}
$kayit[] = $simdi;
file_put_contents($sayacDosya, json_encode($kayit), LOCK_EX);

// Gövdeyi oku
$ham = file_get_contents('php://input', false, null, 0, 300000);
$veri = json_decode((string) $ham, true);
if (!is_array($veri)) {
    cevap(400, ['hata' => 'Geçersiz veri.']);
}

// Erişim kodu (sadece ayar.php'de kod tanımlıysa)
// Büyük/küçük harf ve baştaki/sondaki boşluk önemsiz (kodlar küçük harfle saklanır)
if ($kodGerekli) {
    $kod = is_string($veri['kod'] ?? null) ? mb_strtolower(trim(mb_substr($veri['kod'], 0, 64)), 'UTF-8') : '';
    $kodDogru = false;
    foreach ($ayar['kodlar'] as $hash) {
        if (is_string($hash) && password_verify($kod, $hash)) {
            $kodDogru = true;
            break;
        }
    }
    if (!$kodDogru) {
        cevap(401, ['hata' => 'Erişim kodu hatalı. Kodu Vandivansi Media\'dan alabilirsiniz.']);
    }
}

// Eşleşmeleri doğrula
$liste = $veri['eslesmeler'] ?? null;
$maks = (int) ($ayar['maks_kisi'] ?? 500);
if (!is_array($liste) || count($liste) < 4 || count($liste) > $maks || count($liste) % 2 !== 0) {
    cevap(400, ['hata' => "Liste 4 ile $maks kişi arasında ve çift sayıda olmalı."]);
}
$firma = temiz($veri['firma'] ?? '', 60);
$not = temiz($veri['not'] ?? '', 200);

$kisiler = [];
$adlar = [];
$epostalar = [];
foreach ($liste as $k) {
    if (!is_array($k)) {
        cevap(400, ['hata' => 'Geçersiz veri.']);
    }
    $ad = temiz($k['ad'] ?? '', 80);
    $alici = temiz($k['alici'] ?? '', 80);
    $eposta = strtolower(temiz($k['eposta'] ?? '', 254));
    if ($ad === '' || $alici === '' || !filter_var($eposta, FILTER_VALIDATE_EMAIL)) {
        cevap(400, ['hata' => 'Listede eksik ya da hatalı bilgi var.']);
    }
    $kisiler[] = ['ad' => $ad, 'alici' => $alici, 'eposta' => $eposta];
    $adlar[] = $ad;
    $epostalar[] = $eposta;
}
// Herkes bir kez hediye alır, bir kez hediye alınır, kimse kendine çıkmaz
$aliciler = array_column($kisiler, 'alici');
sort($adlar);
sort($aliciler);
if ($adlar !== $aliciler
    || count(array_unique($epostalar)) !== count($epostalar)
    || count(array_unique($adlar)) !== count($adlar)) {
    cevap(400, ['hata' => 'Eşleşmeler tutarsız. Sayfayı yenileyip tekrar deneyin.']);
}
foreach ($kisiler as $k) {
    if ($k['ad'] === $k['alici']) {
        cevap(400, ['hata' => 'Eşleşmeler tutarsız. Sayfayı yenileyip tekrar deneyin.']);
    }
}

// Günlük toplam mail sınırı (kod olmadığında kötüye kullanıma karşı alan adını korur)
$gunlukSinir = (int) ($ayar['gunluk_mail'] ?? 1000);
$gunDosya = $sayacKlasor . '/vm-cekilis-gun-' . hash('sha256', __DIR__) . '.json';
$gun = is_file($gunDosya) ? (json_decode((string) file_get_contents($gunDosya), true) ?: []) : [];
$bugun = date('Y-m-d');
$bugunSayi = (int) (($gun['tarih'] ?? '') === $bugun ? ($gun['sayi'] ?? 0) : 0);
if ($bugunSayi + count($kisiler) > $gunlukSinir) {
    cevap(429, ['hata' => 'Bugünkü mail gönderim sınırına ulaşıldı. Lütfen yarın tekrar deneyin ya da açık çekiliş yapın.']);
}
file_put_contents($gunDosya, json_encode(['tarih' => $bugun, 'sayi' => $bugunSayi + count($kisiler)]), LOCK_EX);

// Mail şablonu
$gonderen = $ayar['gonderen'];
$gonderenAd = temiz($ayar['gonderen_ad'] ?? 'Vandivansi Media Kurumsal', 60);
$site = (string) ($ayar['site'] ?? '');
$cekilisAdi = $firma !== '' ? "$firma çekilişi" : 'Hediyeleşme çekilişi';

function mailHtml(array $k, string $cekilisAdi, string $not, string $site): string
{
    $ad = h($k['ad']);
    $alici = h($k['alici']);
    $baslik = h($cekilisAdi);
    $notHtml = $not !== ''
        ? '<tr><td style="padding:0 32px 24px"><div style="background:#FFF4D6;border-radius:12px;padding:14px 16px;font-size:15px;line-height:1.5;color:#5A3E00"><b>Not:</b> ' . h($not) . '</div></td></tr>'
        : '';
    $siteHtml = $site !== '' ? ' · <a href="' . h($site) . '" style="color:#9A8A7A">' . h(preg_replace('#^https?://#', '', rtrim($site, '/'))) . '</a>' : '';
    return <<<HTML
<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>$baslik</title></head>
<body style="margin:0;background:#FFF8EE;font-family:'Segoe UI',Helvetica,Arial,sans-serif;color:#2B1D3A">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#FFF8EE;padding:24px 12px"><tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#FFFFFF;border-radius:20px;overflow:hidden;border:2px solid #EEDFCB">
<tr><td style="background:#E63946;padding:20px 32px;color:#FFFFFF">
  <div style="font-size:12px;letter-spacing:3px;font-weight:700;opacity:.9">VANDİVANSİ MEDIA · KURUMSAL</div>
  <div style="font-size:24px;font-weight:700;margin-top:4px">$baslik</div>
</td></tr>
<tr><td style="height:8px;background:linear-gradient(90deg,#FFB703,#1F8A70,#4EA8DE,#FF7EA8);background-color:#FFB703"></td></tr>
<tr><td style="padding:32px 32px 8px;font-size:17px;line-height:1.6">
  Merhaba <b>$ad</b>,<br>çekiliş yapıldı ve hediye alacağın kişi belli oldu.
</td></tr>
<tr><td style="padding:16px 32px 24px" align="center">
  <div style="font-size:44px;line-height:1">🎁</div>
  <div style="font-size:14px;color:#5E5070;margin-top:8px">Hediye alacağın kişi</div>
  <div style="display:inline-block;margin-top:8px;padding:14px 28px;border:3px solid #FFB703;border-radius:16px;background:#FFFBF0;font-size:28px;font-weight:800;color:#B8202D">$alici</div>
</td></tr>
$notHtml
<tr><td style="padding:0 32px 32px;font-size:15px;line-height:1.6;color:#5E5070">
  Bu bir sır 🤫 Sana kimin hediye alacağını sen de bilmiyorsun. Sürprizi bozmamak için kimseye söyleme.<br><br>İyi eğlenceler! 🎉
</td></tr>
<tr><td style="background:#FFF1DC;padding:16px 32px;font-size:12px;line-height:1.5;color:#9A8A7A">
  Bu mail, çekilişi başlatan yetkilinin isteğiyle otomatik gönderildi. Lütfen cevaplamayın.<br>Vandivansi Media$siteHtml
</td></tr>
</table></td></tr></table></body></html>
HTML;
}

function mailMetin(array $k, string $cekilisAdi, string $not): string
{
    return "Merhaba {$k['ad']},\n\n$cekilisAdi yapıldı ve hediye alacağın kişi belli oldu:\n\n    {$k['alici']}\n\n"
        . ($not !== '' ? "Not: $not\n\n" : '')
        . "Bu bir sır. Sana kimin hediye alacağını sen de bilmiyorsun, sürprizi bozmamak için kimseye söyleme.\n\nİyi eğlenceler!\n\nVandivansi Media";
}

$konu = baslik("🎁 $cekilisAdi: hediye alacağın kişi belli oldu");
$alanAdi = substr((string) strrchr($gonderen, '@'), 1) ?: 'localhost';
$smtp = null;
if ($smtpVar) {
    try {
        $smtp = new Smtp($ayar['smtp'] + ['ehlo' => $alanAdi]);
    } catch (RuntimeException $e) {
        error_log('cekilis smtp: ' . $e->getMessage());
        cevap(502, ['hata' => 'Mail sunucusuna bağlanılamadı. Biraz sonra tekrar deneyin.']);
    }
}
$sonuc = [];
foreach ($kisiler as $k) {
    $sinirci = 'vm-' . bin2hex(random_bytes(12));
    $govde = "--$sinirci\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode(mailMetin($k, $cekilisAdi, $not)))
        . "--$sinirci\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode(mailHtml($k, $cekilisAdi, $not, $site)))
        . "--$sinirci--\r\n";
    $basliklar = [
        'MIME-Version' => '1.0',
        'Content-Type' => "multipart/alternative; boundary=\"$sinirci\"",
        'From' => baslik($gonderenAd) . " <$gonderen>",
        'Reply-To' => $gonderen,
        'Auto-Submitted' => 'auto-generated',
    ];
    if ($smtp) {
        $ham = 'Date: ' . date(DATE_RFC2822) . "\r\n"
            . 'Message-ID: <' . bin2hex(random_bytes(16)) . "@$alanAdi>\r\n"
            . "To: <{$k['eposta']}>\r\n"
            . "Subject: $konu\r\n";
        foreach ($basliklar as $ad => $deger) {
            $ham .= "$ad: $deger\r\n";
        }
        $ok = $smtp->gonder($gonderen, $k['eposta'], $ham . "\r\n" . $govde);
    } else {
        $ok = mail($k['eposta'], $konu, $govde, $basliklar, '-f' . $gonderen);
    }
    $sonuc[] = ['eposta' => $k['eposta'], 'ok' => (bool) $ok];
}

cevap(200, ['sonuc' => $sonuc]);
