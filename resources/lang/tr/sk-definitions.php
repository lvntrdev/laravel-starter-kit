<?php

return [
    'title' => 'Tanımlar',
    'subtitle' => 'Form, filtre ve tablolarda kullanılan listeler: departman, etiket, iptal nedeni gibi.',
    'entity' => 'Kayıt',
    'dictionary' => 'Liste',
    'add_entry' => 'Kayıt ekle',
    'edit_entry' => 'Kaydı düzenle',
    'new_dictionary' => 'Yeni liste',
    'system' => 'Sistem',
    'system_hint' => 'Uygulama bu listeye bağlı çalışır. Etiket, renk ve ikon değiştirilebilir; kayıt eklenemez, silinemez ve sıralanamaz.',
    'inactive' => 'Pasif',
    'empty' => 'Henüz liste yok.',
    'load_error' => 'Listeler yüklenemedi.',
    'move_up' => ':name kaydını yukarı taşı',
    'move_down' => ':name kaydını aşağı taşı',
    'delete_confirm' => '":name" silinecek. Bu kaydı kullanan veriler artık etiketini göstermez.',

    'fields' => [
        'key' => 'Liste anahtarı',
        'key_hint' => 'Kodda kullanılır, örneğin department. Sonradan değiştirilemez.',
        'value' => 'Değer',
        'value_hint' => 'Kayıtlarda saklanır, örneğin sales. Sonradan değiştirilemez.',
        'label' => 'Etiket',
        'severity' => 'Renk',
        'severity_none' => 'Yok',
        'icon' => 'İkon',
        'icon_hint' => 'İkon sınıfı, örneğin pi pi-tag',
        'is_active' => 'Aktif',
        'is_active_hint' => 'Pasif kayıt tüm listelerden kalkar. Bu kaydı kullanan veriler artık etiketini göstermez.',
    ],

    'errors' => [
        'system_locked' => 'Uygulama bu listeye bağlı çalıştığı için kayıt eklenemez, silinemez ve sıralanamaz.',
        'value_exists' => 'Bu değer listede zaten var.',
        'order_stale' => 'Liste bu sırada değişti. Yenileyip tekrar deneyin.',
        'key_format' => 'Anahtar bir harfle başlar; yalnızca Türkçe karakter içermeyen harf, rakam, tire ve alt çizgi kullanılabilir.',
        'value_format' => 'Değerde yalnızca Türkçe karakter içermeyen harf, rakam, nokta, tire ve alt çizgi kullanılabilir.',
    ],
];
