<?php

return [
    'title' => 'Başarısız İşler',
    'tab_description' => 'Kuyrukta tamamlanamayan işler',
    'subtitle' => 'Arka planda başarısız olan işler. Nedenini giderdikten sonra yeniden deneyin veya silin.',
    'entity' => 'Başarısız iş',
    'unknown_job' => 'Bilinmeyen iş',
    'unavailable_title' => 'Başarısız işler gösterilemiyor',
    'empty' => 'Başarısız olan iş yok.',
    'all_queues' => 'Tüm kuyruklar',
    'show_detail' => 'Ayrıntıları göster',
    'detail_title' => 'Başarısız iş ayrıntıları',
    'retry' => 'Yeniden dene',
    'retry_all' => 'Tümünü yeniden dene',
    'delete' => 'Sil',
    'delete_all' => 'Tümünü sil',
    'retry_unavailable' => 'Bu iş yeniden denenemez: kuyruk bağlantısı işleri saklamıyor, artık tanımlı değil veya kayıtlı iş okunamıyor.',

    'fields' => [
        'name' => 'İş',
        'connection' => 'Bağlantı',
        'queue' => 'Kuyruk',
        'failed_at' => 'Başarısız olduğu tarih',
        'error' => 'Hata',
        'exception' => 'Hata metninin tamamı',
    ],

    'confirm' => [
        'retry' => '":name" kuyruğuna geri konacak ve yeniden çalışacak.',
        'retry_all' => 'Filtrede hangi kuyruk seçili olursa olsun :count başarısız iş kuyruklarına geri konacak ve yeniden çalışacak. Tek seferde en çok 500 iş alınır, yeniden denenemeyen işler listede kalır.',
        'delete' => '":name" silinecek. Sonrasında yeniden denenemez ve bu işlem geri alınamaz.',
        'delete_all' => 'Filtrede hangi kuyruk seçili olursa olsun :count başarısız iş silinecek. Sonrasında yeniden denenemezler ve bu işlem geri alınamaz.',
    ],

    'messages' => [
        'retried' => 'İş kuyruğuna geri kondu.',
        'retried_all' => ':count iş kuyruğuna geri kondu.',
        'skipped' => ':count iş yeniden denenemiyor ve listede kaldı.',
        'remaining' => ':count iş hâlâ yeniden denenmeyi bekliyor.',
        'flushed' => ':count başarısız iş silindi.',
    ],

    'unavailable' => [
        'driver' => 'Bu ekran başarısız işleri bir veritabanı tablosundan okur, ama queue.failed.driver ":driver". Ekranı kullanmak için "database-uuids" yapın.',
        'table' => '":table" tablosu yok. Oluşturmak için migration\'ları çalıştırın.',
    ],

    'errors' => [
        'not_found' => 'Bu başarısız iş artık yok. Yeniden denenmiş veya silinmiş olabilir.',
        'busy' => 'Başka bir yeniden deneme veya silme sürüyor. Birazdan tekrar deneyin.',
        'connection_not_retryable' => 'Bu iş yeniden denenemez: ":connection" kuyruk bağlantısı tanımlı değil veya işleri saklamıyor, bu yüzden iş kaybolurdu.',
        'payload_unreadable' => 'Bu iş yeniden denenemez: kayıtlı iş okunamıyor.',
        'payload_other_driver' => 'Bu iş yeniden denenemez: ":connection" bağlantısının şu anki sürücüsünden farklı bir sürücüyle kaydedilmiş, bu yüzden iş kaybolurdu.',
        'push_failed' => 'İş kuyruğa konamadı ve listede kaldı. Neden: :reason',
        'not_retried' => 'İş yeniden denenemedi ve listede kaldı.',
    ],
];
