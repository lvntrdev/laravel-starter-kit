# Webhook'lar

Uygulamanızda bir şey olduğunda (yeni kullanıcı, ödenen sipariş gibi) kit, seçtiğiniz adreslere imzalı bir `POST` isteği gönderir. Başarısız olan istek sonra yeniden denenir. Biçim [Standard Webhooks](https://github.com/standard-webhooks/standard-webhooks) ile uyumludur.

## Açmak

1. `php artisan migrate` çalıştırın. `sk_webhook_endpoints` ve `sk_webhook_deliveries` tablolarını oluşturur.
2. Bir [kuyruk worker'ı](#kuyruk-workerı) çalıştırın.
3. `system_admin` olarak giriş yapıp **Ayarlar > Webhook'lar** sekmesini açın (`?tab=webhooks`).
4. Bir adres ekleyin: ad, `https://` adresi ve alacağı olaylar.
5. İmza anahtarını kopyalayın. `whsec_` ile başlar ve yalnızca bir kez gösterilir. Alıcıya verin.
6. **Test gönder** düğmesini kullanın. Adres abone olsun olmasın, boş `data` nesnesiyle bir `webhook.test` olayı gönderir.

Bir adres eklemeden hiçbir şey gönderilmez.

**Yeni anahtar** anahtarı değiştirir. Eskisi hemen geçersiz olur; bu, bekleyen teslimatlar için de geçerlidir. Devre dışı bir adres hiçbir şey almaz ve bekleyen teslimatları başarısız olur. Bir adresi silmek teslimat geçmişini de siler.

## Hazır olaylar

| Olay | Ne zaman gönderilir | `data` |
| --- | --- | --- |
| `user.created` | Kit bir kullanıcı oluşturduğunda veya Laravel'in `Registered` olayı tetiklendiğinde | `id`, `first_name`, `last_name`, `email`, `status`, `roles` |
| `user.updated` | Kullanıcının adı, e-postası, durumu veya rolleri değiştiğinde | aynı alanlar ve `changed` |
| `user.deleted` | Bir kullanıcı silindiğinde | `user.created` ile aynı alanlar |
| `role.created` | Roller ekranında rol oluşturulduğunda | `id`, `name`, `display_name`, `permissions` |
| `role.updated` | Roller ekranında rol değiştirildiğinde | aynı alanlar ve `changed` |
| `role.deleted` | Bir rol silindiğinde | `id`, `name`, `display_name` |

Bu olaylar **kişisel veri** gönderir: kullanıcılarınızın adı, soyadı ve e-postası, bir kullanıcı olayına abone olan her adrese gider. Parolalar, iki faktör verileri ve token'lar hiçbir zaman gönderilmez.

Bilmeniz gerekenler:

- Kullanıcı `id` değeri UUID metnidir. Rol `id` değeri tam sayıdır.
- `changed` neyin değiştiğini listeler. Rol değişikliği burada `roles` olarak görünür.
- Yalnızca rol değişikliği, kitin kullanıcı ekranlarından yapıldığında bildirilir. Kendi kodunuzda `assignRole()` çağırmak hiçbir şey göndermez.
- Query builder ile yapılan toplu güncelleme ve silmeler model olayı tetiklemez, dolayısıyla hiçbir şey göndermez.
- Kodunuzun `Registered` veya kitin `UserCreated` olayı olmadan oluşturduğu kullanıcılar hiçbir şey göndermez.
- Bir kullanıcıyı silmek `user.deleted` olayını bir kez gönderir. Zaten çöpte olan bir kullanıcıyı kalıcı silmek hiçbir şey göndermez. Çöpte olmayan bir kullanıcıyı kalıcı silmek olayı `roles: []` ile gönderir.
- `display_name` her dil için bir metin tutar, örneğin `{"en": "Author"}`.

## Kendi olaylarınız

Olayı bir service provider'ın `boot()` metodunda kaydedin:

```php
use App\Events\OrderPaid;
use Lvntr\StarterKit\Facades\WebhookEvents;

public function boot(): void
{
    WebhookEvents::register(
        'order.paid',
        OrderPaid::class,
        fn (OrderPaid $event) => [
            'id' => $event->order->id,
            'total' => $event->order->total,
        ],
        'Order paid',
    );
}
```

Parametreler:

- **Anahtar.** `type` olarak gönderilir ve her adreste saklanır, bu yüzden değiştirmeyin. Küçük harf, rakam ve alt çizgiden oluşan, noktayla birleşen parçalar; en fazla 100 karakter.
- **Olay.** Bir olay sınıfı, `eloquent.deleted: App\Models\Order` gibi metin bir olay veya bunların listesi.
- **İçerik.** Bir listener'ın alacağı değerleri alan bir closure. `data` dizisini, olayı atlamak için `null` veya diziyi veritabanı işlemi (transaction) onaylandıktan sonra kuran ikinci bir closure döndürür.
- **Etiket** (isteğe bağlı). Düz metin veya çeviri anahtarı; adres formunda görünür.

Yalnızca adını yazdığınız alanları gönderin. `$model->toArray()` döndürmeyin.

Bir anahtarı yeniden kaydetmek eskisinin yerine geçer; hazır anahtarlar için de böyledir. Teslimat ancak veritabanı işlemi onaylandıktan sonra kaydedilir, yani geri alınan bir işlem hiçbir şey göndermez. İçerik closure'ındaki bir hata log'unuza raporlanır ve olayı tetikleyen isteği bozmaz.

## İstek

```http
POST /your/address HTTP/1.1
Content-Type: application/json
webhook-id: <teslimat uuid'si>
webhook-timestamp: <bu denemenin unix saniyesi>
webhook-signature: v1,<base64 imza>

{"type":"order.paid","timestamp":"2026-12-23T10:15:00Z","data":{"id":42,"total":"99.90"}}
```

- `webhook-id` bir teslimatın tüm denemelerinde aynı kalır.
- `webhook-timestamp` bu denemenin zamanıdır. İmzaya dahildir.
- Gövdedeki `timestamp` olayın zamanıdır.

15 saniye içinde herhangi bir 2xx durum koduyla yanıt verin. Uzun işleri yanıttan sonra yapın, örneğin kendi kuyruğunuzda.

## İmzayı doğrulamak

İmza, `v1,` ve ardından `{webhook-id}.{webhook-timestamp}.{gövde}` üzerinden alınan HMAC-SHA256'nın base64 halidir. Anahtar, secret'ın `whsec_` sonrasındaki kısmının base64 çözülmüş halidir.

- Ham istek gövdesini kullanın. Ayrıştırılıp yeniden kodlanan gövde eşleşmez.
- Sabit sürede karşılaştırın.
- Saatinizden 5 dakikadan fazla uzak bir zaman damgasını reddedin.
- Başlıkta boşlukla ayrılmış birden fazla imza olabilir. Birinin eşleşmesi yeterlidir.

Bunun yerine resmi Standard Webhooks kütüphanelerini de kullanabilirsiniz: PHP için `standard-webhooks/standard-webhooks` (Composer), Node için `standardwebhooks` (npm). Anahtarın tamamını verin.

### PHP

```php
function verifyWebhook(string $secret, string $id, string $timestamp, string $signatures, string $body): bool
{
    if ($id === '' || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
        return false;
    }

    $key = base64_decode(substr($secret, strlen('whsec_')), true);

    if ($key === false || $key === '') {
        return false;
    }

    $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));

    foreach (explode(' ', $signatures) as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }

    return false;
}
```

Laravel ile yazılmış bir alıcıda `routes/api.php` içindeki bir rotadan çağırın:

```php
$valid = verifyWebhook(
    (string) config('services.shop.webhook_secret'),
    (string) $request->header('webhook-id'),
    (string) $request->header('webhook-timestamp'),
    (string) $request->header('webhook-signature'),
    $request->getContent(),
);
```

### Node

```js
const { createHmac, timingSafeEqual } = require('node:crypto');

function verifyWebhook(secret, headers, rawBody) {
    const id = headers['webhook-id'];
    const timestamp = headers['webhook-timestamp'];
    const signatures = headers['webhook-signature'];

    if (!id || !/^\d+$/.test(timestamp ?? '') || !signatures) return false;
    if (Math.abs(Date.now() / 1000 - Number(timestamp)) > 300) return false;

    const key = Buffer.from(secret.slice('whsec_'.length), 'base64');
    if (key.length === 0) return false;

    const digest = createHmac('sha256', key).update(`${id}.${timestamp}.`).update(rawBody).digest('base64');
    const expected = Buffer.from(`v1,${digest}`);

    return signatures.split(' ').some((signature) => {
        const given = Buffer.from(signature);
        return given.length === expected.length && timingSafeEqual(given, expected);
    });
}
```

Express'te gövdeyi ham tutun:

```js
app.post('/webhooks', express.raw({ type: 'application/json' }), (req, res) => {
    if (!verifyWebhook(process.env.WEBHOOK_SECRET, req.headers, req.body)) return res.sendStatus(401);

    const event = JSON.parse(req.body);
    res.sendStatus(204);
});
```

## Teslimat ve yeniden deneme

Bir teslimat `pending`, `succeeded` veya `failed` durumundadır. Her 2xx yanıtı başarıdır. Diğer her şey başarısızlıktır; yönlendirme de öyle ve izlenmez. Panel durum kodunu, süreyi, hatayı ve yanıtın ilk 1000 karakterini gösterir.

### Deneme planı

Toplam 6 deneme vardır: ilki hemen, sonrakiler 1 dakika, 5 dakika, 30 dakika, 2 saat ve 6 saat sonra. Her bekleme bir önceki denemeden sayılır.

- `sync` kuyruk sürücüsünde tek deneme vardır ve istek, olayı tetikleyen isteğin içinde çalışır. Panel bunu uyarı olarak gösterir.
- SQS'te tek bir bekleme 12 saatin hemen altında sınırlanır; bu SQS'in kendi sınırıdır.
- Reddedilen bir adres (bkz. [Adres kuralları](#adres-kuralları)) hemen başarısız olur ve yeniden denenmez. Çözümlenemeyen bir host adı yeniden denenir.

**Yeniden gönder**, bitmiş bir teslimatı aynı `webhook-id` ve tam planla yeniden başlatır. Bekleyen bir teslimat yalnızca denemesi 15 dakika geciktiğinde elle gönderilebilir; bu, job'ının kaybolduğu anlamına gelir (örneğin kuyruk temizlenmiştir).

### En az bir kez, sırasız

Aynı teslimat birden fazla kez gelebilir. Gönderdikten hemen sonra ölen bir worker onu yeniden gönderir. İşlediğiniz `webhook-id` değerini saklayın ve tekrar geldiğinde atlayın. Bunu yapan bir alıcı, zaten işlediği bir teslimat için **Yeniden gönder** isteğini de yok sayar.

Teslimatlar herhangi bir sırayla gelebilir. Sıra sizin için önemliyse gövdedeki `timestamp` değerini kullanın.

## Kuyruk worker'ı

Teslimatlar kuyruğa alınan job'lardır. Bir worker çalıştırın:

```bash
php artisan queue:work
```

Bir kuyruk adı verdiyseniz onu da ekleyin: `php artisan queue:work --queue=webhooks,default`.

Kuyruk bağlantınızın `retry_after` değeri (`config/queue.php`), job zaman aşımından, yani HTTP zaman aşımı artı 15 saniyeden (varsayılan 30 saniye) uzun olmalıdır. Aksi halde bir istek iki kez gönderilebilir. Amazon SQS'te `retry_after` yoktur; orada kuyruğun AWS'deki visibility timeout değerini job zaman aşımının üstüne ayarlayın.

## Adres kuralları

Adres panelden yazıldığı için kit iç ağınızı korur:

- Yalnızca `https`.
- Özel, yerel, ayrılmış ve multicast adresler reddedilir. Denetim her istekten önce yeniden yapılır ve bağlantı denetlenen IP'ye kurulur.
- Kullanıcı adı veya parola içeren adres reddedilir.
- Yönlendirmeler izlenmez, ortamdaki proxy ayarları kullanılmaz.
- Uluslararası host adlarını `xn--` biçiminde yazın.

İç sisteminize göndermeniz gerekiyorsa `allow_private_hosts` ayarını açın. Adres denetimini kapatır ve `http`'ye de izin verir. O zaman adres düzenleyebilen herkes iç ağınıza ulaşabilir.

## Ayarlar

Bu anahtarlar `config/starter-kit.php` içinde `webhooks` altındadır:

| Anahtar | Env değişkeni | Varsayılan | Anlamı |
| --- | --- | --- | --- |
| `backoff` | `STARTER_KIT_WEBHOOK_BACKOFF` | `60,300,1800,7200,21600` | Her yeniden denemeden önceki saniye. Girdi sayısı yeniden deneme sayısıdır. Boşsa yeniden deneme yoktur. |
| `timeout` | `STARTER_KIT_WEBHOOK_TIMEOUT` | `15` | Adresin yanıt vermesi için saniye |
| `retention_days` | `STARTER_KIT_WEBHOOK_RETENTION_DAYS` | `30` | `webhooks:purge` komutunun bir teslimatı sildiği yaş, en az 1 |
| `queue` | `STARTER_KIT_WEBHOOK_QUEUE` | `null` | Teslimatların kuyruğu. `null` varsayılan kuyruktur. |
| `allow_private_hosts` | `STARTER_KIT_WEBHOOK_ALLOW_PRIVATE_HOSTS` | `false` | Özel adreslere ve `http`'ye izin ver |

## Saklanan veri ve erişim

- Teslimatlar istek gövdesini ve yanıtın başını saklar, yani kişisel veri tutar. 30 gün sonra [`webhooks:purge`](artisan-commands.tr.md#webhookspurge) komutuyla silinir; komut her gün çalışır, `routes/console.php` dosyanızda satırı olmasa da. Scheduler'ınızın çalışıyor olması gerekir.
- İmza anahtarları [veri şifreleme anahtarınızla](encryption.tr.md) şifrelenmiş olarak saklanır.
- Webhook'ları yalnızca `system_admin` görür ve yönetir, çünkü adres ekleyen kişi veriyi uygulamanın dışına gönderebilir. Ayrı bir izin yoktur.
- Panelde yapılan değişiklikler denetim log'una adres adı, olayları ve URL'nin yalnızca host'a kadarlık kısmıyla yazılır.
