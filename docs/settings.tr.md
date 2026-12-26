# Ayarlar

Settings modülü, operasyonel yapılandırmayı admin panel içinde merkezi hale getirir.

## Bölümler

- `general` — uygulama adı, site gösterim saat dilimi fallback'i, aktif arayüz dilleri, logo yükleme/silme, admin dashboard hoş geldin mesajı (opsiyonel WYSIWYG)
- `auth` — kayıt, e-posta doğrulama, şifre sıfırlama, iki faktör kullanılabilirliği, passkey, sosyal giriş sağlayıcıları, giriş denemesi limiti ve parola politikası (minimum uzunluk, geçerlilik süresi, karmaşıklık kuralları)
- `social_login` — Google, GitHub ve Microsoft ile giriş: sağlayıcı başına açık/kapalı, client ID ve secret, ayrıca Microsoft tenant. Bkz. [auth.tr.md](./auth.tr.md#sosyal-giriş)
- `mail` — mailer, SMTP host/port, kimlik bilgileri, gönderici adres/adı, saatlik gönderim sınırı (`send_limit`, `0` = sınırsız)
- `storage` — media disk seçimi ve S3 uyumlu / AWS kimlik bilgileri
- `file_manager` — yükleme boyutu, kabul edilen MIME listesi, ses/video toggle'ları
- `turnstile` — özellik toggle'ı, sağlayıcı (`provider`: `turnstile` veya `recaptcha`), site key ve secret key
- `system_banner` — giriş yapmış tüm kullanıcılara gösterilen duyuru: metin, tür, başlangıç ve bitiş, kapatılabilir veya sabit. Bkz. [Duyuru](#duyuru)
- `api_integrations` — Postman ve Apidog senkronizasyon kimlik bilgileri; Ayarlar sekmesinde değil, API Routes sayfasındaki bir pencerede düzenlenir
- `api_clients` — Passport OAuth2 istemcilerini listeleme, oluşturma, güncelleme ve silme
- `api_tokens` — Personal Access Token listeleme, iptal etme ve tek seferlik token oluşturma
- `definitions` — form ve tabloların kullandığı listeler. Bkz. [definitions.tr.md](./definitions.tr.md)
- `webhooks` — sistem yöneticileri için giden webhook adresleri ve gönderimleri. Bkz. [webhooks.tr.md](./webhooks.tr.md)
- `maintenance` — sistem yöneticileri için siteyi kapatma ve açma. Bkz. [Bakım modu](#bakım-modu)
- `backups`, `failed_jobs` — sistem yöneticileri için yedekler ve başarısız kuyruk işleri. Bkz. [backups-and-failed-jobs.tr.md](./backups-and-failed-jobs.tr.md)
- `system_health` — sistem yöneticileri için Settings içinde `sk:doctor` sonuçları

## Saklama Modeli

Ayarlar veritabanında tutulur ve setting service katmanı üzerinden çözülür.

Hassas anahtarlar `config/settings.php` ile şifrelenebilir.

Mevcut örnekler:

- `mail.password`
- `storage.spaces_secret`
- `storage.aws_secret`
- `storage.hetzner_secret`
- `storage.r2_secret`
- `turnstile.secret_key`
- `postman.api_key`
- `apidog.access_token`
- `social_login.google_client_secret`
- `social_login.github_client_secret`
- `social_login.microsoft_client_secret`

Secret değerler frontend'e geri gönderilmez. Settings payload'ı, ham secret string'i döndürmeden arayüzün bir değerin var olup olmadığını gösterebilmesi için `*_is_set` boolean alanlarını kullanır.

## Route Yüzeyi

Admin modülü şu route'ları sunar:

- `settings.index`
- `settings.update.general`
- `settings.update.auth` — `two_factor` değerini kapatmak `system_admin` rolü ister; bu işlem iki adımlı girişi bütün kullanıcılardan siler
- `settings.update.mail` — `system_admin` rolü ister; `settings.update` izni olan diğer kullanıcılar formu salt okunur görür. SMTP host'unu değiştirmek ya da silmek mail şifresinin yeniden girilmesini ister
- `settings.update.storage` — kısmi güncelleme: yalnız gönderilen anahtarlar yazılır (boş bir secret kayıtlı olanı korur). Depolama sekmesi her sağlayıcının bilgilerini ayrı kaydeder ve bir diski yalnız `{ media_disk }` göndererek aktif eder; kayıt, sonuçtaki değerlere (gönderilen alanlar kayıtlı olanların üzerine) göre değerlendirilir: bir bulut diski bucket, anahtar ve secret (artı sağlayıcısının gerektirdiği bölge ve/veya endpoint) olmadan aktif edilemez, aktif diskin bucket ya da anahtarı temizlenemez ve bir depolama taşıması aktifken kullandığı diskin bucket, endpoint, bölge ya da anahtarı değiştirilemez. `media_disk` dışındaki her anahtar `system_admin` rolü ve yeni onaylanmış şifre ister; `settings.update` izni olan diğer kullanıcılar sağlayıcı formlarını salt okunur görür.
- `settings.update.fileManager`
- `settings.update.turnstile`
- `settings.social-login.save` — `PUT /settings/social-login`, `settings.update` ister
- `settings.update.postman` — `PUT /settings/postman`
- `settings.update.apidog` — `PUT /settings/apidog`
- `settings.testMail`
- `settings.upload.logo` — `POST settings/logo`
- `settings.delete.logo` — `DELETE settings/logo`
- `system-health.run` — **Settings → System Health** sekmesinden `POST /system-health/run`
- `settings.definitions.{list,add,reorder,save,remove}` — `/settings/definitions`, **Tanımlar** sekmesi. Bkz. [definitions.tr.md](definitions.tr.md)
- `settings.storage-migration.{status,start,verify}` — `/settings/storage-migration`, `settings.update` ister. Bkz. [storage-migration.tr.md](storage-migration.tr.md)
- `settings.webhooks.*`, `settings.backups.*`, `settings.failed-jobs.*` — yalnızca `system_admin`. Bkz. [webhooks.tr.md](webhooks.tr.md) ve [backups-and-failed-jobs.tr.md](backups-and-failed-jobs.tr.md)
- `settings.system-banner.save` — `PUT /settings/system-banner`, **Duyuru** sekmesi. `settings.update` ister; override dosyası `routes/web/system-banner-route.php`
- `settings.maintenance.{show,enable,disable}` — `GET`, `POST` ve `DELETE /settings/maintenance`, **Bakım Modu** sekmesi. Yalnızca `system_admin`; override dosyası `routes/web/maintenance-route.php`. Bkz. [Bakım modu](#bakım-modu)

## Çalışma Zamanı Notları

- `SettingsController@index`, gruplanmış settings payload'ını timezone seçenekleri ve tanımlı dil listesiyle birlikte döner
- **Genel** saat dilimi, `users.timezone` değeri `null` olan kullanıcıların site fallback'idir; açıkça saat dilimi seçen kullanıcı bu değeri override eder. Tam çözüm zinciri için [Saat Dilimleri](timezone.tr.md) belgesine bakın
- yazma akışları ince tutulur: FormRequest -> DTO -> Action
- `mail`, `storage` ve `turnstile` gruplarındaki secret alanlar artık saklanan değeri değil, `null` ve buna eşlik eden `*_is_set` bayraklarını döner
- secret alanı boş gönderildiğinde mevcut veritabanı veya config tabanlı değer korunur
- logo yükleme/silme akışı, ana `SkForm` dışında küçük bir JSON yan akışı olarak çalışır
- logo yükleme/silme uçları artık standart `ApiResponse` zarfını kullanır
- Auth sekmesinde iki faktörü kapatmak, değişiklik gönderilmeden önce yöneticiye onay sorar; çünkü kullanıcı güvenliğini etkiler
- Güvenlik sekmesi dört alt sekmeye bölünmüştür: **Kimlik Doğrulama** (kayıt, e-posta doğrulama, şifre sıfırlama, iki faktör, passkey, giriş denemesi limiti), **Parola Politikası** (minimum uzunluk, geçerlilik süresi gün sayısı, karmaşıklık toggle'ları), **Bot Koruması** (Cloudflare Turnstile veya Google reCAPTCHA v2) ve **Sosyal Giriş** (Google, GitHub, Microsoft)
- `auth.login_throttle = '0'` Fortify giriş rate limiter'ını **devre dışı bırakmaz** — hiçbir admin ayarı web login'ini tamamen limitsiz bırakamaz. Bunun yerine sert `login` limiter'ını daha gevşek `login-relaxed` tabanına çevirir (`stubs/app/Providers/FortifyServiceProvider.php`'de tanımlı); varsayılan `'1'`'dir (sert limiter). Bu anahtar yalnızca **web** (Fortify) login'ini yönetir — API auth route'larının bu ayardan bağımsız kendi sabit sınırları vardır; bkz. [auth.tr.md](auth.tr.md#çalışma-zamanı-kuralları).
- parola politikası ayarları (`password_min_length`, `password_require_mixed_case`, `password_require_numbers`, `password_require_symbols`) `PasswordValidationRules` aracılığıyla her yeni parolaya uygulanır; mevcut parolalar hiçbir zaman geçersiz olmaz
- `auth.password_expiry_days > 0` `EnsurePasswordNotExpired` middleware'ini etkinleştirir; `password_changed_at` değeri yapılandırılan gün sayısından daha eski olan kullanıcılar, parolalarını güncelleyene kadar adanmış, guest tarzı bir parola-süresi-doldu ekranına (`password.expired` rotası) yönlendirilir; `0` ayarı geçerlilik süresini devre dışı bırakır
- parola geçerlilik süresi muaf rotalar: parola-süresi-doldu sayfası (`password.expired`), çıkış, iki faktör challenge, Fortify parola uç noktaları — redirect döngüsü oluşamaz
- `users.password_changed_at` her parola yazımında güncellenir (kayıt, sıfırlama, profil güncelleme, yönetici kullanıcı oluşturma/güncelleme); mevcut kullanıcılar migration sırasında `now()` değeriyle geri doldurulmuştur
- Turnstile ayarları login, register ve forgot-password formlarındaki challenge davranışını besler
- Bot koruması aynı anda yalnızca biri aktif olan iki sağlayıcıyı destekler: Cloudflare Turnstile veya Google reCAPTCHA v2 (checkbox). Seçim Ayarlar -> Güvenlik -> Bot Koruması bölümünden yapılır ve `turnstile.provider` olarak saklanır
- Değişmeyenler: istek alanı hâlâ `cf_turnstile_response`, middleware alias'ı hâlâ `turnstile`, aç/kapa anahtarı ve anahtar çifti hâlâ `services.turnstile.*` / `TURNSTILE_*`, bileşen hâlâ `TurnstileWidget`
- Bot koruması yalnızca web login, register ve forgot-password formlarını kapsar. API `auth/login` ve `auth/register` endpoint'leri asla CAPTCHA ile korunmaz: paket middleware'i `api` middleware grubundaki route'ları atlar (`routes/api/public-api.php`'nin eski kopyalarında kalmış `turnstile` alias'ı dahil) ve bunlar oran sınırlamasıyla korunur (login IP başına 5/dk artı e-posta başına 3/dk, register IP başına 5/dk). `api` grubu dışında kaydedilen API route'ları muaf değildir.
- Geçiş kuralı: sağlayıcıyı değiştirmek için yeni sağlayıcının site key ve secret key değerleri girilmelidir. Yalnızca env yolu: uygulamanın kendi `config/services.php` dosyasındaki `turnstile` bloğuna `'provider' => 'recaptcha'` ekleyin (saklanan ayar config'e üstündür)
- CSP, Google'ın reCAPTCHA origin'lerini yalnızca reCAPTCHA aktif ve etkin sağlayıcı olduğu sürece ekler
- Mevcut kurulumlar: önce `sk:update` çalıştırın. Kendi `app/Rules/TurnstileRule.php` veya `app/Actions/Fortify/ValidateTurnstile.php` dosyasını paket kuralından geçmeyecek şekilde yeniden yazmış bir uygulama Cloudflare'e karşı doğrulamaya devam eder ve geçişten sonra her girişi reddeder; reCAPTCHA seçmeden önce gelen sürümleri geri yükleyin
- API entegrasyon ayarları Postman ve Apidog sync kimlik bilgilerini saklar; secret alanlar diğer sırlar gibi şifrelenir ve `*_is_set` bayraklarını kullanır
- API client ve token yönetimi, Passport admin route'larıyla çalışan ayrı Settings sekmeleridir; yeni oluşturulan secret/token değerleri yalnızca bir kez gösterilir ve sonradan geri getirilemez
- System Health bir Settings sekmesi olarak render edilir ve raporunu `sk:doctor --json` çıktısından alır
- `config:cache` (ve `optimize`) saklanan ayarları hiç okumaz: önbellek dosyasında yalnızca `.env` kaynaklı değerler bulunur, çözülmüş hiçbir secret `bootstrap/cache/config.php` içine yazılmaz. Saklanan ayarlar her boot'ta uygulanır. Eski bir sürümün yazdığı önbellek dosyası bunları hâlâ içerir; güncellemeden sonra bir kez `php artisan config:cache` çalıştırın
- depolama taşıması sürerken aktif depolama değiştirilemez
- parola değişikliği (profil ekranı, yönetici düzenlemesi, API), parola sıfırlama gibi hesabın OAuth token'larını iptal eder ve diğer oturumlarını kapatır; kullanıcı silme de aynısını yapar. Kullanıcının kendi parolasını değiştirdiği oturum açık kalır
- test-mail hataları sunucu tarafında loglanır ve ham SMTP exception detayı kullanıcıya gösterilmez
- **Genel** sekmesindeki `welcome_message` alanı `FB.editor()` ile yazılır; içerik hem yazılırken (FormRequest `prepareForValidation` hook'u) hem okunurken (DashboardController defense-in-depth geçişi) `App\Support\HtmlSanitizer` üzerinden sanitize edilerek admin dashboard'da render edilir
- `SettingService::setValue()` / `setGroup()` fonksiyonları `HTML_SAFE_KEYS` whitelist'indeki anahtarları `HtmlSanitizer::clean()`'den geçirir — FormRequest, tinker, scheduled command ve queue job'lar aynı sanitizer'ı kullanır, böylece normal setting API'si üzerinden sanitize edilmemiş HTML DB'ye yazılamaz

## Duyuru

**Ayarlar > Duyuru**, giriş yapmış tüm kullanıcılara admin başlığının altında tek bir mesaj gösterir. Giriş sayfasında görünmez.

- Metin düz yazıdır, en fazla 500 karakterdir ve yazıldığı gibi görünür; dile göre çevrilmez.
- Kullanıcılar yeni veya değişen duyuruyu bir sonraki sayfa açılışında görür. Açık bırakılan sayfa, bitiş zamanı geçse bile kendiliğinden değişmez.
- Başlangıç ve bitiş cihazınızın saatiyle girilir, UTC olarak saklanır. Boş bırakılırsa duyuru hemen başlar ve siz kapatana kadar kalır.
- Kapatılan duyuru o tarayıcıda, o kullanıcı için kapalı kalır. Metni, türü veya zamanı değiştirirseniz yeniden görünür; duyuruyu kapatıp açmak yetmez.

Sunucu duyuruyu paylaşılan `systemBanner` Inertia prop'uyla gönderir (`{ version, message, severity, dismissible }` veya `null`); `AdminLayout.vue` içindeki `SkSystemBanner` çizer. PHP'de `Lvntr\StarterKit\Domain\Setting\SystemBanner::current()` aynı değeri döner.

## Bakım modu

**Ayarlar > Bakım Modu** (yalnızca `system_admin`) siteyi kapatır ve yeniden açar. Laravel'in kendi `php artisan down` ve `php artisan up` komutlarını çalıştırır; panel ile komut satırı bu yüzden hep aynı durumu gösterir.

- Bakımı başlatmak parolanızı sorar. Sizin tarayıcınız içeride kalır; API dahil herkes 503 yanıtı alır. `/up` 200 dönmeyi sürdürür.
- Bakım açıkken sekmede bir erişim bağlantısı görünür. Bağlantıyı açan herkes siteyi 12 saat kullanabilir, ama yine giriş yapması gerekir. Sizin erişiminiz de 12 saat sürer; sonrasında bağlantıyı yeniden açın. Bakım bitince bağlantı geçersiz olur.
- İçeride olan herkes, duyurunun yerinde sabit bir uyarı görür.
- Kuyruktaki işler bekler ve sonra çalışır (`--force` ile çalışan worker beklemez). Bakıma denk gelen zamanlanmış görevler atlanır ve sonradan çalışmaz; `evenInMaintenanceMode()` kullananlar bunun dışındadır.
- **Siteye artık giremiyorsanız sunucuda `php artisan up` komutunu çalıştırın.**
- Varsayılan sürücü yalnızca isteği yanıtlayan sunucuyu kapatır. Birden fazla sunucuda `APP_MAINTENANCE_DRIVER=cache` ayarlayın ve `APP_MAINTENANCE_STORE` ile sunucuların ortak kullandığı bir cache store'u gösterin. Bu sürücüde cache'i temizlemek bakımı bitirir.
- `php artisan down` çalıştıran bir dağıtım betiği erişim bağlantısını değiştirir; betiğin `php artisan up` komutu panelden başlattığınız bakımı da bitirir.
- Ziyaretçiler Laravel'in sade 503 sayfasını görür; sayfa dakikada bir yenilenir. Kendi sayfanız için `resources/views/errors/503.blade.php` ekleyin.

Panelden başlatma ve bitirme, bağlantı yazılmadan denetim kaydına geçer. Başka bir kullanıcı taklit edilirken ikisi de kapalıdır.

## Auth ayar anahtarları

`auth` grubu aşağıdaki anahtarları sunar. Her kurulum için iki farklı default değer geçerlidir:

- **Seeder (yeni kurulum)** — `sk:install` sırasında `_03_SettingSeeder` tarafından yazılan değer. Yalnızca yeni kurulumlar için geçerlidir; seeder var olan bir satırın üzerine yazmaz.
- **Runtime fallback (anahtar DB'de yokken)** — anahtarın veritabanında bulunmadığı durumda `SettingsDefaultsQuery::auth()` tarafından kullanılan değer. Yükseltme yapan kurulumlar seeder çalıştırmadan önce bu değerleri kullanır. Fallback'ler v13.6.0'da getirilen sertleştirilmiş baseline'ı yansıtır: daha önce hiç seed edilmemiş kurulumlar için `email_verification` ve `two_factor` okuma yolunda etkin (`'1'`) olarak varsayılır.

| Anahtar | Tür | Seeder (yeni kurulum) | Runtime fallback (anahtar yokken) | Açıklama |
|---|---|---|---|---|
| `registration` | boolean | `'1'` | `'1'` | Yeni kullanıcıların kendileri kayıt olmasına izin ver |
| `password_reset` | boolean | `'1'` | `'1'` | E-posta tabanlı şifre sıfırlamaya izin ver |
| `email_verification` | boolean | `'0'` | `'1'` | Giriş öncesi e-posta doğrulama zorunlu |
| `two_factor` | boolean | `'0'` | `'1'` | İki faktörlü kimlik doğrulamayı etkinleştir |
| `passkeys` | boolean | `'0'` | `'0'` | Passkey ile girişe izin ver. Anahtar yalnız kullanıcı modeliniz destekliyorsa görünür |
| `login_throttle` | boolean | `'1'` | `'1'` | `'1'` = sert Fortify `login` limiter; `'0'` = gevşek `login-relaxed` tabanı (asla tamamen kapanmaz) |
| `password_min_length` | integer (string) | `'10'` | `10` | Minimum parola uzunluğu |
| `password_expiry_days` | integer (string) | `'0'` | `0` | Parolanın geçerlilik süresi (gün); `0` = sınırsız |
| `password_require_mixed_case` | boolean | `'1'` | `'1'` | Parolada büyük ve küçük harf zorunlu |
| `password_require_numbers` | boolean | `'1'` | `'1'` | Parolada en az bir rakam zorunlu |
| `password_require_symbols` | boolean | `'1'` | `'1'` | Parolada en az bir sembol zorunlu |

Tüm değerler veritabanında string olarak saklanır. `SettingsDefaultsQuery::auth()` metodu, frontend veya uygulama katmanına ulaşmadan önce bunları doğru PHP tiplerine dönüştürür.

## HTML-safe anahtarlar

Zengin metin içeriği tutan setting anahtarları `SettingService::HTML_SAFE_KEYS` listesinde yer alır. Hangi yoldan gelirse gelsin, bu anahtarlara yazılan değerler DB'ye ulaşmadan önce sanitize edilir. Şu an takip edilenler:

- `general.welcome_message`

Gelecekte editor ile yazılan HTML tutan bir setting eklenirse listeye yeni kayıt düşün. Frontend tarafı için [FormBuilder Editor alan API'si](formbuilder.tr.md#editor-alan-apisi) bölümüne bakın.

## İyi Pratik

Yazma işlemlerini özel Action sınıflarında tutun ve doğrulama için request sınıflarını kullanın. Ayarlar arayüzü iş mantığının yerine geçmemeli, servis katmanını yansıtmalıdır.
