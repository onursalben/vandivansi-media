<?php
/**
 * Bu dosyanın bir kopyasını "ayar.php" adıyla aynı klasöre koyun ve değerleri doldurun.
 * ayar.php GitHub'a YÜKLENMEZ (.gitignore). Sadece hostinge yüklenir.
 *
 * Erişim kodu eklemek için kodun kendisini değil, özetini (hash) yazın.
 * Özet üretmek için hostingde bir kez çalıştırın:  php -r "echo password_hash('FIRMA-KODU', PASSWORD_DEFAULT);"
 */
return [
    'gonderen'      => 'kurumsaldestek@ALANADI.com',     // Hosting'de açılmış gerçek mail adresi
    'gonderen_ad'   => 'Vandivansi Media Kurumsal',
    'site'          => 'https://ALANADI.com',
    'kodlar'        => [
        // 'Örnek Firma' => '$2y$10$....',
    ],
    'saatlik_sinir' => 6,    // Aynı bilgisayardan saatte en fazla kaç deneme
    'maks_kisi'     => 500,  // Bir çekilişte en fazla kaç kişi
];
