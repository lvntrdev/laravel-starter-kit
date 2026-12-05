# Bildirim Merkezi

Admin üst çubuğunda, oturum açmış kullanıcının **veritabanı bildirimlerini** gösteren bir zil: okunmamış rozeti, açılır liste, tek tek / toplu okundu işaretleme. Laravel'in standart `notifications` tablosu ve `Notifiable` trait'i üzerine kuruludur; kit `User` modeli bu trait'i zaten kullanır.

Her şey çağıran kullanıcıya göre kapsamlanır. Yetkilendirme bir permission değil, sahipliktir: her sorgu `$request->user()->notifications()` üzerinden çalışır, dolayısıyla başka bir kullanıcının bildirim id'si 404 döner.

## Kurulum

```bash
php artisan migrate
```

Paket migration'ı (`create_notifications_table`) kendisi getirir; `vendor/` içinden yüklenir, publish gerekmez.

- Uygulamanızda zaten bir `notifications` tablosu varsa (örneğin `php artisan notifications:table` ile oluşturulmuş), migration **atlanır** ve o tabloya dokunmaz.
- `notifiable_id` tamsayı değil string'dir: kit kullanıcılarının anahtarı UUID'dir.
- `down()` bilerek boştur. `up()` uygulamaya ait bir tabloyu atlamış olabilir; geri alma `notifications` tablosunu asla silmez.

Yeni kurulumlar zili `AdminHeader.vue` ile alır. Bu dosyayı özelleştirmiş bir uygulama tek satırı elle ekler, bkz. `docs/UPGRADE.tr.md`.

## Bildirim Göndermek

Normal bir Laravel bildirimi ve `database` kanalı kullanın. Zil, bildirimin `toArray()` / `toDatabase()` sonucundan şu yapıyı okur:

| Anahtar    | Tip    | Not                                                                 |
| ---------- | ------ | ------------------------------------------------------------------- |
| `title`    | string | Satırın başlığı                                                     |
| `body`     | string | İsteğe bağlı ayrıntı metni                                          |
| `url`      | string | İsteğe bağlı bağlantı; yalnızca `http(s)` URL'leri izlenir          |
| `icon`     | string | İsteğe bağlı ikon sınıfı                                            |
| `severity` | string | İsteğe bağlı önem düzeyi                                            |

Tüm anahtarlar isteğe bağlıdır, fazladan anahtarlar saklanır. `url` aynı origin'deyse uygulama içinde, değilse normal gezinmeyle açılır.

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

## Endpoint'ler

Tüm rotalar `/notifications` altındadır ve `web` + `auth` + `verified` katmanındadır. `check.permission` arkasında değildir. Yanıtlar standart `ApiResponse` zarfını kullanır; aşağıdaki şekiller `data` kısmıdır.

| Method | Path                           | Rota adı                         | `data`                                                                                     |
| ------ | ------------------------------ | -------------------------------- | ------------------------------------------------------------------------------------------ |
| GET    | `/notifications`               | `notifications.list`             | `{ items: [{ id, type, data, read_at, created_at }], unread_count, pagination: { current_page, last_page, per_page, total } }` |
| GET    | `/notifications/unread-count`  | `notifications.unread-count`     | `{ unread_count }`                                                                         |
| POST   | `/notifications/{id}/read`     | `notifications.mark-read`        | `{ unread_count }`                                                                         |
| POST   | `/notifications/read-all`      | `notifications.mark-all-read`    | `{ unread_count: 0 }`                                                                      |

- `GET /notifications`, `page` ve `per_page` alır (varsayılan 15, en fazla 50); en yeni önce gelir.
- `items[].data`, bildiriminizin döndürdüğü veridir; `read_at` ve `created_at` API biçimli tarihlerdir.
- İki POST rotası dakikada 60 istekle sınırlıdır.
- Liste rotasının adı bilerek `index` değil `list`'tir: `index`, hiç seed edilmeyen `notifications.read` permission'ını türetirdi ve production bunu reddederdi. Dört ad `CheckResourcePermission::PACKAGE_UNRESTRICTED_ROUTES` içindedir.

## Zil

`SkNotificationBell`, `AdminHeader.vue` içinde bağlıdır; açılır paneli (`SkNotificationPanel`) ilk açılışta tembel yüklenir. Durum [`useNotifications`](./composables.tr.md#usenotifications) composable'ından gelir.

- **Sessiz sayaç hatası.** Okunmamış sayısı her admin sayfasında yenilenir ve sessizce başarısız olur: 500 (tablo henüz migrate edilmemiş), doğrulanmamış kullanıcı için yönlendirme veya ağ hatası son bilinen sayıyı korur. Toast ve yeniden deneme yoktur.
- **Odakta yenileme.** Sayı her zil mount'unda okunur; pencere yeniden odak aldığında veya görünür olduğunda da, 30 saniyede en fazla bir kez olacak şekilde okunur.
- **Henüz gerçek zamanlı değil.** Polling aralığı ve push yoktur. `reverb` kurulum modülü mevcut ama bildirim push'u ona bağlı değildir: yeni bildirim bir sonraki sayfa yüklemesinde veya pencere odağında görünür.
- Bir satıra tıklamak onu okundu yapar ve `url`'sine gider; listeyi açmak hiçbir şeyi okundu yapmaz.
- Oturum açan kullanıcı değiştiğinde durum sıfırlanır.

## Rotaları Override Etmek

Vendor rotaları (`src/routes/notifications.php`) otomatik bağlanır. Değiştirmek için uygulamanızda `routes/web/notification-route.php` oluşturun: bu dosya varken kit kendi rotalarını bağlamaz ve `routes/web.php` orkestratörünüz sizinkini yükler. Dosya varsayılan olarak gönderilmez.

Dört rota adını ve sahiplik kapsamını koruyun. Override `check.permission` altında yüklenirse yukarıdaki adlar yine permission gerektirmeyen sayılır; kullanıcı kapsamını bırakan bir override bu korumayı da bırakmış olur.

## İlgili

- [composables.tr.md](./composables.tr.md): `useNotifications`
- [UPGRADE.tr.md](./UPGRADE.tr.md): özelleştirilmiş `AdminHeader.vue`'ye zil eklemek
