<?php

return [
    'title' => 'Yedekler',
    'tab_description' => 'Yedek alın, indirin ve silin',
    'subtitle' => 'Uygulamanın ve veritabanının yedekleri.',
    'entity' => 'Yedek',
    'start' => 'Şimdi yedek al',
    'download' => 'İndir',
    'delete' => 'Sil',
    'empty' => 'Henüz yedek yok.',
    'newest' => 'En yeni',
    'last_run' => 'Son yedekleme',
    'disk_errors_title' => 'Bazı diskler okunamıyor',

    'not_installed' => [
        'title' => 'Yedekleme paketi kurulu değil',
        'description' => 'Bu ekran spatie/laravel-backup ile çalışır. Aşağıdaki komutla kurun, ardından diskleri config/backup.php dosyasında belirleyin.',
    ],

    'fields' => [
        'created_at' => 'Tarih',
        'disk' => 'Disk',
        'name' => 'Dosya',
        'size' => 'Boyut',
        'status' => 'Durum',
        'requested_at' => 'Başlatıldığı tarih',
        'finished_at' => 'Bittiği tarih',
    ],

    'status' => [
        'queued' => 'Kuyrukta bekliyor',
        'running' => 'Sürüyor',
        'succeeded' => 'Tamamlandı',
        'failed' => 'Başarısız',
    ],

    'confirm' => [
        'download' => 'Arşivde veritabanı ve uygulamanın bütün anahtarlarını içeren .env dosyası bulunur. Güvenli bir yerde saklayın.',
        'delete' => '":name" dosyası ":disk" diskinden silinecek. Bu işlem geri alınamaz.',
        'delete_newest' => 'Bu, en yeni yedeğiniz.',
    ],

    'messages' => [
        'started' => 'Yedekleme kuyruğa alındı.',
    ],

    'blocked' => [
        'not_installed' => 'spatie/laravel-backup paketi kurulu değil.',
        'queue' => '":connection" kuyruk bağlantısı işleri web isteğinin içinde çalıştırıyor veya saklamıyor, yedekleme orada yarıda kalırdı. "database" veya "redis" gibi gerçek bir kuyruk kullanın ve bir kuyruk çalışanı başlatın.',
        'active' => 'Bir yedekleme zaten bekliyor veya sürüyor.',
    ],

    'run_errors' => [
        'failed' => 'Yedekleme başarısız oldu. Nedeni log kayıtlarında.',
        'locked' => 'Başka bir yedekleme sürdüğü için bu yedekleme başlamadı. Yarıda kesilen bir yedeklemeden sonra bu durumun düzelmesi bir saati bulabilir.',
        'interrupted' => 'Yedekleme zamanında bitmedi. Kuyruk çalışanının açık olduğunu ve log kayıtlarını kontrol edin.',
    ],

    'errors' => [
        'not_found' => 'Bu yedek artık yok veya diski okunamıyor.',
        'busy' => 'Yedekler başka bir istek tarafından kullanılıyor. Birazdan tekrar deneyin.',
        'not_queued' => 'Yedekleme kuyruğa alınamadı. Nedeni log kayıtlarında.',
        'state_not_saved' => 'Önbellek yedeklemenin durumunu saklamadı, bu yüzden yedekleme başlatılmadı. CACHE_STORE ayarını ve önbelleğe yazılabildiğini kontrol edin.',
        'not_readable' => 'Disk dosyayı vermedi. Nedeni log kayıtlarında.',
        'download_while_written' => 'Bu yedek hâlâ yazılıyor olabilir. Bir dakika sonra tekrar deneyin.',
        'delete_while_active' => 'Bir yedekleme bekliyor veya sürüyor. Bittikten sonra silin.',
        'not_deleted' => 'Yedek silinemedi ve yerinde duruyor. Nedeni log kayıtlarında.',
    ],
];
