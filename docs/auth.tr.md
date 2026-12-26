# Kimlik Doğrulama

Starter kit, web kimlik doğrulama için Laravel Fortify'ı ve API kimlik doğrulama için Passport'u birlikte kullanır.

## Web Kimlik Doğrulama

Hazır akışlar şunlardır:

- giriş
- kayıt
- şifremi unuttum
- şifre sıfırlama
- e-posta doğrulama
- şifre onayı
- iki faktör doğrulama ekranı

Bu ekranlar `resources/js/pages/Auth/` altında yer alır.

Şifre onayı formu dakikada 6 deneme kabul eder. Bunu `config/fortify.php` içindeki `fortify.limiters.confirm-password` ile değiştirin; varsayılan değer `6,1,confirm-password`.

Bot koruması ayarlardan etkinleştirildiğinde login, register ve forgot-password formları ortak `TurnstileWidget` bileşenini render eder ve `cf_turnstile_response` sunucu tarafında doğrulanır.

Sağlayıcı Cloudflare Turnstile veya Google reCAPTCHA v2'dir (checkbox); aynı anda yalnızca biri aktiftir, Ayarlar -> Güvenlik -> Bot Koruması bölümünden seçilir ve `turnstile.provider` olarak saklanır. Başka hiçbir şey değişmedi: istek alanı hâlâ `cf_turnstile_response`, middleware alias'ı hâlâ `turnstile`, aç/kapa anahtarı ve anahtar çifti hâlâ `services.turnstile.*` / `TURNSTILE_*`, bileşen hâlâ `TurnstileWidget`.

Bot koruması yalnızca web login, register ve forgot-password formlarını kapsar. API `auth/login` ve `auth/register` endpoint'leri asla CAPTCHA ile korunmaz: paket middleware'i `api` middleware grubundaki route'ları atlar (`routes/api/public-api.php`'nin eski kopyalarında kalmış `turnstile` alias'ı dahil) ve bunlar oran sınırlamasıyla korunur (login IP başına 5/dk artı e-posta başına 3/dk, register IP başına 5/dk). `api` grubu dışında kaydedilen API route'ları muaf değildir.

- Sağlayıcıyı değiştirmek için yeni sağlayıcının site key ve secret key değerleri girilmelidir. Yalnızca env yolu: uygulamanın kendi `config/services.php` dosyasındaki `turnstile` bloğuna `'provider' => 'recaptcha'` ekleyin (saklanan ayar config'e üstündür).
- CSP, Google'ın reCAPTCHA origin'lerini yalnızca reCAPTCHA aktif ve etkin sağlayıcı olduğu sürece ekler.
- Mevcut kurulumlar: önce `sk:update` çalıştırın. Kendi `app/Rules/TurnstileRule.php` veya `app/Actions/Fortify/ValidateTurnstile.php` dosyasını paket kuralından geçmeyecek şekilde yeniden yazmış bir uygulama Cloudflare'e karşı doğrulamaya devam eder ve geçişten sonra her girişi reddeder; reCAPTCHA seçmeden önce gelen sürümleri geri yükleyin.

## Profil Güvenliği

Giriş yapmış kullanıcılar için ayrıca şu güvenlik araçları vardır:

- profil bilgisi güncelleme
- şifre güncelleme
- iki faktör ayarları
- açık olduklarında passkey'ler ve bağlı sosyal hesaplar
- recovery code görüntüleme ve yeniden üretme için şifre onayı
- tarayıcı oturum yönetimi
- avatar yükleme ve silme

Bu akışlar profil ekranı ve `routes/web/profile-route.php` içindeki ilişkili route'lar üzerinden çalışır.

## Parola Politikası

Parola politikası, **Ayarlar → Güvenlik → Parola Politikası** yönetici sekmesi tarafından yönetilir. Kurallar `auth.*` ayar anahtarları olarak saklanır ve `PasswordValidationRules` tarafından runtime'da uygulanır.

| Ayar anahtarı | Uyguladığı kural |
|---|---|
| `auth.password_min_length` | Minimum karakter sayısı (varsayılan: `10`) |
| `auth.password_require_mixed_case` | Büyük ve küçük harf zorunlu |
| `auth.password_require_numbers` | En az bir rakam zorunlu |
| `auth.password_require_symbols` | En az bir sembol zorunlu |

Her Fortify akışı aktif kuralları otomatik devralır — kayıt, şifre sıfırlama, şifre onayı ve profil şifre güncelleme. Yönetici kullanıcı oluşturma/güncelleme akışları da aynı kuralları uygular.

Politika değiştiğinde mevcut kullanıcıların parolaları geçersiz olmaz — yalnızca yeni gönderilen parolalar güncel kurala karşı ölçülür.

### Parola geçerlilik süresi

`auth.password_expiry_days` değerini `0`'dan büyük bir değere ayarlamak `EnsurePasswordNotExpired` middleware'ini etkinleştirir. `password_changed_at` zaman damgası yapılandırılan gün sayısından daha eski olan kimlik doğrulanmış kullanıcılar, parolalarını güncelleyene kadar adanmış, guest tarzı bir parola-süresi-doldu ekranına (`password.expired` rotası) yönlendirilir. `0` değeri (varsayılan) geçerlilik süresini tamamen devre dışı bırakır.

`password_changed_at`, her parola yazımında otomatik olarak güncellenir: kayıt, şifre sıfırlama, profil güncelleme ve yönetici kullanıcı oluşturma/güncelleme. Mevcut kullanıcılar, migration çalıştığında `now()` değeriyle geri doldurulduğundan, deploy tarihinden itibaren geçerlilik sürecini başlatırlar; anında süresi dolmuş duruma düşmezler.

## Çalışma Zamanı Kuralları

- pasif kullanıcılar web oturumu başlatamaz; Fortify login pipeline'ı status değeri `active` olmayan hesapları engeller
- `auth.login_throttle = '1'` (varsayılan, sert limiter) olduğunda login denemeleri sınırlıdır: dakikada IP başına 10, hesap ve IP çifti başına 5, hesap başına 3 deneme. Ayarlar → Güvenlik'ten `'0'` yapıldığında sınır kalkmaz, daha gevşek `login-relaxed` limiter'ına (IP başına dakikada 30) geçilir: hiçbir admin ayarı web login'ini limitsiz bırakamaz
- API auth route'larının bu ayardan bağımsız kendi sabit sınırları vardır: login dakikada IP başına 5 ve hesap başına 3, kayıt ve iki faktör challenge'ı dakikada 5 deneme kabul eder
- web'deki iki faktör challenge'ının ayrı bir limiter'ı vardır: bekleyen giriş başına dakikada 5 deneme
- istek üzerine mail gönderen route'lar (kayıt, şifremi unuttum, doğrulama mailini yeniden gönderme) IP başına saatlik ortak bir sınırı paylaşır: Ayarlar → Mail'deki saatlik gönderim sınırının beşte biri, en az 1 ve en çok 10. Gönderim sınırı tanımlı değilken bu sınır da yoktur; kayıt yalnız e-posta doğrulama açıkken sayılır. Limiter, `app/Providers/FortifyServiceProvider.php` dosyanızdaki `mail-trigger`'dır
- iki faktör challenge'ı **tek kullanımlık** — yanlış kod, boş submit veya geçersiz recovery code challenge id'sini anında iptal eder; client yeni bir id almak için tekrar login olmak zorundadır. Şifre değişikliği de challenge'ı sona erdirir; bu hem web hem API için geçerlidir
- forgot-password POST route'u, eşleşme anında dinamik olarak Turnstile middleware'i alır
- **API'de self-delete blokelidir.** `UserPolicy::delete` actor === target durumunda `false` dönüyor, yani `DELETE /api/v1/users/{self}` `users.delete` izni taşıyan kullanıcılar için bile 403 dönüyor. Desteklenen tek self-removal akışı Profile UI'daki password-confirmed Fortify yolu.

### Passkey ile giriş

Kullanıcılar parola yerine parmak izi, yüz tanıma veya güvenlik anahtarıyla giriş yapabilir. Özellik **varsayılan olarak kapalıdır**.

**Açma.** `php artisan migrate` çalıştırın (`passkeys` tablosu), ardından Ayarlar → Güvenlik altında **Passkey ile giriş** anahtarını (`auth.passkeys`) açın. Anahtar yalnızca kullanıcı modeli `Laravel\Fortify\Contracts\PasskeyUser` sözleşmesini uyguluyorsa görünür; kit'in `User` modeli uygular. Kapatma hemen etkili olur. Açtıktan sonra, route cache kullanıyorsanız `php artisan route:cache` komutunu yeniden çalıştırın ve Octane gibi uzun ömürlü worker'ları yeniden başlatın.

Kullanıcılar passkey'lerini profil sayfalarında, iki adımlı doğrulamanın altından ekler ve siler. İkisi de yakın zamanda parola onayı ister ve kimliğe bürünme sırasında engellenir.

- **Kim giriş yapabilir:** yalnızca status değeri `active` olan hesaplar. Kendi provider'ınız `Passkeys::authorizeLoginUsing()` çağırıyorsa bu kontrolün yerini alır ve aynı kuralı tekrarlaması gerekir.
- **Neler atlanır:** passkey ile girişte 2FA kodu da Turnstile/reCAPTCHA da sorulmaz. Parola geçerlilik süresi yine uygulanır.
- **İstek sınırı:** IP başına, giriş yapılmışsa kullanıcı başına da dakikada 10 istek. `auth.login_throttle` bu sınırı gevşetmez.
- **Passkey'ler ne zaman silinir:** "Parolanızı mı unuttunuz?" ile sıfırlamada, parolayı başkası belirlediğinde (Kullanıcılar ekranı veya API) ve kullanıcı silindiğinde. Kullanıcı kendi parolasını değiştirdiğinde kalır; hesap pasife alındığında da kalır ama çalışmaz.
- **HTTPS:** tarayıcılar HTTPS ister (`localhost` hariç); IP adresiyle açılan sitede passkey çalışmaz.
- **Alan adı:** passkey'ler `APP_URL` host'una bağlıdır. `APP_URL`, kullanıcıların açtığı adresle aynı olmalıdır; yeni bir alan adına geçmek tüm passkey'leri geçersiz kılar.

### Sosyal giriş

Kullanıcılar Google, GitHub veya Microsoft hesabıyla giriş yapabilir. Her sağlayıcı **varsayılan olarak kapalıdır**.

**Açma.**

1. Kurulu bir uygulama `composer require laravel/socialite` (yeni kurulum `sk:install --modules=socialite` verebilir) ve `php artisan migrate` (`sk_social_accounts` tablosu) çalıştırır.
2. Ayarlar → Güvenlik → **Sosyal Giriş** ekranını açıp sağlayıcının anahtarını açın. Callback adresi, client ID ve secret alanları görünür.
3. Callback adresini kopyalayın: `https://your-app.test/auth/{provider}/callback`; `{provider}` yerine `google`, `github` veya `microsoft` gelir.
4. Sağlayıcıda anahtarları oluşturun ve bu callback adresini kaydedin:
   - **Google:** Google Cloud Console → APIs & Services → Credentials → Create credentials → OAuth client ID, tür "Web application"; adres "Authorized redirect URIs" altına girilir.
   - **GitHub:** Settings → Developer settings → OAuth Apps → New OAuth App; adres "Authorization callback URL" alanıdır.
   - **Microsoft:** Microsoft Entra admin center → App registrations → New registration; adresi "Web" yönlendirme adresi olarak ekleyin ve "Certificates & secrets" altında bir secret oluşturun (kimliğini değil, değerini girin).
5. Client ID ve secret değerlerini girip kaydedin. Anahtarlar `.env` dosyasında değil, yalnızca ayar deposunda durur (secret şifreli).

Microsoft için **tenant** kimlerin giriş yapabileceğini belirler: `common` (varsayılan), `organizations`, `consumers` ya da kendi tenant ID veya alan adınız. Uygulama kaydında seçilen hesap türleriyle uyumlu olmalıdır.

Callback adresi, sitenin açıldığı host'u izler. Kullanıcıların gerçekten açtığı adresi kaydedin; her ek host sağlayıcıda ayrıca kaydedilmelidir.

- **Kim giriş yapabilir:** sağlayıcı hesabı, status değeri `active` olan bir hesaba bağlı olan kişi.
- **Bağlama:** giriş yapmış kullanıcı, profildeki "Bağlı Hesaplar" sekmesinden bağlar ve bağlantıyı kaldırır. İkisi de yakın zamanda parola onayı ister ve kimliğe bürünme sırasında engellenir. Bir sağlayıcı hesabı tek kullanıcıya aittir; kullanıcı da sağlayıcı başına tek hesap bağlar.
- **Yeni kişiler:** kayıt açıksa adı ve e-postası dolu gelen kayıt formuna gider, parolasını belirler ve hesap bağlı olarak açılır. E-posta doğrulaması dahil normal kayıt kuralları işler. Kayıt kapalıysa giremez.
- **E-posta ile eşleştirme yok:** var olan bir hesap, adresler aynı diye bağlanmaz. Parolayla giriş yapıp profilden bağlayın.
- **İkinci adım:** parolayla girişte olduğu gibi 2FA sorulur. Sosyal girişte Turnstile/reCAPTCHA sorulmaz ve "beni hatırla" yoktur. Parola geçerlilik süresi yine uygulanır.
- **İstek sınırı:** giriş, callback ve bağlama adreslerinde IP başına, giriş yapılmışsa kullanıcı başına da dakikada 10 istek.
- **Bağlantılar ne zaman silinir:** "Parolanızı mı unuttunuz?" ile sıfırlamada, parolayı başkası belirlediğinde (Kullanıcılar ekranı veya API) ve kullanıcı silindiğinde. Kullanıcı kendi parolasını değiştirdiğinde kalır; hesap pasife alındığında da kalır ama çalışmaz.
- **Sağlayıcıyı kapatma:** giriş ve bağlama adresleri 404 döner. Var olan bağlantılar kalır ve kaldırılabilir; hiçbir sağlayıcı açık olmasa da bağlantısı olan kullanıcı profil sekmesini görür.
- **Denetim kaydı:** bağlama ve kaldırma etkinlik günlüğüne yazılır. Parola ve silme kurallarıyla silinen bağlantılar yalnızca uygulama günlüğünde sayı olarak görünür.
- **`SESSION_SAME_SITE=strict` çalışmaz:** tarayıcı sağlayıcıdan dönerken oturum çerezini göndermez; giriş ve bağlama başarısız olur. Varsayılan `lax` değerini koruyun.

### Zaten açık olan bir oturumu kesmek

Yukarıdaki login anındaki kontrol, **zaten açık** bir oturuma ulaşamaz — aksi hâlde bir kullanıcıyı pasifleştiren yönetici, o kullanıcının çerezinin süresinin dolmasını beklemek zorunda kalırdı. Bu boşluğu iki parça kapatır.

**`EnsureUserIsActive` middleware'i.** `StarterKitServiceProvider::boot()` tarafından `sk.active` alias'ı olarak kaydedilir ve `web` ile `api` gruplarına eklenir; böylece mevcut bir kurulum `bootstrap/app.php` dosyasına dokunmadan `composer update` ile bunu alır. Her istekte kimliği doğrulanmış model üzerindeki `status` değerini okur ve değer operatörün deny-list'indeyse oturumu sonlandırır:

- **API / JSON isteği** → kitin dokümante edilmiş `ApiResponse` zarfında `403` (zarf middleware içinde kurulur; bu yüzden biçim `ApiExceptionHandler`'ın kayıtlı olmasına bağlı değildir).
- **Web isteği** → stateful guard'dan çıkış yapılır, session invalidate edilir, CSRF token yeniden üretilir ve login anındaki engelin kullandığı aynı `sk-auth.inactive` metniyle isimli `login` route'una yönlendirilir.
- **Kimlik bilgisi kesilemeyen web isteği** (`web` grubundan geçen bir token guard) veya `login` route'u olmayan bir uygulama → düz `403`. Yönlendirme döngüye girerdi, çünkü sonraki istek aynı kimlik bilgisiyle gelir.

**Bilinçli olarak fail-open'dır.** `users.status` kolonunu kitin kontrol etmediği uygulamalara da gider ve toplu kilitlenme, bir saniye önce pasifleştirilmiş bir hesaba fazladan bir istek servis etmekten çok daha kötüdür. Şu durumlarda istek geçirilir: listelenen hiçbir guard'da kullanıcı yoksa; listelenen bir guard `auth.guards` altında tanımlı değilse ya da çözümlenirken hata fırlatıyorsa; modelde `status` attribute'u yoksa; `status` null, bool veya string'e normalize olmayan başka bir değerse; ya da normalize edilmiş değer deny-list'te **değilse** — bilinmeyen string'ler dahil. Middleware asla "active değil, o hâlde engelle" çıkarımı yapmaz; yalnızca açıkça listelenmiş bir status'ü engelleyebilir.

**`RevokeUserAccessAction`.** Middleware yalnızca `web`/`api` gruplarından geçen isteklere etki eder. Bir kullanıcının normalize edilmiş status değeri deny-list'teki bir değere **geçtiğinde**, bu action ek olarak Passport access **ve** refresh token'larını, kullanılmamış authorization/device code'ları (bunlar aksi hâlde hâlâ yeni bir access token'a çevrilebilir) ve kullanıcının veritabanı session satırlarını iptal eder. Yalnızca gerçek bir geçişte çalışır — bir yıldır pasif olan bir kullanıcının adını düzenlemek hiçbir şey iptal etmez — ve çağırana asla hata fırlatmaz, çünkü status yazımı zaten commit edilmiştir. Şifre değişikliği, şifre sıfırlama ve kullanıcının silinmesi de aynı erişimleri iptal eder; bkz. [Diğer oturumları kapatmak](#diğer-oturumları-kapatmak).

**Yapılandırma** — `config/starter-kit.php`, `security` bloğu:

| Anahtar | Varsayılan | Ne yapar |
|---|---|---|
| `security.enforce_active_status` | `true` | Kill switch. `false` hem middleware'i hem de status değişimindeki token iptalini devre dışı bırakır. Şifre değişikliği, sıfırlama ve silme erişimi yine iptal eder. |
| `security.active_status_denied` | `['inactive', 'banned']` | Oturumu sonlandıran tek status kümesi. Bilinçli olarak, gönderilen `userStatus` definition'ının ürettiği iki non-active değerle sınırlıdır. |
| `security.active_status_guards` | `['web', 'api']` | Her istekte incelenen guard'lar. |
| `security.csp_extra_origins` | `[]` | Kitin Content-Security-Policy başlığında görsel, medya ve bağlantılar için izin verilen ek origin'ler. Origin'i tam yazın (`https://cdn.example.com`, `wss://…`). Depolama diskleriniz ve Reverb soketi kendiliğinden eklenir. |
| `security.csp_nonce` | `false`; `sk:install` yeni projenin `.env` dosyasına `STARTER_KIT_CSP_NONCE=true` yazar | Inline script'ler `'unsafe-inline'` yerine yalnız o isteğin nonce değeriyle çalışır. Kendi Blade dosyalarınızdaki her inline `<script>` etiketine `nonce="{{ Vite::cspNonce() }}"` ekleyin, yoksa tarayıcı onu engeller. Eski bir projede açmadan önce `resources/views/app.blade.php` içindeki tema script'inde de bulunduğunu kontrol edin. Başlık `local` ortamında gönderilmez; bu yüzden başka bir ortamda test edin. |

> `mergeConfigFrom` yalnızca **üst seviye** anahtarları birleştirir. Bu sürümden önce yayınlanmış bir `config/starter-kit.php` hiç `security` anahtarı taşımaz ve vendor bloğunu bütün olarak devralır; **kısmi** bir `security` dizisi taşıyan bir dosya ise yazmadığı her iç anahtar için vendor bloğunun yerine geçer. Bu yüzden middleware, gönderilen literal değerleri birebir tekrarlayan sınıf sabitlerine (`EnsureUserIsActive::ENFORCE_DEFAULT` / `::DENIED_DEFAULT` / `::GUARDS_DEFAULT`) düşer; her iki kitle de aynı değerleri çözer.

### Diğer oturumları kapatmak

**`web` grubunda `AuthenticateSession`.** `StarterKitServiceProvider`, Laravel'in `AuthenticateSession` middleware'ini de `web` grubuna ekler; böylece mevcut bir kurulum `bootstrap/app.php` dosyasına dokunmadan `composer update` ile bunu alır. Middleware, giriş yapılmış her tarayıcı oturumunu kullanıcının parola hash'iyle damgalar; ikisi artık eşleşmediğinde oturumu bir sonraki istekte kapatır. Henüz damgası olmayan bir oturum (güncellemeden önce açılmış olan) kapatılmaz, damgalanır. Sınıfı ya da `auth.session` alias'ını zaten listeleyen bir `web` grubuna dokunulmaz.

- **Şifre değişikliği veya sıfırlama, kullanıcıyı diğer her yerde oturumdan çıkarır.** Profilden şifre güncelleme, bir yöneticinin kullanıcının şifresini değiştirmesi ve şifremi-unuttum sıfırlaması hash'i değiştirir; bu yüzden diğer tüm tarayıcı ve cihazlar, "beni hatırla" çerezleri dahil, oturumdan çıkar. Kullanıcı kendi şifresini değiştirdiğinde o an kullandığı tarayıcıda oturumu açık kalır.
- **"Diğer tarayıcı oturumlarını kapat" her session sürücüsünde çalışır.** Profildeki işlem önce şifreyi doğrular, ardından session guard'ın `logoutOtherDevices()` metodu üzerinden şifreyi yeniden hash'ler ve yeni bir remember token kaydeder; bu, `file`, `redis`, `memcached` ve `cookie` store'larında tutulan oturumları da kapatır. `database` sürücüsünde diğer session satırları ayrıca silinir, böylece oturum listesinden hemen düşerler. Yeniden hash'leme model event'leri olmadan çalışır: `password_changed_at` (geçerlilik süresi sayacı) değişmez ve activity log'a şifre değişikliği yazılmaz.
- `PurgeOtherSessionsAction`, varsayılan guard'ın aynı kullanıcıyla giriş yapmış bir session guard olmasını ister; değilse başarı bildirmek yerine `LogicException` fırlatır.

## API Kimlik Doğrulama

API tarafında Passport kullanılır:

- personal access token desteği
- `POST /api/v1/auth/register` ve `POST /api/v1/auth/login` public'tir ve throttle uygulanır
- `POST /api/v1/auth/two-factor-challenge` public'tir ve throttle uygulanır
- `POST /api/v1/auth/logout` ve `GET /api/v1/auth/me` için `auth:api` gerekir

### API Auth Akışı

- `register`, yalnızca email verification kapalıysa `201` ile `{ user, token }` döner
- email verification açıkken `register`, token vermeden `201` ile `{ user, requires_verification: true }` döner
- `login`, `{ user, token }`, `{ requires_verification: true }` veya `{ requires_two_factor: true, challenge }` şekillerinden birini dönebilir
- `two-factor-challenge`, API 2FA akışını `code` veya `recovery_code` ile tamamlar ve başarı durumunda `{ user, token }` döner
- istemciler, her başarılı auth yanıtında token beklemek yerine `requires_verification` ve `requires_two_factor` alanlarına göre dallanmalıdır

## Passport Yapılandırması

Token ömürleri ve scope kataloğu `config/starter-kit.php` dosyasında `passport` anahtarı altında tanımlanır ve boot sırasında `StarterKitServiceProvider` tarafından uygulanır (`laravel/passport` kurulu değilse no-op'tur).

| Config anahtarı (`passport.…`) | Env değişkeni | Varsayılan | Etkisi |
|---|---|---|---|
| `provider` | `STARTER_KIT_PASSPORT_PROVIDER` | `users` | Otomatik kaydedilen `api` guard'ının arkasındaki auth provider. Guard yalnızca uygulama zaten `auth.guards.api` tanımlamamışsa sentezlenir — kendi tanımladığınız bir custom guard asla ezilmez. |
| `access_token_minutes` | `PASSPORT_TOKEN_MINUTES` | `60` | Access token TTL'i, `Passport::tokensExpireIn()` üzerinden uygulanır. |
| `refresh_token_days` | `PASSPORT_REFRESH_TOKEN_DAYS` | `14` | Refresh token TTL'i, `Passport::refreshTokensExpireIn()` üzerinden uygulanır. |
| `personal_token_days` | `PASSPORT_PERSONAL_TOKEN_DAYS` | `30` | Personal Access Token TTL'i, `Passport::personalAccessTokensExpireIn()` üzerinden uygulanır. |
| `scopes` | — | 5 örnek scope (`users.read`, `users.write`, `files.read`, `files.write`, `admin`) | `Passport::tokensCan()` ile kaydedilen scope kataloğu. Aynı zamanda `/admin/api-tokens` üzerinden bir PAT oluşturulurken `StoreApiTokenRequest`'in doğruladığı allow-list'tir — bu katalog dışında bir scope istemek, Passport'a hiç ulaşmadan validation hatasıyla reddedilir. Katalogda bulunsa bile literal `*` allow-list'ten çıkarılır, yani UI üzerinden wildcard scope'lu bir PAT asla oluşturulamaz. |
| `default_scopes` | — | `[]` (boş) | `Passport::setDefaultScope()` ile uygulanan scope(lar). Yalnızca `scopes` doluyken etkilidir. |
| `cookie_refresh` | `PASSPORT_COOKIE_REFRESH` | `false` | Giriş yapmış tarayıcıya API çerezi veren `POST /oauth/token/refresh` route'unu açar. Bu çerez iptal edilemez: çıkıştan veya şifre sıfırlamadan sonra bile süresi dolana kadar çalışır. Kapalıyken route 404 döner. |

Set edildiğinde (null olmayan, boş olmayan bir string) hâlâ öncelikli olan iki legacy env değişkeni vardır:

- `PASSPORT_TOKEN_DAYS` (gün) — `access_token_minutes`'ı ezer; değer dakikaya çevrilmek için `24 * 60` ile çarpılır.
- `PASSPORT_PERSONAL_TOKEN_MONTHS` (ay) — `personal_token_days`'i ezer; değer güne çevrilmek için `30` ile çarpılır.

İkisi de sırasıyla `passport.access_token_days` / `passport.personal_token_months` config anahtarlarına eşlenir; bu anahtarların varsayılanı `null`'dur — set edilmedikleri sürece yukarıdaki dakika/gün anahtarları geçerli olur.

**Scope enforcement opt-in'dir.** `passport.scopes`'u doldurmak tek başına hiçbir şeyi kısıtlamaz — yalnızca katalog ve (isteğe bağlı) default'u kaydeder. Bir route'u gerçekten kısıtlamak için Passport'un kendi `scope`/`scopes` middleware'ini route'a eklemeniz gerekir (örn. `->middleware('scope:users.read')`). `scopes`'u boş bırakmak Passport'un implicit `*` scope'unu korur, böylece mevcut istemciler ve token'lar değişmeden çalışmaya devam eder. `/admin/api-clients` üzerinden oluşturulan OAuth2 istemcilerinin hiç scope taşımadığını unutmayın (kaldırıldı — bkz. [API İstemcileri ve Token'lar](./api-clients.tr.md)); yukarıdaki scope kataloğu yalnızca Personal Access Token'lar için geçerlidir.

## API İstemcileri ve Token'lar

Admin paneli, Passport OAuth2 istemcilerini ve Personal Access Token'ları (PAT) yönetmek için bir arayüz sunar:

- `/admin/api-clients` — OAuth2 istemcilerini listele, oluştur, güncelle ve sil
- `/admin/api-tokens` — Personal Access Token'ları yönet

İstemci secret'ları ve PAT değerleri yalnızca oluşturma anında dismiss edilemeyen bir modal içinde bir kez gösterilir; plaintext olarak hiçbir zaman saklanmaz. Ayrıntılı belge için bkz. [API İstemcileri ve Token'lar](./api-clients.tr.md).

## Notlar

- tarayıcı tarafındaki auth deneyimi için Fortify kullanın
- harici veya token tabanlı API tüketicileri için Passport kullanın
- aynı user model kullanılsa bile web ve API auth sorumluluklarını ayrı düşünün
