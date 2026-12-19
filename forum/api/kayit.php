<?php
/**
 * MEMORIA kapalı test kaydı.
 * POST (JSON) → kaydı /var/lib/vandivansi/test-kayitlar.jsonl dosyasına ekler, info@ adresine bildirim maili atar.
 * Kayıtlar web klasörünün DIŞINDA durur; sadece yonetim.php (gizli anahtarla) okuyabilir.
 */
declare(strict_types=1);
date_default_timezone_set('Europe/Istanbul');

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const VERI_KLASOR = '/var/lib/vandivansi';
const KAYIT_DOSYA = VERI_KLASOR . '/test-kayitlar.jsonl';
const BILDIRIM = 'info@vandivansimedia.com';
const GONDEREN = 'cekilis@vandivansimedia.com';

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
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $s) ?? ''), 0, $max);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    cevap(405, ['ok' => false, 'hata' => 'Bu işlem desteklenmiyor.']);
}
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '') ?? '');
if ($origin !== '' && strtolower((string) parse_url($origin, PHP_URL_HOST)) !== $host) {
    cevap(403, ['ok' => false, 'hata' => 'İzin verilmeyen kaynak.']);
}
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    cevap(415, ['ok' => false, 'hata' => 'Geçersiz istek.']);
}

// Aynı IP'den saatte en fazla 5 kayıt denemesi
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$sayac = VERI_KLASOR . '/test-sayac-' . hash('sha256', $ip) . '.json';
$simdi = time();
$denemeler = is_file($sayac) ? (json_decode((string) file_get_contents($sayac), true) ?: []) : [];
$denemeler = array_values(array_filter($denemeler, fn ($t) => is_int($t) && $t > $simdi - 3600));
if (count($denemeler) >= 5) {
    cevap(429, ['ok' => false, 'hata' => 'Çok fazla deneme yapıldı, biraz sonra tekrar dene.']);
}
$denemeler[] = $simdi;
@file_put_contents($sayac, json_encode($denemeler), LOCK_EX);

$veri = json_decode((string) file_get_contents('php://input', false, null, 0, 20000), true);
if (!is_array($veri)) {
    cevap(400, ['ok' => false, 'hata' => 'Geçersiz veri.']);
}
// Bot tuzağı: gizli alan doluysa sessizce "tamam" de
if (temiz($veri['web'] ?? '', 100) !== '') {
    cevap(200, ['ok' => true, 'sira' => 0]);
}

$gmail = strtolower(temiz($veri['gmail'] ?? '', 120));
if (!filter_var($gmail, FILTER_VALIDATE_EMAIL)) {
    cevap(400, ['ok' => false, 'hata' => 'Lütfen geçerli bir Gmail adresi yaz.']);
}
if (($veri['android'] ?? false) !== true || ($veri['onay'] ?? false) !== true) {
    cevap(400, ['ok' => false, 'hata' => 'Lütfen iki onay kutusunu da işaretle.']);
}
$ad = temiz($veri['ad'] ?? '', 60);
$telefon = temiz($veri['telefon'] ?? '', 60);
$instagram = ltrim(temiz($veri['instagram'] ?? '', 40), '@');
$instagram = preg_replace('/[^A-Za-z0-9._]/', '', $instagram) ?? '';

if ($instagram === '') {
    cevap(400, ['ok' => false, 'hata' => 'Hediye kodunu gönderebilmem için Instagram kullanıcı adını yaz.']);
}

if (!is_dir(VERI_KLASOR) || !is_writable(VERI_KLASOR)) {
    error_log('memoria test: veri klasoru yazilamiyor');
    cevap(500, ['ok' => false, 'hata' => 'Şu an kaydedemiyoruz, biraz sonra tekrar dener misin?']);
}

$f = fopen(KAYIT_DOSYA, 'c+');
if (!$f || !flock($f, LOCK_EX)) {
    cevap(500, ['ok' => false, 'hata' => 'Şu an kaydedemiyoruz, biraz sonra tekrar dener misin?']);
}
$sayi = 0;
$zatenVar = false;
while (($satir = fgets($f)) !== false) {
    $k = json_decode($satir, true);
    if (!is_array($k) || !empty($k['silindi'])) {
        continue;
    }
    $sayi++;
    if (($k['gmail'] ?? '') === $gmail) {
        $zatenVar = true;
    }
}
if ($zatenVar) {
    flock($f, LOCK_UN);
    fclose($f);
    cevap(200, ['ok' => true, 'zatenVar' => true, 'sira' => $sayi]);
}
$kayit = [
    'id' => bin2hex(random_bytes(6)),
    'tarih' => date('c'),
    'ad' => $ad,
    'gmail' => $gmail,
    'telefon' => $telefon,
    'instagram' => $instagram,
];
fseek($f, 0, SEEK_END);
fwrite($f, json_encode($kayit, JSON_UNESCAPED_UNICODE) . "\n");
fflush($f);
flock($f, LOCK_UN);
fclose($f);
$sayi++;

// Bildirim maili (yerel postfix, DKIM imzalı)
$konu = '=?UTF-8?B?' . base64_encode("MEMORIA test: yeni gönüllü #$sayi") . '?=';
$govde = "Yeni kapalı test gönüllüsü (toplam $sayi kişi, hedef 12):\n\n"
    . "Ad: " . ($ad ?: '-') . "\nGmail: $gmail\nTelefon: " . ($telefon ?: '-') . "\nInstagram: " . ($instagram ? '@' . $instagram : '-') . "\n\n"
    . "Tüm liste: vandivansimedia.com/forum/yonetim.php (gizli bağlantıyla)\n";
@mail(BILDIRIM, $konu, $govde, [
    'From' => '=?UTF-8?B?' . base64_encode('Vandivansi Media') . '?= <' . GONDEREN . '>',
    'Content-Type' => 'text/plain; charset=UTF-8',
    'MIME-Version' => '1.0',
], '-f' . GONDEREN);

cevap(200, ['ok' => true, 'sira' => $sayi]);
