<?php

return [
    'title' => 'Bakım Modu',
    'tab_description' => 'Çalışırken siteyi ziyaretçilere kapatın',
    'subtitle' => 'Siteyi bir süreliğine kapatın, işiniz bitince yeniden açın.',
    'enable' => 'Bakımı başlat',
    'disable' => 'Bakımı bitir',
    'recovery' => 'Siteye artık giremiyorsanız sunucuda "php artisan up" komutunu çalıştırın.',
    'single_server' => 'Site birden fazla sunucuda çalışıyorsa yalnızca bu sunucu kapanır. APP_MAINTENANCE_DRIVER=cache ayarı ve sunucuların ortak kullandığı bir önbellekle hepsi kapanır.',
    'banner' => 'Bakım modu açık. Ziyaretçiler siteyi kullanamıyor.',

    'status' => [
        'on' => 'Site bakımda',
        'off' => 'Site açık',
    ],

    'effects' => [
        'title' => 'Bakım sırasında',
        'visitors' => 'Ziyaretçiler ve API 503 yanıtı alır.',
        'queue' => 'Kuyruktaki işler bekler, bakım bitince çalışır.',
        'schedule' => 'Bu süreye denk gelen zamanlanmış görevler atlanır, sonradan çalıştırılmaz.',
    ],

    'link' => [
        'label' => 'Erişim bağlantısı',
        'copy' => 'Bağlantıyı kopyala',
        'copied' => 'Bağlantı kopyalandı.',
        'copy_failed' => 'Bağlantı kopyalanamadı. Seçip elle kopyalayın.',
        'hint' => 'Bu bağlantıyı açan herkes siteyi 12 saat kullanabilir. Bağlantı oturum açmaz, giriş yapmak yine gerekir. Sizin erişiminiz de 12 saat sürer; sonrasında bağlantıyı yeniden açın.',
        'ends' => 'Bakım bitince bağlantı geçersiz olur.',
        'missing' => 'Bakım erişim bağlantısı olmadan başlatıldı, bu yüzden paylaşılacak bir bağlantı yok.',
    ],

    'confirm' => [
        'enable' => [
            'title' => 'Bakım başlatılsın mı?',
            'message' => 'Site sizin dışınızdaki herkese hemen kapanır. Siz bu tarayıcıyla içeride kalırsınız.',
        ],
        'disable' => [
            'title' => 'Bakım bitirilsin mi?',
            'message' => 'Site hemen herkese açılır ve erişim bağlantısı geçersiz olur.',
        ],
    ],

    'messages' => [
        'enabled' => 'Bakım başladı.',
        'disabled' => 'Bakım bitti. Site açık.',
    ],

    'errors' => [
        'already_active' => 'Site zaten bakımda.',
        'busy' => 'Şu anda başka bir yönetici bakımı başlatıyor veya bitiriyor. Birazdan yeniden deneyin.',
        'not_enabled' => 'Bakım başlatılamadı. Nedeni log kayıtlarında.',
        'not_disabled' => 'Bakım bitirilemedi. Nedeni log kayıtlarında. Sunucuda "php artisan up" komutunu da çalıştırabilirsiniz.',
        'load_failed' => 'Bakım durumu yüklenemedi.',
    ],
];
