# Depolama Taşıma

Kurulu bir uygulamanın Media Library dosyalarını tek dosya kaybetmeden bir depolama sağlayıcısından diğerine taşır. `media_disk` değerini değiştirdiğinizde **mevcut** dosyaların da gelmesini istiyorsanız ya da eski sağlayıcıdaki hesabı kapatmadan önce kullanın.

Settings > Storage içinde `media_disk` değiştirmek yalnız yeni yüklemeleri etkiler. Mevcut dosyalar siz taşıyana kadar olduğu yerde kalır.

## Desteklenen diskler

`local`, `do` (DigitalOcean Spaces), `hetzner`, `r2` (Cloudflare R2), `s3`. Her yön çalışır: `hetzner` den `do` ya, `local` den `r2` ye, `do` dan `s3` e vb. Ayarlar ekranı yalnız bu beş diski listeler; CLI, `config('filesystems.disks')` içindeki her diski kabul eder.

## Neler taşınır

- Çöp kutusundakiler dahil her `media` satırı.
- Tüm collection'lar (files, avatar, editör yüklemeleri, ...).
- Her satırın üretilmiş conversion ve responsive image dosyaları.

## Neler taşınmaz

- Media Library dışındaki public disk dosyaları (logo, favicon gibi).
- Yedekler (`backup.destination.disks`) ve export'lar.
- Kullanıcı içeriğine (zengin metin vb.) gömülmüş mutlak URL'ler. Bunlar eski host'u göstermeye devam eder; yeniden yazmak size aittir.

## Garanti

- Her kopya kaynakla karşılaştırılır. Yerleşik kopyalama hedefi baştan sona geri okuyup SHA-256 karşılaştırır. rclone ile hedef, gelen her yüklemeyi MD5 ile denetler; ardından iki bucket'ın nesne için tuttuğu boyut ve MD5 karşılaştırılır. Hedefte zaten duran bir nesne yalnız MD5'i eşleşirse kabul edilir. Bazı nesnelerin bucket'ta MD5'i yoktur (genelde parçalar hâlinde yüklenmiş büyük dosyalar); bunların yeni kopyası boyutla ve rclone'un yükleme denetimiyle doğrulanır. `sk:storage-purge-source` bir şey silmeden önce iki kopyayı yine baştan sona karşılaştırır. Orijinalin boyutu ayrıca `media.size` ile karşılaştırılır.
- Satırın `disk` / `conversions_disk` değeri yalnız **tüm** nesneleri doğrulandıktan sonra çevrilir. Tek bir sorunda o satır kaynakta kalır, çalışma devam eder.
- Kaynak, bir taşıma çalışmasında **asla** silinmez. Silme ayrı ve açık bir CLI adımıdır (aşağıya bakın).

## Gereksinimler

- **İzin (yalnız arayüz).** Settings > Storage içindeki taşıma kartını `settings.update` izni olan kullanıcılar görür.
- **Kuyruk (yalnız arayüz).** Ayarlar ekranı taşımayı kuyruğa atılan bir iş olarak çalıştırır; varsayılan kuyruk bağlantısı `sync` olmamalıdır, aksi halde ekran başlatmayı reddeder. Bir worker çalıştırın. CLI kuyruk gerektirmez.
- **Geçici disk alanı (yerleşik kopyalama).** Nesneler kopyalama ve doğrulama sırasında geçici bir dosya üzerinden akar; en büyük dosyanız kadar boş alan bırakın.
- **Hedef kimlik bilgileri.** Önce hedefi Settings > Storage içinde yapılandırın. Eksik bucket/anahtar ya da başarısız yazma sınaması, hiçbir şey kopyalanmadan çalışmayı durdurur.
- **Private'tan public'e taşıma reddedilir.** Kaynak disk public değilse ve hedef disk public ise çalışma başlamadan reddedilir: taşımak private dosyaları herkese açardı.
- **Kuyruk `retry_after` 300'ün üzerinde olmalı.** Bir taşıma işi 300 saniyeye kadar sürebilir. Kuyruk bağlantısının `retry_after` değeri (Amazon SQS'te kuyruğun visibility timeout değeri) bunun üzerinde olmalı; aksi halde uzun bir parça ikinci bir worker'a verilir ve çalışma `failed` işaretlenir (yeniden çalıştırmak kaldığı yerden devam ettirir).
- **Uzun süre çalışan worker'ları yeniden başlatın.** Taşımayı başlatmak `media_disk` ayarını hedefe çeker. Zaten çalışan kuyruk worker'ları `php artisan queue:restart` çalıştırılana kadar eski değeri kullanır; bu sürede yükledikleri dosyalar `remaining_on_source` içinde görünür. Çalışma başladığı anda disklerinin nereyi gösterdiğini de kaydeder: bir diskin bucket, endpoint, bölge, erişim anahtarı ya da public/private görünürlüğü sonradan farklıysa (bir worker hâlâ eski değerleri tutuyorsa) çalışma eski konuma kopyalamak yerine `failed` işaretlenir. Worker'ları yeniden başlatıp taşımayı tekrar başlatın. Bir çalışma aktifken Settings > Storage, çalışmanın kullandığı bir diskin bucket, endpoint, bölge ya da erişim anahtarını değiştirmeyi reddeder.
- Aynı anda tek çalışma aktiftir. Aynı çifti yeniden başlatmak aktif çalışmayı sürdürür; farklı bir çift, aktif olan bitene kadar reddedilir. Aynı çalışmayı süren CLI ve kuyruk worker'ı satır satır sırayla çalışır; ortasında kesilen (Ctrl-C) CLI, bir sonraki devamı 10 dakikaya kadar bekletebilir.

## rclone ile kopyalama

Sunucuda [rclone](https://rclone.org/install/) kuruluysa hem Ayarlar ekranı hem CLI onu kendiliğinden kullanır ve birden çok dosyayı paralel kopyalar. Ayar gerekmez: disklerin kendi kimlik bilgileri yalnız kopyalama süresince rclone'a verilir, sunucudaki `rclone.conf` okunmaz. Taşıma kartı rclone'un bulunup bulunmadığını gösterir.

- rclone, **hedef bir bucket olduğunda** kullanılır; kaynak bir bucket ya da `local` olabilir. `local` hedef ve özel `options` tanımlı bucket diskleri yerleşik kopyalamayı kullanır.
- rclone'u **kuyruk worker'ının** çalıştığı makineye kurun. Kart, web sunucusunun gördüğünü bildirir.
- rclone hedefteki bir nesnenin üzerine asla yazmaz ve satır yalnız rclone'un birebir aynı olduğunu kanıtladığı dosyalar için çevrilir. Kopyalayamadığı ya da kanıtlayamadığı her dosyayı aynı çalışmada yerleşik motor kopyalar; rclone'un kendisi hata verdiyse log'a uyarı yazılır.
- Her dosya kaynaktan bir kez indirilir, kopya yeniden indirilmez.
- Panelden başlatılan taşımada 4 dakikada bitmeyen bir grup (çok büyük dosya, yavaş bağlantı) çalışmayı `failed` olarak bitirir. Biten kopyalar durur; yeniden başlatın ya da süre sınırı olmayan CLI'ı kullanın.
- `STARTER_KIT_RCLONE_BINARY` başka bir binary yolu verir; `false` rclone'u kapatır. Güncel bir rclone sürümü kullanın (1.75 ile test edildi).

## Runbook

1. Settings > Storage içinde hedef kimlik bilgilerini yapılandırın.
2. Taşıyın: arayüzden (Settings > Storage) ya da CLI ile:

   ```bash
   php artisan sk:storage-migrate --from=hetzner --to=do
   ```

3. Raporda `remaining_on_source = 0` görene kadar yeniden çalıştırın. Yeniden çalıştırma kaldığı yerden devam eder, yalnız kaynakta kalan satırlara dokunur.
4. Hedefi doğrulayın:

   ```bash
   php artisan sk:storage-migrate --verify=do
   ```

5. Kaynağı birkaç gün saklayın. Uygulamada eksik dosya olup olmadığını izleyin.
6. Önce temizliği önizleyin, sonra çalıştırın:

   ```bash
   php artisan sk:storage-purge-source --source=hetzner --target=do --dry-run
   php artisan sk:storage-purge-source --source=hetzner --target=do
   ```

Temizlik yalnız CLI'dadır ve tek yıkıcı adımdır. Kaynağa işaret eden herhangi bir media satırı (çöp kutusu dahil) varken ya da son taşımadan daha yeni, tamamlanmış bir hedef `--verify` sonucu yokken çalışmayı reddeder. Bu çalışmalardan sonra iki diskten birinin konumu, erişim anahtarı ya da public/private görünürlüğü değiştiyse ya da çalışmalar 13.11.0 öncesinde yapıldıysa da reddeder; taşımayı ve `--verify`'ı yeniden çalıştırın. Nesneleri tek tek ve yalnız hedefte aynı anahtar aynı boyut ve aynı SHA-256 ile duruyorsa siler (iki kopya da `--dry-run` dahil baştan sona okunur); bir bucket'ı ya da klasörü asla toptan boşaltmaz. Her silme çalışma kilidini kendisi alır ve temizlik başladığından beri yeni bir taşıma çalışması oluşturulmadığını yeniden denetler; oluşturulduysa silmeyi hemen durdurur. `--force` ile de her zaman onay ister, bu yüzden gözetimsiz çalışmaz. `--dry-run` kaynağa bir sınama dosyası yazıp siler, bu yüzden orada yazma izni gerekir. Bayraklar için [Artisan Komutları](./artisan-commands.tr.md#skstorage-migrate) sayfasına bakın.

### Geri alma

Kaynak hâlâ duruyorsa diğer yönde geri taşıyın:

```bash
php artisan sk:storage-migrate --from=do --to=hetzner
```

Kaynak temizlendikten sonra dönülecek bir yer kalmaz; yedekten geri yükleyin.

## Durum anlamları

| Durum | Anlamı | Çözüm |
| --- | --- | --- |
| `migrated` | Tüm nesneler kopyalandı, doğrulandı, satır çevrildi. | Yok. |
| `skipped` | Satır zaten hedefte, yapılacak bir şey yok. | Yok. |
| `missing_source` | Satırın ihtiyaç duyduğu bir nesne kaynakta yok. | `php artisan media-library:regenerate --ids=<id>` ile yeniden üretin (conversion'lar), sonra yeniden çalıştırın. Kaybolmuş bir orijinal yedekten geri yüklenmelidir. |
| `mismatch` | Geri okunan hash ya da boyut kaynaktan farklı, ya da hedef anahtarda başka bir media satırının farklı bir dosyası duruyor (`files` dışındaki collection'lar sahip başına tek klasör paylaşır; `docs.a` ile `docs/a` ya da kısa adı aynı model sınıfları da aynı klasörü paylaşır). | Yeniden çalıştırın. Anahtar başka bir satıra aitse önce iki dosyadan birinin adını değiştirin. |
| `changed_concurrently` | Satır kopyalanırken değişti. | Yeniden çalıştırın. |
| `failed` | Bu satırda G/Ç ya da sağlayıcı hatası; var olup okunamayan bir hedef anahtar da buna dahildir (asla üzerine yazılmaz). | Nedeni (kimlik bilgisi, ağ, kota) düzeltin, sonra yeniden çalıştırın. |
| `verified` | `--verify`, satırın her nesnesini diskte buldu ve orijinalin boyutu `media.size` ile eşleşiyor. | Yok. |

Çalışma durumları: `pending`, `running`, `completed`, `completed_with_errors`, `failed`. CLI yalnız `completed` için `0` ile çıkar.

## İlgili

- [Artisan Komutları](./artisan-commands.tr.md)
- [Dosya Yöneticisi](./file-manager.tr.md)
- [Ayarlar](./settings.tr.md)
