# Uçtan Uca Smoke Testi (Playwright)

Bu doküman paket deposunun kendi geliştiricileri içindir. Kit'i kuran uygulamanın testleriyle ilgisi yoktur; burada anlatılan dosyaların hiçbiri uygulamalara gitmez.

## Neyi kapsar

On Playwright spec'i, kit'in kritik akışlarını kurulu bir uygulamada gerçek bir Chromium tarayıcısıyla çalıştırır.

`admin-smoke.spec.ts`:

1. Seed edilmiş bir yönetici hesabıyla giriş yapar.
2. Benzersiz adlı bir kullanıcı oluşturur ve listede göründüğünü doğrular.
3. Bu kullanıcıya yönetici olmayan bir rol atar ve atamanın kaydedildiğini doğrular.
4. Zararsız ve geri alınabilir bir Ayarlar alanını değiştirir, başarı mesajını doğrular.
5. Çıkış yapar ve `/login` adresine yönlendirildiğini doğrular.

`two-factor.spec.ts`:

1. Profil → İki Faktörlü Doğrulama üzerinden 2FA'yı açar: parolayı onaylar, sonra kurulum anahtarından hesaplanan gerçek bir TOTP kodu girer.
2. Yeniden giriş yapar, kod sorulduğunu doğrular ve kurtarma kodlarından biriyle geçer.
3. 2FA'yı kapatır.

Kendi seed hesabıyla çalışır (`e2e-2fa@example.test`); 2FA açıkken yarıda kalan bir çalıştırma, smoke spec'inin girişini engellemez. Seeder'ı yeniden çalıştırmak (fixture uygulamasında `php artisan db:seed --class='Database\Seeders\E2EAdminSeeder'`) 2FA'yı tekrar kapatır.

`passkeys.spec.ts`: bir passkey ekler, onunla giriş yapar, siler ve sonrasında reddedildiğini doğrular.

`social-login.spec.ts`: giriş ve hesap bağlamanın sağlayıcıya doğru istekle yönlendiğini, yanlış state taşıyan bir callback'in reddedildiğini doğrular. Sağlayıcıya hiç bağlanılmaz.

`webhooks.spec.ts`: Ayarlar > Webhook'lar üzerinden bir endpoint ekler ve spec içinde çalışan bir alıcıya test olayı gönderir. İmzayı dialog'da gösterilen secret ile denetler. Ardından hata yanıtını, yeniden göndermeyi, panelden oluşturulan kullanıcıyı (`user.created`) ve silmeyi dener. Dialog'ları ve sekmeyi erişilebilirlik sorunları için de denetler.

`backups.spec.ts`: Ayarlar > Yedekler üzerinden gerçek `spatie/laravel-backup` ile yedek alır, parola onayından sonra indirir, arşivi açar ve siler.

`failed-jobs.spec.ts`: Ayarlar > Başarısız İşler üzerinden bir işi yeniden dener, kuyruğun kaybedeceği bir işin yeniden denenemediğini doğrular ve kalanları siler.

`generated-domain.spec.ts`: bootstrap script'inin `make:sk-domain` ile ürettiği Ürünler ekranlarını kullanır: iki dilli ve iki dosyalı bir kayıt oluşturur, düzenler, dosyaları kaldırır; sonra sıralar, arar ve dışa aktarır. Yükseltme modunda (`SK_UPGRADE_FROM`) atlanır.

`form-wizard.spec.ts`: aynı Ürün rotalarıyla kaydeden çok adımlı bir form (`FB.wizard()`) kullanır: sunucu hatası olan adım kullanıcıyı durdurur, adım kontrolü hiçbir şey kaydetmez, son adım kaydı oluşturur. Bu da yükseltme modunda atlanır.

`datatable-editing.spec.ts`: bir ürünün fiyatını tabloda klavyeyle değiştirir; reddedilen değerin kalmadığını ve fiyata göre sıralı tabloda düzenlenen satırın yer değiştirdiğini doğrular. Sonra Kullanıcılar tablosunun bir görünümünü hesaba kaydeder, varsayılan yapar ve ikinci bir kullanıcıyla (`e2e-viewer@example.test`) paylaşır; o kullanıcı görünümü kullanabilir ama değiştiremez. Fiyat testi yükseltme modunda atlanır. Seeder iki kullanıcının da kayıtlı görünümlerini siler.

Bu bir **smoke testidir, tam kapsam değildir**. jsdom tabanlı Vitest testlerinin (`stubs/package.json` → `npm run test`) yapısı gereği göremediği gerçek tarayıcı sorunlarını yakalar: Inertia gidiş-dönüşleri, yönlendirmeler, oturum yönetimi. Her sayfayı kapsamayı, başka tarayıcıları (Firefox/WebKit) veya görsel karşılaştırmayı bilerek denemez; kapsamın gerekçesi `plan-docs/2026-09-06-playwright-e2e-smoke.md` dosyasındadır.

## Yerelde çalıştırma

Depo kökünden:

```bash
E2E_BASE_URL="$(bash scripts/bootstrap-fixture-app.sh)" && export E2E_BASE_URL && npm run test:e2e
```

`scripts/bootstrap-fixture-app.sh` sırasıyla şunları yapar:

- geçici bir Laravel iskeleti kurar ve bu checkout'u Composer path repository olarak ekler;
- paketin kurulumunu etkileşimsiz çalıştırır, geçici bir SQLite veritabanını migrate eder ve E2E yönetici kullanıcılarını seed eder;
- 2FA'yı açar (yeni kurulumda kapalı gelir) ve sıkı giriş sınırını kapatır (spec'ler aynı hesapla dakikada üçten fazla giriş yapar);
- frontend dosyalarını derler, bir geliştirme sunucusu ve bir kuyruk worker'ı başlatır. Worker'a webhook, yedek ve başarısız iş spec'lerinin ihtiyacı vardır; özel webhook adreslerine de orada izin verilir.

Script, fixture uygulamasının adresini yazdırır. `npm run test:e2e` (Playwright, `tests/e2e/`) bu adresi `E2E_BASE_URL` ile okur.

Yedek spec'i `sqlite3` ve `unzip` komut satırı araçlarını ister. `sqlite3` yoksa bootstrap script'i baştan durur; `unzip` için denetim yapmaz.

Script'i yeni bir geçici dizinle yeniden çalıştırmak güvenlidir; bu checkout'u yalnız path repository kaynağı olarak okur, değiştirmez.

## Ortam değişkenleri

| Değişken | Kullanan | Varsayılan | Not |
|---|---|---|---|
| `FIXTURE_DIR` | `scripts/bootstrap-fixture-app.sh` | yeni bir geçici dizin | Geçici Laravel iskeletinin kurulduğu yer |
| `E2E_PORT` | `scripts/bootstrap-fixture-app.sh` | `8000` | Fixture uygulamasının geliştirme sunucusunun portu |
| `E2E_BASE_URL` | `tests/e2e/playwright.config.ts` | bootstrap script'i yazdırır | Playwright spec'lerinin açtığı temel adres |
| `E2E_ADMIN_EMAIL` | `scripts/e2e/fixtures/E2EAdminSeeder.php` | sabit, yalnız test için bir adres | "Giriş yap" adımının kullandığı yönetici hesabı |
| `E2E_ADMIN_PASSWORD` | `scripts/e2e/fixtures/E2EAdminSeeder.php` | sabit, yalnız test için bir metin | Silinip atılan SQLite fixture'ının test parolası; gerçek bir sistemde asla kullanılmaz. 2FA spec'inin hesabı da bunu kullanır |

## Neden `stubs/` altında değil

Playwright, bootstrap script'i ve seeder, kit'in kurulu davranışını test etmek için bu deponun kendi araçlarıdır; bir uygulamanın kurması gereken bağımlılıklar değildir. Bu yüzden devDependency ve `test:e2e` script'i yalnız **kök** `package.json` dosyasındadır; `scripts/e2e/` ve `tests/e2e/` de `sk:install`/`sk:update` komutlarının uygulamalara kopyaladığı `stubs/` ağacının dışında durur (bkz. `CLAUDE.md`, "The three code trees").

## CI

`.github/workflows/ci.yml` içindeki ayrı `e2e` job'ı, her PR'da bootstrap script'ini ve tüm spec'leri diğer test job'larından bağımsız ve onlarla paralel çalıştırır. Hata olursa Playwright test raporunu sonradan incelemek için build artifact'i olarak yükler.
