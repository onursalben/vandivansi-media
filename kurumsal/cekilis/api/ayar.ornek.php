<?php
/**
 * Bu dosyanın bir kopyasını "ayar.php" adıyla aynı klasöre koyun ve değerleri doldurun.
 * ayar.php GitHub'a YÜKLENMEZ (.gitignore). Sadece sunucuda durur.
 *
 * Erişim kodu eklemek için kodun kendisini değil, özetini (hash) yazın.
 * Özet üretmek için sunucuda bir kez çalıştırın:  php -r "echo password_hash('FIRMA-KODU', PASSWORD_DEFAULT);"
 */
return [
    'gonderen'      => 'cekilis@vandivansimedia.com',   // Gönderim servisinde doğrulanmış adres
    'gonderen_ad'   => 'Vandivansi Media Çekiliş',
    'site'          => 'https://vandivansimedia.com/',
    // Gönderim servisi (Brevo): smtp-relay.brevo.com, 587. Kullanıcı ve şifre Brevo > SMTP & API sayfasında.
    'smtp'          => [
        'host'      => 'smtp-relay.brevo.com',
        'port'      => 587,
        'kullanici' => '',
        'sifre'     => '',
    ],
    'kodlar'        => [
        // 'Örnek Firma' => '$2y$10$....',
    ],
    'saatlik_sinir' => 6,    // Aynı bilgisayardan saatte en fazla kaç deneme
    'maks_kisi'     => 500,  // Bir çekilişte en fazla kaç kişi
];
