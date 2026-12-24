<?php

return [

    'inactive' => 'Hesabınız aktif değil. Lütfen yönetici ile iletişime geçin.',
    'password_expired' => 'Parolanızın süresi doldu. Devam etmek için yeni bir parola belirleyin.',
    'turnstile' => [
        'required' => 'Lütfen güvenlik doğrulamasını tamamlayın.',
        'failed' => 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.',
        'load_failed' => 'Güvenlik doğrulaması yüklenemedi. Lütfen reklam engelleyiciyi kapatın veya daha sonra tekrar deneyin.',
    ],

    'login' => [
        'title' => 'Giriş Yap',
        'heading' => 'Tekrar Hoş Geldiniz',
        'subtitle' => 'Devam etmek için lütfen bilgilerinizi girin',
        'email_label' => 'E-posta Adresi',
        'email_placeholder' => 'ornek@firma.com',
        'password_label' => 'Parola',
        'forgot_password_link' => 'Parolanızı mı unuttunuz?',
        'remember' => 'Beni 30 gün boyunca hatırla',
        'submit' => 'Giriş Yap',
        'no_account' => 'Hesabınız yok mu?',
        'create_account' => 'Hesap oluştur',
        'passkey' => [
            'submit' => 'Passkey ile giriş yap',
            'failed' => 'Passkey ile giriş yapılamadı. Tekrar deneyin veya parolanızı kullanın.',
            'throttled' => 'Çok fazla deneme yapıldı. Bir dakika bekleyip tekrar deneyin.',
            'expired' => 'Oturumunuzun süresi doldu. Sayfayı yenileyip tekrar deneyin.',
        ],
    ],

    'register' => [
        'title' => 'Kayıt Ol',
        'heading' => 'Kayıt Ol',
        'subtitle' => 'Yeni bir hesap oluşturun',
        'first_name_label' => 'Ad',
        'first_name_placeholder' => 'Ad',
        'last_name_label' => 'Soyad',
        'last_name_placeholder' => 'Soyad',
        'email_label' => 'E-posta',
        'email_placeholder' => 'ornek@email.com',
        'password_label' => 'Parola',
        'password_confirmation_label' => 'Parolayı Onayla',
        'submit' => 'Kayıt Ol',
        'has_account' => 'Zaten bir hesabınız var mı?',
        'sign_in' => 'Giriş yap',
    ],

    'social_login' => [
        'divider' => 'veya',
        'continue_with' => ':provider ile devam et',
        'pending' => ':provider hesabınızla kaydoluyorsunuz. Bu hesap, yeni hesabınıza bağlanacak.',
        'pending_email' => ':provider hesabınızla (:email) kaydoluyorsunuz. Bu hesap, yeni hesabınıza bağlanacak.',
        'pending_existing' => 'Burada zaten hesabınız var mı? Parolanızla giriş yapın ve :provider hesabınızı profilinizden bağlayın.',
        'pending_cancel' => 'Bağlamadan kaydol',
        'cancelled' => ':provider ile giriş iptal edildi.',
        'failed' => ':provider ile bağlantı kurulamadı. Lütfen tekrar deneyin.',
        'unknown' => 'Bu :provider hesabı buradaki bir hesaba bağlı değil. Parolanızla giriş yapın, sonra profilinizden bağlayın.',
        'link_expired' => ':provider bağlama isteği artık geçerli değil. Profilinizden yeniden başlatın.',
        'taken' => 'Bu :provider hesabı zaten başka bir hesaba bağlı.',
        'already_linked' => 'Hesabınıza zaten başka bir :provider hesabı bağlı. Önce onu kaldırın.',
        'linked' => ':provider hesabınız bağlandı. Artık bu hesapla giriş yapabilirsiniz.',
    ],

    'forgot_password' => [
        'title' => 'Parolamı Unuttum',
        'heading' => 'Parolamı Unuttum',
        'subtitle' => 'E-posta adresinizi girin, size bir parola sıfırlama bağlantısı gönderelim.',
        'email_label' => 'E-posta',
        'email_placeholder' => 'ornek@email.com',
        'submit' => 'Parola Sıfırlama Bağlantısı Gönder',
        'back_to_login' => 'Girişe geri dön',
    ],

    'reset_password' => [
        'title' => 'Parolayı Sıfırla',
        'heading' => 'Parolayı Sıfırla',
        'subtitle' => 'Hesabınız için yeni bir parola belirleyin.',
        'email_label' => 'E-posta',
        'password_label' => 'Yeni Parola',
        'password_confirmation_label' => 'Yeni Parolayı Onayla',
        'submit' => 'Parolayı Sıfırla',
    ],

    'confirm_password' => [
        'title' => 'Parolayı Onayla',
        'heading' => 'Parolayı Onayla',
        'subtitle' => 'Burası güvenli bir alan. Devam etmeden önce lütfen parolanızı onaylayın.',
        'password_label' => 'Parola',
        'submit' => 'Onayla',
    ],

    'verify_email' => [
        'title' => 'E-posta Doğrulama',
        'heading' => 'E-posta Doğrulama',
        'subtitle' => 'Lütfen size gönderdiğimiz bağlantıya tıklayarak e-posta adresinizi doğrulayın.',
        'link_sent' => 'E-posta adresinize yeni bir doğrulama bağlantısı gönderildi.',
        'submit' => 'Doğrulama E-postasını Yeniden Gönder',
        'logout' => 'Çıkış Yap',
    ],

    'two_factor' => [
        'title' => 'İki Adımlı Doğrulama',
        'heading' => 'İki Adımlı Doğrulama',
        'subtitle' => 'Lütfen kimlik doğrulama uygulamanızdaki doğrulama kodunu girin.',
        'recovery_subtitle' => 'Lütfen acil durum kurtarma kodlarınızdan birini girin.',
        'recovery_code_label' => 'Kurtarma Kodu',
        'submit' => 'Doğrula',
        'use_code' => 'Doğrulama kodu kullan',
        'use_recovery_code' => 'Kurtarma kodu kullan',
    ],

    'password_expired_page' => [
        'title' => 'Parola Süresi Doldu',
        'heading' => 'Parola Süresi Doldu',
        'subtitle' => 'Parolanızın süresi doldu. Devam etmek için yeni bir parola belirleyin.',
        'current_password_label' => 'Mevcut Parola',
        'password_label' => 'Yeni Parola',
        'password_confirmation_label' => 'Yeni Parolayı Onayla',
        'submit' => 'Parolayı Güncelle',
        'logout' => 'Bunun yerine çıkış yap',
    ],

];
