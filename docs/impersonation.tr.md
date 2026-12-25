# Kullanıcı Taklidi ("Kullanıcı olarak giriş yap")

Yetkili bir operatörün paneli başka bir kullanıcının gözünden görmesini ve tek tıkla kendi hesabına dönmesini sağlar. **Opt-in: varsayılan olarak kapalıdır.** Özellik kapalıyken başlatma endpoint'i, hiç yokmuş gibi `404` döner.

## Etkinleştirme

```dotenv
STARTER_KIT_IMPERSONATION_ENABLED=true
```

`config/starter-kit.php`:

```php
'impersonation' => [
    'enabled' => filter_var(env('STARTER_KIT_IMPERSONATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'roles' => ['system_admin'],
],
```

- `enabled` — ana anahtar. Yalnızca boolean-true değerler (`true`, `1`, `"true"`, `"on"`, `"yes"`) açar; yazım hatası dahil geri kalan her şey kapalı bırakır.
- `roles` — taklidi başlatabilecek rollerin **adları**. Boş dizi kimseye izin vermez.

Bu özellikten önce `config/starter-kit.php` dosyasını publish etmiş bir uygulamada `impersonation` bloğu yoktur; kit aynı varsayılanlara (kapalı, `system_admin`) döner. Değiştirmek için bloğu ekleyin.

Etkinleştirildiğinde izinli role sahip kullanıcılar Kullanıcılar tablosunun her satırında **Kullanıcı olarak giriş yap** aksiyonunu görür. Taklit sırasında her admin sayfasının üstündeki bir banner hesabı gösterir ve **Kendi hesabıma dön** butonu içerir.

## Altı güvenlik kuralı

1. **Kapalıysa 404.** Özellik kapalıyken taklidi başlatmak, olmayan bir route gibi görünür. Geri dönüş hiçbir zaman bayrağa bağlı değildir; bu yüzden özelliği oturum ortasında kapatmak operatörü başka bir hesabın içinde mahsur bırakmaz.
2. **Yalnızca yapılandırılmış roller, iç içe taklit yok.** Aktör `roles` içindeki rollerden birine sahip olmalıdır. Zaten taklit eden bir kullanıcı ikinci bir taklit başlatamaz.
3. **Hedef kuralları.** Kendinizi, bir `system_admin`'i veya pasif bir kullanıcıyı (silinmiş ya da `security.active_status_denied` içindeki bir durum) taklit edemezsiniz. Hedefin her rolü, aktörün en yüksek rolünün kesinlikle altında olmalıdır (daha büyük `sort_order`); eşit rütbeli biri reddedilir. Hedef, aktörde olmayan bir izin de taşıyamaz. `system_admin` aktörler yalnızca bu iki kontrolü atlar.
4. **Temiz bir oturum geçişi.** Oturum id'si ve CSRF token'ı yenilenir, hedef için "beni hatırla" çerezi verilmez ve operatörün yakın zamandaki parola onayı düşürülür. Dönüşte operatör geri yüklenir; operatör bu arada silinmiş, pasifleştirilmiş ya da parolası değişmişse (herhangi bir tarayıcıdan sıfırlama veya "diğer cihazlardan çıkış") tarayıcı tamamen çıkış yapar. Taklit eden oturum her istekte operatörü, `roles` içindeki bir role hâlâ sahip olup olmadığı dahil, yeniden kontrol eder. Taklit edilen hesap pasifleştirilirse operatör kendi oturumuna döner. Hedef, 3. kuralın reddettiği bir rol veya izin kazanırsa taklit bir sonraki istekte sona erer.
5. **Hassas işlemler engellenir.** Aşağıya bakın.
6. **Her şey denetlenir.** Aşağıya bakın.

## Engellenen işlemler

Taklit sırasında bu route'lar reddedilir (route adıyla eşleşir). JSON istemciler `403` alır; sayfa istekleri hata mesajıyla geri gönderilir.

| Route adı | Neyi korur |
| --- | --- |
| `user-password.update`, `user-profile-information.update` | Hedefin parolası ve kimliği |
| `two-factor.*` | Tüm iki adımlı doğrulama route'ları |
| `passkey.*` | Passkey'ler (etkinse) |
| `password.confirm*` | Parola onayı; böylece onay gerektiren hiçbir işleme hedef olarak ulaşılamaz |
| `browser-sessions.destroy` | Hedefin diğer oturumlarını sonlandırma |
| `api-tokens.store`, `api-tokens.destroy` | Kişisel erişim token'ları |
| `api-clients.store`, `api-clients.update`, `api-clients.destroy` | OAuth istemcileri |
| `passport.*` | Passport'un kendi `/oauth/*` rotaları: verilen onay, taklit bittikten sonra da geçerli kalan token üretir |
| `impersonation.start` | İç içe taklit |
| `datatable-exports.start` | Kuyruklu CSV export başlatma: siz ayrıldıktan sonra biter ve bildirim hedef kullanıcıya gider |
| `datatable-views.share` | Kayıtlı tablo görünümünü paylaşma: siz ayrıldıktan sonra da ekip görür. Aynı nedenle zaten paylaşılmış bir görünümün üzerine yazılamaz ve o görünüm silinemez |
| `social-login.redirect`, `social-login.callback`, `social-login.link`, `social-login.unlink` | Bağlı Google, GitHub ve Microsoft hesapları: bağlanan hesapla siz ayrıldıktan sonra da giriş yapılabilir. Listeyi okumak serbesttir |
| `settings.webhooks.add`, `settings.webhooks.save`, `settings.webhooks.remove`, `settings.webhooks.secret`, `settings.webhooks.test`, `settings.webhooks.deliveries.retry` | Webhook adresleri ve imza anahtarı: eklenen adres siz ayrıldıktan sonra da veri almayı sürdürür. Tabloları okumak serbesttir |
| `settings.failed-jobs.retry-all`, `settings.failed-jobs.flush`, `settings.failed-jobs.retry`, `settings.failed-jobs.remove` | Başarısız işleri yeniden deneme ve silme: ikisi de geri alınamaz. Tabloyu okumak serbesttir |
| `settings.backups.start`, `settings.backups.download`, `settings.backups.remove` | Yedekler: arşivde veritabanı ve uygulamanın anahtarları bulunur. Listeyi okumak serbesttir |
| `settings.maintenance.enable`, `settings.maintenance.disable` | Bakım modunu başlatma ve bitirme: her kullanıcıyı etkiler ve siz ayrıldıktan sonra da sürer |
| `users.update`, `users.destroy` — yalnız `{user}` taklit edilen hesabın kendisiyse | Hedefin kullanıcı yönetimi üzerinden kendi şifresi ve e-postası (başka kullanıcıları düzenlemek serbest kalır) |

Liste `PreventDuringImpersonation::BLOCKED_ROUTES` sabitidir. Bu route'lardan birini uygulamanızda **yeniden adlandırırsanız** yeni ad engellenmez: middleware listesinin bir kopyasına kendiniz ekleyin. "Parola süresi doldu" yönlendirmesi (`EnsurePasswordNotExpired`) taklit sırasında atlanır, çünkü işaret ettiği parola formu engellidir.

## Denetim kayıtları

`audit` activity log'una iki kayıt yazılır:

| Olay | Ne zaman yazılır | Causer | Subject |
| --- | --- | --- | --- |
| `impersonation.start` | Geçişten önce (yazma başarısızsa geçiş iptal olur) | Operatör | Taklit edilen kullanıcı |
| `impersonation.stop` | Dönüşte veya operatör hakkını kaybettiği ya da hedef pasifleştirildiği veya yetki kazandığı için oturum sonlandırıldığında | Operatör | Taklit edilen kullanıcı |

Properties yalnızca IP adresi ve user agent içerir. Kimlik bilgisi saklanmaz.

Taklit sırasında yazılan diğer tüm activity kayıtlarında causer taklit edilen kullanıcıdır; operatörün id'si `properties.impersonator_id` alanında yer alır. Kuyruktaki listener'ların yazdığı kayıtlar da bunu taşır.

## Route'lar

| Ad | Method ve yol | Not |
| --- | --- | --- |
| `impersonation.start` | `POST /impersonation/{user}` | `web`, `auth`, e-posta doğrulama açıkken `verified`; dakikada 10 ile sınırlı |
| `impersonation.leave` | `POST /impersonation/leave` | `verified` yoktur; doğrulanmamış bir hedef operatörü dışarıda bırakamaz |

Bu route'larda resource permission yoktur; yetkilendirme yukarıdaki kurallardır. `CheckResourcePermission` iki adı da permission gerektirmeyen olarak ele alır.

## Route'ları geçersiz kılma

Kit uygulamanıza bir route dosyası kopyalamaz. Vendor route'larını değiştirmek için `routes/web/impersonation-route.php` oluşturun; dosya varsa kit kendi route'larını mount etmek yerine onu yükler. İki route adını koruyun, `leave`'i `{user}`'dan **önce** tanımlayın (ikisi de aynı prefix altında `POST`'tur ve joker karakter aksi halde "leave"i yakalar) ve `leave`'e `verified` eklemeyin.

## Frontend

Banner (`SkImpersonationBanner`) `AdminLayout.vue` içinde mount edilir; satır aksiyonu `Admin/Users/Index.vue` içindedir. İkisi de paylaşılan Inertia prop'unu `impersonation` (`enabled`, `can_start`, `active`, `impersonator`, `started_at`) okur. Prop yalnızca arayüzü yönlendirir: her kural sunucuda yeniden kontrol edilir. Bu dosyaları özelleştirmiş bir uygulama snippet'leri elle ekler, bkz. `docs/UPGRADE.md`.
