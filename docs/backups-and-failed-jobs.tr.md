# Yedekler ve Başarısız İşler

**Ayarlar** altında iki sekme: **Yedekler** (`?tab=backups`) yedek alır, indirir ve siler; **Başarısız İşler** (`?tab=failed_jobs`) kuyrukta tamamlanamayan işleri yeniden dener veya siler. İkisini de yalnızca `system_admin` görür. Migration veya yeni bir izin gerekmez.

Her yedek başlatma, indirme ve silme ile başarısız işlerdeki her yeniden deneme ve silme aktivite kaydına yazılır. [Başka bir kullanıcı olarak giriş yapmışken](impersonation.tr.md) bu işlemlerin tamamı kapalıdır.

## Yedekler

Ekran [`spatie/laravel-backup`](https://github.com/spatie/laravel-backup) ile çalışır. Kit bu paketi zorunlu tutmaz. Paket yoksa sekme kurulum komutlarını gösterir.

### Paketi kurmak

Yeni bir uygulama:

```bash
php artisan sk:install --modules=backup
```

Zaten kurulu bir uygulama:

```bash
composer require spatie/laravel-backup
php artisan vendor:publish --tag=backup-config
```

Ardından:

1. `config/backup.php` içinde diskleri ve bildirim adresini ayarlayın.
2. Bir kuyruk worker'ı çalıştırın. `queue.default` işleri web isteğinin içinde çalıştırıyor veya saklamıyorsa (`sync`, `deferred`, `background`, `null`) **Şimdi yedek al** kapalıdır. Yedek dakikalar sürer ve orada yarıda kalır.
3. **Ayarlar > Yedekler** sekmesini açıp **Şimdi yedek al** düğmesine basın. Yedek sürerken durum 5 saniyede bir yenilenir. Aynı anda tek yedek alınır.

Worker ile web uygulaması aynı cache store'u kullanmalıdır; son çalışmanın durumu orada tutulur.

### Döküm araçları

Paket veritabanını, veritabanınızın istemci aracıyla döker. Aracı kuyruk worker'ının (ve zamanlayıcının) çalıştığı sunucuya kurun:

| Veritabanı | Program |
| --- | --- |
| MySQL | `mysqldump` |
| MariaDB (`mariadb` sürücüsü) | `mariadb-dump` |
| PostgreSQL | `pg_dump` |
| SQLite | `sqlite3` |

Program worker'ın `PATH`'inde değilse klasörünü `config/database.php` içinde bağlantıya yazın:

```php
'dump' => ['dump_binary_path' => '/usr/local/mysql/bin'],
```

### Arşivde anahtarlarınız var

Varsayılan `config/backup.php` ile bir arşiv, **`.env` dahil** bütün proje klasörünü ve veritabanı dökümünü içerir. Dosyayı ele geçiren, uygulamanın anahtarlarını da ele geçirir. Bu yüzden indirme ve silme parolanızı yeniden sorar.

Arşivleri `.env` içindeki bir parolayla şifreleyin:

```dotenv
BACKUP_ARCHIVE_PASSWORD=uzun-ve-rastgele-bir-deger
```

`config/backup.php` bunu `'password' => env('BACKUP_ARCHIVE_PASSWORD')` olarak okur. Yayımladığınız yapılandırma dosyasında bu satır eksikse `backup` altına ekleyin.

Parolayı ekledikten veya değiştirdikten sonra uygulamayı, worker'ı ya da zamanlayıcıyı çalıştıran sunucularda varsa yapılandırma önbelleğini `php artisan config:cache` ile yenileyin. Ardından yedekleme kuyruğunu işleyen worker'ı yeniden başlatın. `queue:work` için `php artisan queue:restart`, Horizon için `php artisan horizon:terminate` çalıştırın. Süreci elle başlattıysanız kapandıktan sonra tekrar başlatın. Yedek almadan önce worker'ın yeni yapılandırmayla çalışmasını bekleyin.

Parolayı sunucunun dışında saklayın. Şifreli arşivi açıp içindeki `.env` dosyasını kurtarmak için bu parola gerekir. Şifreleme devreye girmeden önce alınan arşivler şifresiz kalır. Zip aracınız şifreli arşivi açamıyorsa 7-Zip kullanın.

### Diskler

`backup.backup.destination.disks` arşivlerin gideceği yerleri listeler. Varsayılan `local` diskidir; standart bir Laravel uygulaması bu diski dışarıya kapalı tutar.

- `public` diskini veya herkesin okuyabildiği başka bir yeri asla kullanmayın.
- Aynı sunucudaki yedek, sunucuyla birlikte kaybolur. `config/filesystems.php` içinden, private bir bucket kullanan uzak bir disk (örneğin `s3`) ekleyin.
- Birden fazla web sunucunuz varsa veya worker başka bir sunucudaysa hepsinin erişebildiği bir disk kullanın.

Liste, disklerin `{backup.name}` klasöründeki `.zip` dosyalarını, bütün diskler toplamında en yeni 200 tanesi olacak şekilde gösterir. `backup.backup.name` varsayılan olarak `APP_NAME`'i izler; eski adla alınan arşivler artık listelenmez. Okunamayan disk için uyarı gösterilir, diğer diskler yine listelenir. İndirme uygulamanın üzerinden akar; geçici depolama adresi kullanılmaz. Bir arşiv, dosyaya son yazılmasından bir dakika sonra indirilebilir; böylece hâlâ kopyalanan bir yedek (örneğin zamanlanmış olan) yarım inmez. `s3` diski için `config/filesystems.php` içinde `'stream_reads' => true` yapın; yoksa sunucu indirme başlamadan önce arşivin tamamını çeker.

Panel eski yedekleri kendiliğinden silmez. Bunu paketin `backup:clean` komutu yapar.

### Zamanlama

Zamanlama ekranı yoktur. Komutu `routes/console.php` dosyasına ekleyin:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('backup:run --isolated')->daily();
Schedule::command('backup:clean')->daily();
```

`--isolated`'ı koruyun: böylece zamanlanmış yedek ile panelden başlatılan yedek aynı kilidi paylaşır ve aynı anda çalışmaz. Kilidi dolu bulan panel yedeği başarısız olarak gösterilir. Yarıda kesilen bir yedekten sonra kilidin açılması bir saati bulabilir. Kilit en çok bir saat sürer; yedekleriniz daha uzun sürüyorsa zamanlanmış saate yakın panelden yedek başlatmayın.

`sk:doctor --only=backup-status` en yeni arşivin yaşını raporlar.

### Bildirimler

Paket, yedek ister panelden ister zamanlayıcıdan başlasın, sonrasında e-posta gönderir. Alıcıyı `config/backup.php` içinde ayarlayın; yayımlanan varsayılan değer örnek bir adrestir:

```php
'notifications' => [
    'mail' => [
        'to' => 'ops@alan-adiniz.com',
    ],
],
```

Dosyadaki anahtarı düzenleyin; diğer `notifications` ayarlarını silmeyin.

### Yapılandırma

| Anahtar | Env | Varsayılan | Anlamı |
| --- | --- | --- | --- |
| `starter-kit.backups.timeout` | `STARTER_KIT_BACKUP_TIMEOUT` | `3600` | Panelden başlatılan yedeğin sürebileceği saniye. Bu süreden sonra hâlâ açık olan çalışma başarısız gösterilir |
| `starter-kit.backups.queue` | `STARTER_KIT_BACKUP_QUEUE` | `null` | Yedek işinin gönderildiği kuyruk. `null`, bağlantının varsayılan kuyruğudur |

Diskler, kaynaklar, arşiv parolası ve bildirimler paketin `config/backup.php` içindeki kendi ayarlarıdır.

### Ayrı bir kuyruk

Yedek alan worker, yedek bitene kadar başka iş çalıştırmaz. Diğer işlerin beklememesi için yedeklere ayrı bir kuyruk ve worker verin:

```dotenv
STARTER_KIT_BACKUP_QUEUE=backups
```

```bash
php artisan queue:work --queue=backups
```

Bu worker çalışmazsa yedek "Kuyrukta bekliyor" durumunda kalır.

Başlamış bir yedeği kuyruk, bağlantının `retry_after` değeri ne olursa olsun yeniden çalıştırmaz: aynı işin ikinci teslimatı hiçbir şey yapmadan biter. Worker yedek sırasında öldürülürse sekme yedeği `starter-kit.backups.timeout` dolana kadar sürüyor, sonra başarısız gösterir; iş **Başarısız İşler** sekmesinde görünmeyebilir. O zaman yeni bir yedek başlatın.

### Geri yükleme

Geri yükleme düğmesi yoktur. Elle geri yükleyin:

1. Arşivi indirip açın (ayarladıysanız `BACKUP_ARCHIVE_PASSWORD` ile).
2. `db-dumps` klasöründeki dökümü veritabanınızın istemcisiyle (`mysql`, `mariadb`, `psql` veya `sqlite3`) içe aktarın.
3. İhtiyacınız olan dosyaları geri kopyalayın. Arşivdeki `.env`'in `APP_KEY` ve `DATA_ENCRYPTION_KEY` değerlerini koruyun; yoksa veritabanındaki şifreli değerler okunamaz.

İhtiyaç duymadan önce bir geri yükleme deneyin.

### Uç noktaları kapatmak

Boş bir `routes/web/backup-route.php` dosyası, kitin yedek route'larını kaydetmesini engeller. Sekme görünür kalır ama hiçbir işlem yapamaz.

## Başarısız İşler

Sekme başarısız işleri adı, bağlantısı, kuyruğu, tarihi ve hatasıyla listeler. Kuyruğa göre filtreleyebilir, hata metninin tamamını açabilir, tek bir işi veya hepsini yeniden deneyebilir ya da silebilirsiniz. Saklanan payload hiçbir zaman gösterilmez; hata metnindeki kişisel veriler maskelenir.

### Desteklenen sürücüler

Ekran `queue.failed.table` ile adı verilen tabloyu (`queue.failed.database` bağlantısında) okur. `queue.failed.driver`, `database-uuids` (Laravel varsayılanı) veya `database` olmalıdır. `dynamodb`, `file` veya `null` ile ya da tablo yokken sekme neden gösteremediğini yazar.

Bu koşul hataların **saklandığı** yerle ilgilidir. Redis veya SQS kuyruğundaki işler de hatalarını bu tabloya yazar.

### Yeniden denenemeyen işler

Yeniden deneme işi kaybettirecekse düğme kapalıdır:

- İşin bağlantısı `sync`, `deferred`, `background` veya `null` sürücüsünü kullanıyor. Bunlar kendilerine gönderileni saklamaz, `queue:retry` ise kaydı yine de siler.
- Bağlantı artık tanımlı değil ya da üyeleri arasında bu sürücülerden biri olan bir `failover` bağlantısı.
- Saklanan iş okunamıyor.
- İş başka bir sürücüyle saklandıktan sonra bağlantı Redis'e geçirilmiş.

Bu satırlar yalnızca silinebilir.

### Tümünü yeniden dene ve tümünü sil

İkisi de, kuyruk filtresi ne gösterirse göstersin, onay penceresinde sayılan işleri kapsar. Sayım alındıktan sonra düşen işe dokunulmaz.

- **Tümünü yeniden dene** en eskiden başlayarak en çok 500 iş alır; kaç işin atlandığını ve kaç işin kaldığını bildirir. Kalanlar için yeniden basın. Kuyruğa konamayan ilk işte durur ve nedenini gösterir.
- **Tümünü sil** geri alınamaz.

Yeniden denenen iş, kaydı silinmeden önce kuyruğa girer. Süreç arada ölürse iş iki kez çalışabilir; işlerinizi tekrarlanmaya dayanıklı yazın.

### Kendi ekranı olan işler

Webhook teslimatları ve depolama taşıma gibi bazı kit işleri kendi durumunu tutar. Bunları buradan yeniden denemek hiçbir şey yapmadan bitebilir. Kendi ekranlarını kullanın: [Ayarlar > Webhook'lar](webhooks.tr.md) ve [depolama taşıma](storage-migration.tr.md). Yedeği Yedekler sekmesinden yeniden başlatın.

### Horizon

Laravel Horizon varken de sekme çalışır, çünkü Laravel başarısız işleri bu tabloya da yazar. Horizon panelinin yerini almaz: iş hacmi, worker'lar ve Horizon'un kendi başarısız iş listesi orada kalır.

### Sağlık kontrolü

`php artisan sk:doctor --only=failed-jobs`, son 24 saatte bir iş başarısız olduysa uyarır.

### Uç noktaları kapatmak

Boş bir `routes/web/failed-job-route.php` dosyası, kitin başarısız iş route'larını kaydetmesini engeller. Sekme görünür kalır ama hiçbir işlem yapamaz.
