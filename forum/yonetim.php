<?php
/**
 * MEMORIA kapalı test kayıtları: sadece gizli anahtarla açılır (?k=...).
 * Anahtarın özeti sunucuda /var/lib/vandivansi/test-ayar.php içinde durur (git'e girmez).
 * ?k=...&csv=1  → Play Console'a yüklenecek Gmail listesi (CSV)
 */
declare(strict_types=1);
date_default_timezone_set('Europe/Istanbul');

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

const VERI_KLASOR = '/var/lib/vandivansi';
const KAYIT_DOSYA = VERI_KLASOR . '/test-kayitlar.jsonl';
const HEDEF = 12;

$ayar = is_file(VERI_KLASOR . '/test-ayar.php') ? require VERI_KLASOR . '/test-ayar.php' : [];
$k = (string) ($_GET['k'] ?? $_POST['k'] ?? '');
if (empty($ayar['anahtar_hash']) || $k === '' || !hash_equals((string) $ayar['anahtar_hash'], hash('sha256', $k))) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/../404.html');
    exit;
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function oku(): array
{
    if (!is_file(KAYIT_DOSYA)) {
        return [];
    }
    $silinen = [];
    $liste = [];
    foreach (file(KAYIT_DOSYA, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $satir) {
        $x = json_decode($satir, true);
        if (!is_array($x)) {
            continue;
        }
        if (!empty($x['silindi'])) {
            $silinen[$x['silindi']] = true;
            continue;
        }
        $liste[] = $x;
    }
    return array_values(array_filter($liste, fn ($x) => empty($silinen[$x['id'] ?? ''])));
}

// Silme: kayıt dosyasına "silindi" satırı eklenir (geçmiş bozulmaz)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['sil'])) {
    $id = preg_replace('/[^a-f0-9]/', '', (string) $_POST['sil']) ?? '';
    if ($id !== '') {
        file_put_contents(KAYIT_DOSYA, json_encode(['silindi' => $id, 'tarih' => date('c')]) . "\n", FILE_APPEND | LOCK_EX);
    }
    header('Location: yonetim.php?k=' . rawurlencode($k), true, 303);
    exit;
}

$liste = oku();

if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="memoria-test-gmail-listesi.csv"');
    foreach ($liste as $x) {
        echo $x['gmail'] . "\n";
    }
    exit;
}

header('Content-Type: text/html; charset=utf-8');
$sayi = count($liste);
$yuzde = min(100, (int) round($sayi / HEDEF * 100));
$hepsi = implode(', ', array_map(fn ($x) => $x['gmail'], $liste));
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Test kayıtları · MEMORIA</title>
<style>
:root { --navy:#0E1E3A; --gold:#C8A25A; --paper:#F7F5F0; --line:#E3DFD5; --ink:#4A5468; --green:#2E8B62; }
* { box-sizing: border-box; }
body { margin: 0; background: var(--paper); color: var(--navy); font-family: "Segoe UI", system-ui, sans-serif; font-size: 16px; line-height: 1.5; }
.wrap { max-width: 980px; margin: 0 auto; padding: 20px 16px 48px; }
h1 { font-family: Georgia, serif; font-weight: 400; font-size: 32px; margin: 0; }
.ozet { display: flex; gap: 16px; flex-wrap: wrap; align-items: center; margin-top: 16px; background: #fff; border: 1px solid var(--line); border-radius: 16px; padding: 18px; }
.sayi { font-size: 44px; font-family: Georgia, serif; line-height: 1; }
.sayi small { font-size: 18px; color: var(--ink); }
.bar { flex: 1 1 220px; height: 14px; background: var(--paper); border-radius: 99px; overflow: hidden; border: 1px solid var(--line); }
.bar i { display: block; height: 100%; background: <?= $sayi >= HEDEF ? 'var(--green)' : 'var(--gold)' ?>; width: <?= $yuzde ?>%; }
.durum { width: 100%; color: var(--ink); font-size: 15px; }
.araclar { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 16px; }
.btn { display: inline-block; background: var(--navy); color: #fff; text-decoration: none; border: 0; border-radius: 10px; padding: 11px 16px; font: inherit; font-weight: 600; cursor: pointer; }
.btn.ikincil { background: #fff; color: var(--navy); border: 1.5px solid var(--line); }
textarea { width: 100%; margin-top: 12px; min-height: 70px; font: inherit; font-size: 14px; padding: 10px; border: 1px solid var(--line); border-radius: 10px; }
.tablo { margin-top: 20px; overflow-x: auto; background: #fff; border: 1px solid var(--line); border-radius: 16px; }
table { width: 100%; border-collapse: collapse; font-size: 15px; }
th, td { text-align: left; padding: 11px 14px; border-bottom: 1px solid var(--line); white-space: nowrap; }
th { font-size: 13px; color: var(--ink); font-weight: 600; background: #FBFAF7; }
tr:last-child td { border-bottom: 0; }
.sil { background: none; border: 0; color: #B3261E; cursor: pointer; font: inherit; font-size: 14px; }
.bos { padding: 28px; text-align: center; color: var(--ink); }
</style>
</head>
<body>
<div class="wrap">
  <h1>MEMORIA · Kapalı test kayıtları</h1>
  <div class="ozet">
    <div class="sayi"><?= $sayi ?> <small>/ <?= HEDEF ?> kişi</small></div>
    <div class="bar" aria-label="Hedefe ilerleme"><i></i></div>
    <p class="durum"><?= $sayi >= HEDEF
        ? 'Hedefe ulaşıldı. Listeyi Play Console\'a yükleyebilirsin (yedek olsun diye 14-15 kişi daha iyi).'
        : 'Hedefe ' . (HEDEF - $sayi) . ' kişi kaldı. Google en az 12 testçinin 14 gün boyunca uygulamayı tutmasını istiyor.' ?></p>
  </div>

  <div class="araclar">
    <a class="btn" href="yonetim.php?k=<?= rawurlencode($k) ?>&amp;csv=1">Gmail listesini indir (Play Console için)</a>
    <button class="btn ikincil" type="button" onclick="kopyala()">Tüm Gmail'leri kopyala</button>
  </div>
  <textarea id="liste" readonly aria-label="Tüm Gmail adresleri"><?= h($hepsi) ?></textarea>

  <div class="tablo">
  <?php if (!$liste): ?>
    <p class="bos">Henüz kayıt yok. Story'deki linki paylaştıkça burada görünecek.</p>
  <?php else: ?>
    <table>
      <thead><tr><th>#</th><th>Tarih</th><th>Ad</th><th>Gmail</th><th>Telefon</th><th>Instagram</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($liste as $i => $x):
          $t = strtotime((string) ($x['tarih'] ?? '')) ?: 0; ?>
        <tr>
          <td><?= $i + 1 ?></td>
          <td><?= $t ? h(date('d.m.Y H:i', $t)) : '-' ?></td>
          <td><?= h((string) ($x['ad'] ?? '')) ?: '-' ?></td>
          <td><?= h((string) $x['gmail']) ?></td>
          <td><?= h((string) ($x['telefon'] ?? '')) ?: '-' ?></td>
          <td><?php $ig = (string) ($x['instagram'] ?? ''); echo $ig !== '' ? '<a href="https://www.instagram.com/' . h($ig) . '/" target="_blank" rel="noopener">@' . h($ig) . '</a>' : '-'; ?></td>
          <td>
            <form method="post" onsubmit="return confirm('Bu kaydı listeden silmek istiyor musun?')">
              <input type="hidden" name="k" value="<?= h($k) ?>">
              <input type="hidden" name="sil" value="<?= h((string) $x['id']) ?>">
              <button class="sil" type="submit">Sil</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  </div>
</div>
<script>
function kopyala() {
  const t = document.getElementById("liste");
  t.select();
  (navigator.clipboard ? navigator.clipboard.writeText(t.value) : Promise.reject()).then(
    () => alert("Kopyalandı. Play Console'da test listesine yapıştırabilirsin."),
    () => document.execCommand("copy")
  );
}
</script>
</body>
</html>
