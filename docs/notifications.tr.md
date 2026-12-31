# Bildirim Merkezi

Admin üst çubuğunda, oturum açmış kullanıcının **veritabanı bildirimlerini** gösteren bir zil: okunmamış rozeti, açılır liste, tek tek / toplu okundu işaretleme. Laravel'in standart `notifications` tablosu ve `Notifiable` trait'i üzerine kuruludur; kit `User` modeli bu trait'i zaten kullanır.

Her şey çağıran kullanıcıya göre kapsamlanır. Yetkilendirme bir permission değil, sahipliktir: her sorgu `$request->user()->notifications()` üzerinden çalışır, dolayısıyla başka bir kullanıcının bildirim id'si 404 döner.

## Kurulum

```bash
php artisan migrate
```

Paket migration'ları (`create_notifications_table`, `create_notification_opt_outs_table`) kendisi getirir; `vendor/` içinden yüklenirler, publish gerekmez.

- Uygulamanızda zaten bir `notifications` tablosu varsa (örneğin `php artisan notifications:table` ile oluşturulmuş), migration **atlanır** ve o tabloya dokunmaz.
- `notifiable_id` tamsayı değil string'dir: kit kullanıcılarının anahtarı UUID'dir.
- `notifications` migration'ının `down()` metodu bilerek boştur. `up()` uygulamaya ait bir tabloyu atlamış olabilir; geri alma `notifications` tablosunu asla silmez.

Yeni kurulumlar zili `AdminHeader.vue` ile alır. Bu dosyayı özelleştirmiş bir uygulama tek satırı elle ekler, bkz. `docs/UPGRADE.tr.md`.

## Bildirim Göndermek

Normal bir Laravel bildirimi ve `database` kanalı kullanın. Zil, bildirimin `toArray()` / `toDatabase()` sonucundan şu yapıyı okur:

| Anahtar    | Tip    | Not                                                                 |
| ---------- | ------ | ------------------------------------------------------------------- |
| `title`    | string | Satırın başlığı                                                     |
| `body`     | string | İsteğe bağlı ayrıntı metni                                          |
| `url`      | string | İsteğe bağlı bağlantı; yalnızca `http(s)` URL'leri izlenir          |
| `download` | bool   | İsteğe bağlı; `url` bir dosya döndürüyorsa `true`                   |
| `icon`     | string | İsteğe bağlı ikon sınıfı                                            |
| `severity` | string | İsteğe bağlı önem düzeyi                                            |

Tüm anahtarlar isteğe bağlıdır, fazladan anahtarlar saklanır. `url` aynı origin'deyse uygulama içinde, değilse normal gezinmeyle açılır. `download: true` ise her zaman normal tarayıcı gezinmesi kullanılır, böylece dosya iner.

```php
namespace App\Notifications;

use Illuminate\Notifications\Notification;

class InvoicePaid extends Notification
{
    public function __construct(private readonly string $number, private readonly string $url) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Fatura ödendi',
            'body' => "{$this->number} numaralı fatura ödendi.",
            'url' => $this->url,
        ];
    }
}
```

```php
$user->notify(new InvoicePaid('INV-1042', url('/admin/invoices/1042')));
```

## Canlı Güncelleme (Reverb)

Laravel Echo bağlıysa yeni bildirim anında toast gösterir ve rozeti günceller; açık liste de yenilenir. Echo yoksa hiçbir şey değişmez: zil, sayfa yüklemesinde ve pencere odağında yenilenir.

1. Uygulamada Reverb kurulu değilse `php artisan sk:install --modules=reverb` ile kurun. Kit, `resources/js/app.ts` dosyasını güncelleyebildiğinde bildirim zilini otomatik olarak bağlar.

   Reverb zaten yapılandırılmışsa ve zil henüz bağlı değilse `resources/js/app.ts` içindeki mevcut Echo kurulumunu kullanın. Gerekirse mevcut `@laravel/echo-vue` import'una `echo` ekleyin ve aşağıdaki import'u bir kez ekleyin:

   ```ts
   import { connectNotifications } from '@/composables/useNotifications';
   ```

   Mevcut `configureEcho(...)` çağrısından sonra şu satırı bir kez ekleyin:

   ```ts
   connectNotifications(() => echo());
   ```

2. Bildirime, `database`'den sonra `broadcast` ekleyin:

   ```php
   public function via(object $notifiable): array
   {
       return ['database', 'broadcast'];
   }
   ```

3. `php artisan reverb:start` ve bir queue worker çalıştırın (Laravel broadcast'leri kuyruğa atar).

Zil, Laravel'in varsayılan private kanalını dinler: `App.Models.User.{id}`. Modül, uygun callback'i `routes/channels.php` dosyasına yazar; kendi dosyanızı koruyorsanız id'leri string olarak karşılaştırın, çünkü kit kullanıcılarının anahtarı UUID'dir. Toast, listeyle aynı `title`, `body`, `url`, `icon` ve `severity` anahtarlarını okur.

Kit'in `Content-Security-Policy` başlığı, `BROADCAST_CONNECTION=reverb` iken `REVERB_HOST:REVERB_PORT` adresindeki sokete izin verir. Tarayıcılar başka bir adres kullanıyorsa (`VITE_REVERB_HOST` farklıysa) o adresi `starter-kit.security.csp_extra_origins` listesine ekleyin, örneğin `wss://ws.example.com`.

## Kullanıcı Tercihleri

Kullanıcı, her bildirim türünü panelden ve e-postayla alıp almayacağını seçebilir. Türleri bir service provider'ın `boot()` metodunda kaydedin:

```php
use Lvntr\StarterKit\Facades\NotificationTypes;

NotificationTypes::register('invoices', [InvoicePaid::class, InvoiceOverdue::class], 'Faturalar', 'Ödenen ve geciken faturalar');
NotificationTypes::register('reports', WeeklyReport::class, 'notifications.weekly_report', channels: ['mail']);
```

- Parametreler: değişmeyecek bir anahtar (harf, rakam, `-`, `_`), bir veya daha fazla bildirim sınıfı, etiket ve açıklama (çeviri anahtarı ya da düz metin) ve kullanıcının kapatabileceği kanallar (`database`, `mail`; varsayılan ikisi).
- **Profil → Bildirimler** sekmesi, bir tür kaydedilince görünür. Kit kendisi hiçbir tür kaydetmez.
- **Yalnızca kayıtlı türler kapatılabilir.** Şifre sıfırlama gibi zorunlu e-postaları kaydetmeyin: her zaman gönderilirler.
- Kullanıcı kapatana kadar her tür açıktır. `broadcast`, panel tercihini izler.
- Tercih, Laravel her kanalı gönderirken uygulanır (`NotificationSending`); `via()` değişmez, kuyruktaki bildirimler de kapsanır. Eloquent alıcılar için geçerlidir, `Notification::route(...)` için değil.
- Tablonun kendisi `SkNotificationPreferences` bileşenidir (`@lvntr/components/ui/SkNotificationPreferences.vue`); herhangi bir sayfada kullanabilirsiniz.

## Endpoint'ler

Tüm rotalar `/notifications` altındadır ve `web` + `auth` katmanındadır; e-posta doğrulama açıkken `verified` da eklenir. `check.permission` arkasında değildir. Yanıtlar standart `ApiResponse` zarfını kullanır; aşağıdaki şekiller `data` kısmıdır.

| Method | Path                           | Rota adı                         | `data`                                                                                     |
| ------ | ------------------------------ | -------------------------------- | ------------------------------------------------------------------------------------------ |
| GET    | `/notifications`               | `notifications.list`             | `{ items: [{ id, type, data, read_at, created_at }], unread_count, pagination: { current_page, last_page, per_page, total } }` |
| GET    | `/notifications/unread-count`  | `notifications.unread-count`     | `{ unread_count }`                                                                         |
| POST   | `/notifications/{id}/read`     | `notifications.mark-read`        | `{ unread_count }`                                                                         |
| POST   | `/notifications/read-all`      | `notifications.mark-all-read`    | `{ unread_count: 0 }`                                                                      |
| GET    | `/notifications/preferences`   | `notifications.preferences`      | `[{ key, label, description, channels: { database?, mail? } }]`                            |
| PUT    | `/notifications/preferences`   | `notifications.preferences.save` | aynı liste; gövde `{ preferences: { invoices: { mail: false } } }`, gönderilmeyen tercihler değişmez |

- `GET /notifications`, `page` ve `per_page` alır (varsayılan 15, en fazla 50); en yeni önce gelir.
- `items[].data`, bildiriminizin döndürdüğü veridir; `read_at` ve `created_at` API biçimli tarihlerdir.
- Yazan rotalar dakikada 60 istekle sınırlıdır.
- Liste rotasının adı bilerek `index` değil `list`'tir: `index`, hiç seed edilmeyen `notifications.read` permission'ını türetirdi ve production bunu reddederdi. Rota adları `CheckResourcePermission::PACKAGE_UNRESTRICTED_ROUTES` içindedir.

## Zil

`SkNotificationBell`, `AdminHeader.vue` içinde bağlıdır; açılır paneli (`SkNotificationPanel`) ilk açılışta tembel yüklenir. Durum [`useNotifications`](./composables.tr.md#usenotifications) composable'ından gelir.

- **Sessiz sayaç hatası.** Okunmamış sayısı her admin sayfasında yenilenir ve sessizce başarısız olur: 500 (tablo henüz migrate edilmemiş), doğrulanmamış kullanıcı için yönlendirme veya ağ hatası son bilinen sayıyı korur. Toast ve yeniden deneme yoktur.
- **Odakta yenileme.** Sayı her zil mount'unda okunur; pencere yeniden odak aldığında veya görünür olduğunda da, 30 saniyede en fazla bir kez olacak şekilde okunur.
- **Polling yoktur.** [Canlı güncelleme](#canlı-güncelleme-reverb) bağlı değilse yeni bildirim bir sonraki sayfa yüklemesinde veya pencere odağında görünür.
- Bir satıra tıklamak onu okundu yapar ve `url`'sine gider; listeyi açmak hiçbir şeyi okundu yapmaz.
- Oturum açan kullanıcı değiştiğinde durum sıfırlanır.

## Rotaları Override Etmek

Vendor rotaları (`src/routes/notifications.php`) otomatik bağlanır. Değiştirmek için uygulamanızda `routes/web/notification-route.php` oluşturun: bu dosya varken kit kendi rotalarını bağlamaz ve `routes/web.php` orkestratörünüz sizinkini yükler. Dosya varsayılan olarak gönderilmez.

Rota adlarını ve sahiplik kapsamını koruyun. Override `check.permission` altında yüklenirse yukarıdaki adlar yine permission gerektirmeyen sayılır; kullanıcı kapsamını bırakan bir override bu korumayı da bırakmış olur.

## İlgili

- [composables.tr.md](./composables.tr.md): `useNotifications`
- [UPGRADE.tr.md](./UPGRADE.tr.md): özelleştirilmiş `AdminHeader.vue`'ye zil eklemek
