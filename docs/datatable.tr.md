# Datatable

Starter kit, tekrar kullanılabilir bir datatable yapısını iki parçalı sunar:

- frontend `SkDatatable` bileşeni
- backend `DatatableQueryBuilder`

## İmportlar

```ts
import { DB } from '@lvntr/components/DatatableBuilder/core';
import SkDatatable from '@lvntr/components/DatatableBuilder/SkDatatable.vue';
```

## Frontend Builder

Tabloyu fluent `DB` API ile yapılandırın:

```vue
<script setup lang="ts">
    import { DB } from '@lvntr/components/DatatableBuilder/core';
    import SkDatatable from '@lvntr/components/DatatableBuilder/SkDatatable.vue';
    import users from '@/routes/users';

    interface UserRow {
        id: string;
        full_name: string;
        email: string;
        role: string;
        status: string;
        created_at: string;
    }

    const tableConfig = DB.table<UserRow>()
        .route(users.dtApi.url())
        .addColumns(
            DB.column<UserRow>().label('sk-common.full_name').key('full_name'),
            DB.column<UserRow>().key('email'),
            DB.column<UserRow>().label('sk-common.role').key('role'),
            DB.column<UserRow>().key('status').tag('definition').tagKey('userStatus').tagOutlined(),
        )
        .addFilters(DB.filter().key('status').definitionOptions('userStatus'))
        .addActions(
            DB.action<UserRow>()
                .icon('pi pi-pencil')
                .severity('warn')
                .label('sk-button.edit')
                .handle((row) => console.log(row.id)),
        )
        .build();
</script>

<template>
    <SkDatatable :config="tableConfig" refresh-key="users-table" />
</template>
```

Temel yetenekler:

- sunucu taraflı sayfalama, arama, sıralama ve filtreleme
- inline veya panel filtreleri
- satır aksiyonları ve menü aksiyonları
- definition tabanlı tag kullanımı
- sticky kolon desteği

## Table Builder API

- `route(url)` — string, Wayfinder sonucu ya da `{ url }` döndüren callback kabul eder
- `sortable(enabled)`
- `pagination(enabled)`
- `searchable(enabled)`
- `isCard(enabled)`
- `cardTitle(title)`
- `cardSubtitle(subtitle)`
- `title(title)` — arama kutusunun solunda gösterilen toolbar başlığı
- `subtitle(subtitle)` — toolbar başlığının altındaki alt başlık
- `message(text | config, severity?)` — toolbar ile tablo başlığı arasındaki bilgi şeridi
- `columnToggle(enabled)` — sütun görünürlük/sıralama menü butonunu aç/kapat (varsayılan: `true`)
- `savedViews(enabled = true | { server: key })` — kayıtlı görünümler menüsünü gösterir (varsayılan: kapalı); `server` görünümleri hesapta saklar — bkz. [Kayıtlı Görünümler](#kayıtlı-görünümler)
- `exportable(url | null, { queue? })` — toolbar CSV dışa aktarma butonu (varsayılan: kapalı) — bkz. [Dışa Aktarma (CSV)](#dışa-aktarma-csv)
- `importable(key | null)` — toolbar CSV içe aktarma butonu (varsayılan: kapalı) — aşağıdaki İçe Aktarma (CSV) bölümüne bakın
- `syncUrl(enabled = true)`: sayfa, arama, sıralama ve filtreleri sayfa URL'sinde tutar (varsayılan: `true`); bkz. [İki tablo ve template ref](#aynı-sayfada-iki-tablo-ve-template-ref)
- `perPage(count)`
- `idColumn(config | false)`
- `addColumns(...columns)`
- `addFilters(...filters)`
- `addActions(...actions)`
- `addMenuActions(...menuActions)`
- `menuButton(config)`
- `create(config)`

### Aynı sayfada iki tablo ve template ref

Bir sayfada URL'yi yalnızca bir tablo kullanabilir. Diğer tablolara `DB.table().syncUrl(false)` verin, yoksa birbirlerinin sayfasını ve aramasını okurlar. Durumları sayfa yenilendiğinde yine korunur.

`SkDatatable` template ref üzerinden `refresh`, `pageData`, `total` ve `filters` sunar. `filters`, etkin filtre değerlerini filtre anahtarına göre tutar; birine yazmak tabloyu filtreler:

```ts
const table = ref<InstanceType<typeof SkDatatable>>();

table.value!.filters.status = 'failed';
```

## Toolbar Mesajı

Toolbar (arama/filtreler) ile tablo başlık satırı arasında gösterilen bilgi şeridi.

```ts
DB.table<UserDTO>()
    .message('users.readonly_notice', 'warn')
    // ya da tam config ile
    .message({ text: 'users.quota_hit', severity: 'danger', icon: 'pi pi-ban', closable: true })
```

Metin, diğer builder etiketleri gibi çeviriden geçer. `severity`, tag ve action'lardaki
sözlüğün aynısını kabul eder — `info` (varsayılan), `success`, `warn`, `danger`,
`secondary`, `contrast` — ve PrimeVue `Message` severity'lerine eşlenir (`danger` → `error`).

İçeriği çalışma anında değişen bir mesaj için `#message` slot'unu kullanın; config ile
verileni geçersiz kılar:

```vue
<SkDatatable :config="config">
    <template #message>
        <Message v-if="importFailed" severity="error" closable>{{ importError }}</Message>
    </template>
</SkDatatable>
```

## Column Builder

- `key(string)`
- `label(string)`
- `sortable(boolean)`
- `render((row, escape) => string)`
- `tag('definition' | 'value', tagKey?)`
- `tagKey(key)`
- `tagLabels(map)` — value modunda label haritası (ham hücre değeri → görünen etiket)
- `tagSeverityKey(key)` — tag severity'sini taşıyan satır alanı (örn. backend'de seed edilen color kolonu); ikisi de eşleşirse `colors()` kazanır
- `colors(map)`
- `icons(map)`
- `tagIconPos('left' | 'right')`
- `tagSoft(enabled = true)`
- `tagRounded(enabled = true)`
- `tagOutlined(enabled = true)`
- `sticky()`
- `hidden()` — başlangıçta gizli; kullanıcı sütun menüsünden açabilir
- `visible(boolean)` — sütun menüsündeki başlangıç görünürlüğü (varsayılan: `true`)
- `locked(enabled = true)` — her zaman görünür, sütun menüsünden gizlenemez
- `editable(config)` — değeri hücrenin içinde değiştirir, bkz. [Hücre Düzenleme](#hücre-düzenleme)

Tag gösterimi artık definition tabanlıdır. `tag('definition')`, `userStatus` gibi bir definition key'i ile eşleşen kolonlarda kullanılır. `SkDatatable`, label, severity ve icon bilgisini definitions payload'undan çözer; istersen `colors({...})`, `icons({...})`, `tagSoft()`, `tagRounded()`, `tagOutlined()` ve `tagIconPos()` ile görünümü override edebilirsin.

```ts
DB.column<UserRow>()
    .key('status')
    .tag('definition', 'userStatus')
    .colors({
        active: 'emerald',
        inactive: 'rose',
    })
    .icons({
        active: 'pi pi-check-circle',
        inactive: 'pi pi-times-circle',
    })
    .tagIconPos('right')
    .tagOutlined()
    .tagRounded();
```

Definition olmayan değerler için (rol anahtarı gibi dinamik veriler) value modunu kullan: ham hücre değeri tag etiketi olur; istersen `tagLabels()` ile etikete, `colors()` ile renge map'lenir.

```ts
DB.column<UserRow>()
    .key('role')
    .tag('value')
    .tagLabels(Object.fromEntries(roleOptions.map((o) => [o.value, o.label])))
    .tagSeverityKey('role_color') // renk config/permission-resources.php → role_colors üzerinden seed edilir
    .tagSoft();
```

Notlar:

- `tagKey()`, `userStatus` gibi definition grup anahtarını belirtir
- `colors()` ve `icons()` mevcut satır değeri ile eşleşir
- override verilmezse `SkDatatable`, `useDefinition()` üzerinden gelen severity ve icon bilgisini kullanır
- value modunda definition lookup yapılmaz — etiket `tagLabels()`'tan gelir (yoksa ham değer), severity yalnızca `colors()` ile verilir

## Hücre Düzenleme

`editable()` hücreye bir kalem butonu koyar. Buton bir metin alanı, sayı alanı veya select açar; Enter ya da onay butonu kaydeder, Escape ya da çarpı vazgeçer. Tablo `{ [sütun key]: value }` gövdesiyle `PATCH url(row)` gönderir, 422 yanıtındaki `errors[key]` mesajını alanın altında gösterir ve kayıttan sonra satırları yeniden okur.

| Seçenek | Anlamı |
| --- | --- |
| `type` | `'text'`, `'number'` veya `'select'` |
| `url(row)` | Satırın uç noktası |
| `options` | `select` seçenekleri; label'lar çeviriden geçer |
| `definitionKey` | `options` verilmeyen `select`'in tanımı; varsayılanı sütunun `tag('definition', key)` değeridir |
| `when(row)` | `false` döndürdüğü satırlarda buton çıkmaz |
| `props` | PrimeVue kontrolüne aktarılır, örneğin `{ maxFractionDigits: 2 }` |

Key'inde nokta olan sütun düzenlenebilir olamaz; id'si olmayan satırda buton çıkmaz.

### Route

Route, adından permission türetilmeyecek şekilde adlandırılır (`quick` bilinen bir aksiyon değildir) ve kendi `check.permission` tanımını taşır.

```php
// routes/web/product-route.php
use App\Http\Controllers\Admin\ProductController;
use Illuminate\Support\Facades\Route;

Route::patch('products/{product}/quick', [ProductController::class, 'quick'])
    ->middleware('check.permission:products.update')
    ->name('products.quick');
```

### Controller

Yalnız düzenlenebilir alanları doğrulayın; bir istek tek alan taşıdığı için her biri `sometimes` alsın. Kaydı yetkilendirin (burada bir `ProductPolicy` ile) ve yalnız doğrulanan alanları güncelleyin. Boş girdi `null` olarak gelir.

```php
// app/Http/Controllers/Admin/ProductController.php
public function quick(Request $request, Product $product)
{
    Gate::authorize('update', $product);

    $data = $request->validate([
        'price' => ['sometimes', 'required', 'numeric', 'min:0'],
        'status' => ['sometimes', 'required', 'in:draft,active'],
    ]);

    $product->update($data);

    ProductUpdated::dispatch($product);

    return to_api();
}
```

### Sütun

```ts
import products from '@/routes/products';

const { can } = useCan();
const canEdit = () => can('products.update');

DB.column<Product>()
    .key('price')
    .editable({
        type: 'number',
        url: (row) => products.quick.url(row.id),
        props: { maxFractionDigits: 2 },
        when: canEdit,
    });

DB.column<Product>()
    .key('status')
    .tag('definition', 'productStatus')
    .editable({ type: 'select', url: (row) => products.quick.url(row.id), when: canEdit });
```

### Akılda tutulacaklar

- `when` yalnız butonu gizler. Sunucu, izni ve satırın durumunu yeniden kontrol etmelidir.
- Kit hücre düzenlemesi için event yayınlamaz. Yukarıdaki controller gibi kendi domain event'inizi yayınlayın.
- Son kayıt kazanır: arada değeri başkasının değiştirip değiştirmediği kontrol edilmez.
- `ApiResponse` / `to_api()` kaynaklı her 2xx JSON zarfı veya 204 kaydedildi sayılır; içindeki veri yok sayılır. Redirect veya `back()` hatadır; zarfsız düz `response()->json($product)` de öyle.

## Filter Builder

- `key(string)`
- `label(string)`
- `type('select' | 'select-button' | 'date' | 'daterange')`
- `options([...])`
- `definitionOptions(key)`
- `optionsUrl(url)`
- `remoteSearch(url)`: büyük tablolar için, yazdıkça sunucuda arayan `select` filtresi ([endpoint sözleşmesi](formbuilder.tr.md#büyük-tablolarda-arama-remotesearch))
- `placeholder(string)`
- `inline()`
- `placement('inline' | 'panel')`

`inline()` filtreler doğrudan toolbar'da görünür; `panel` filtreler (varsayılan) funnel butonunun arkasındaki popover'da yer alır. Funnel butonu ve popover **yalnızca en az bir `panel` filtre varsa** görünür — tüm filtreler `inline()` ise funnel/popover tamamen gizlenir ve inline filtreler popover içinde tekrarlanmaz.

`date` filtresi `filter[{key}]` değerini `YYYY-MM-DD` olarak gönderir. `daterange` filtresi aynı biçimde `filter[{key}_from]` ve `filter[{key}_to]` gönderir. Sunucuda ikisini `->filterable([...DatatableQueryBuilder::dateRangeFilters('created_at')])` ile ekleyin; iki gün de aralığa dahildir ve kullanıcının gösterim saat dilimine göre hesaplanır.

Serbest metin arama, ayrı bir text filter type yerine tablo seviyesindeki `searchable(true)` arama kutusu ile yönetilir.

## Satır Aksiyonları

### Inline actions

Satırın içinde doğrudan görünen butonlar için `DB.action()` kullanılır.

- `icon`
- `severity`
- `size`
- `variant`
- `rounded`
- `raised`
- `text`
- `outlined`
- `label`
- `tooltip`
- `visible(fn)`
- `disabled(fn)`: aksiyonu gösterir ama çalıştırmaz
- `handle(fn)`

Butonun erişilebilir adı `label` değeridir; etiket yoksa `tooltip` kullanılır. Yalnızca ikonlu her aksiyona bir `tooltip` verin. Üç nokta butonunun adı `sk-datatable.row_actions` metnidir.

### Menu actions

Üç nokta menüsündeki aksiyonlar için `DB.menuAction()` kullanılır.

- `label`
- `icon`
- `separator`
- `visible(fn)`
- `disabled(fn)`: aksiyonu gösterir ama çalıştırmaz
- `handle(fn)`

## Toplu Aksiyonlar (Bulk Actions)

Toplu aksiyonlar, kullanıcının birden fazla satırı — sayfa değişse de — seçip tek bir backend işlemi çalıştırmasına olanak tanır. Seçim, belirli bir ID listesini ya da mevcut filtre durumuna uyan tüm satırları kapsayabilir.

### Frontend

`useDatatableSelection()` composable'ı ile bir seçim oluşturup `SkDatatable`'a `selection` prop'u ile verin — checkbox kolonu bununla render edilir. Toplu işlem butonlarını `#bulk-actions` slot'u ile sağlayın: satırlar seçiliyken `SkDatatable` ekranın alt-ortasına sabitlenmiş **yüzen koyu aksiyon barını** gösterir; seçim sayacı etiketi ve temizle (×) butonu bara gömülüdür, slot içeriği ikisinin arasında render edilir. Slot'a konan PrimeVue butonları koyu yüzeyde otomatik olarak ghost stile çevrilir (`variant="text"` kullanın; `severity="danger"` gül rengine döner).

```vue
<script setup lang="ts">
    const selection = useDatatableSelection({
        bulkUrl: users.bulk.url(),
        idKey: 'id',
        onSuccess: () => bus.refresh('users-table'),
    });
</script>

<template>
    <SkDatatable :config="tableConfig" :selection="selection" refresh-key="users-table">
        <template #bulk-actions>
            <Button
                :label="$t('sk-datatable.bulk_delete')"
                icon="pi pi-trash"
                size="small"
                severity="danger"
                variant="text"
                @click="confirmBulkDelete(totalFiltered)"
            />
        </template>
    </SkDatatable>
</template>
```

Eski desen — `#toolbar` slot'u içinde `.sk-dt-bulk-toolbar` bloğu render etmek — çalışmaya devam eder; yüzen bar yalnızca `#bulk-actions` slot'u verildiğinde görünür.

Bir aksiyon `executeBulkAction()` çağırdığında composable şu payload'u gönderir:

```json
{
    "action": "delete",
    "ids": ["uuid-1", "uuid-2"],
    "select_all_filtered": false,
    "filter_snapshot": {}
}
```

`select_all_filtered` `true` olduğunda `ids` boş gelir; `filter_snapshot` mevcut filtre durumunu taşır ve backend bu değerden filtrelenmiş kümeyi yeniden oluşturur.

Seçim, sayfa değişikliklerinde korunur. Backend yanıt verdikten sonra `onSuccess` ve `onError` Inertia router callback'leri tetiklenir.

### Request Doğrulama

`ids.*` alanı `string|min:1|max:64` kuralıyla doğrulanır. Bu kural; integer auto-increment anahtarları, UUID (36 karakter) ve ULID (26 karakter) formatlarını tipe özgü ayrı bir kural gerektirmeden karşılar. `ids` alanının kendisi yalnızca sayfa modunda zorunludur; `select_all_filtered` `true` olduğunda boş gelebilir ya da hiç gönderilmeyebilir, çünkü küme `filter_snapshot`'tan çözülür. Her iki modda da gönderilen id'ler 500 ile sınırlıdır.

### Backend

`App\Http\Contracts\BulkAction` interface'ini implemente edin:

```php
interface BulkAction
{
    public function getKey(): string;

    public function authorize(Authenticatable $user, Collection $items): Collection;

    public function handle(Collection $items): array;
}
```

- `getKey()`: tablonun gönderdiği `action` anahtarı.
- `authorize()`: yalnız kullanıcının işlem yapabileceği satırları döndürür. Kalanlar atlanmış sayılır.
- `handle()`: `['processed' => int, 'failed' => [['id' => ..., 'reason' => ...]]]` döndürür.

Silme aksiyonu için `App\Http\BulkActions\BulkDeleteAction` sınıfını genişletin. Anahtarı `delete`'tir ve `handle()` metodu her satır için bir kez `deleteItem()` çağırır; hata veren satır `failed` listesine girer, diğerleri yine silinir. **`authorize()` varsayılan olarak bütün satırlara izin verir, bu yüzden onu override edin.**

Satırları controller'ınız bulur: `ids` listesinden ya da `select_all_filtered` `true` ise `filter_snapshot`'tan. Ardından `BulkActionDispatcher` önce `authorize()`'ı, sonra veritabanı transaction'ı içinde `handle()`'ı çalıştırır.

### Select-all-filtered fail-closed sözleşmesi

Bir query sınıfı sayfalar-arası seçimi uyguladığında (ör. `UserBulkSelectionQuery`), datatable'ın kendi filtre koşullarını — gönderilen Users tablosu için bunlar `status`, `role`, `search`, `created_at_from`, `created_at_to` — `BulkFilterSnapshot::normalize()` üzerinden yeniden uygular. İstemcinin `filter_snapshot`'ında bulunan başka herhangi bir **aktif** `filter[...]` anahtarı sessizce düşürülmez; 422 (`sk-bulk.unknown_filters`) ile reddedilir, çünkü düşürmek kullanıcının gördüğü ve filtrelediği kümeden daha geniş bir küme çözer. Yalnızca `null` değer ya da boş dizi pasif sayılır — Spatie'nin `AllowedFilter`'ının kendisinin atladığı iki şekil. Boş ya da yalnızca boşluktan oluşan bir string aktif bir değerdir ve olduğu gibi (trim edilmeden) geçirilir; tablonun kendi koşuluyla uygulanır: `status` gibi bir exact filtre tablonun gösterdiği aynı boş kümeyi verir, `search` ve tarih sınırları ise tablonun yaptığı gibi onu yok sayar — böylece boş bir değer toplu kümeyi asla genişletemez; desteklenmeyen bir anahtardaki boş değer de diğer aktif değerler gibi reddedilir. Literal bir `true` / `false` string'i uygulanmadan önce boolean'a çevrilir — Spatie'nin `QueryBuilderRequest`'inin tablo için yaptığı aynı dönüşüm — böylece iki taraf da birebir aynı PHP değerini bağlar (örneğin tablonun `search` callback'i `true` alır ve "true" kelimesini değil `1`'i arar); kelime-arama koşulunun kendisi de tablonun `search` filtresi ile toplu sorguların ortak kullandığı `DatatableQueryBuilder::applySearchWords()`'tür. `ids` sayısal dönüşüm yapılmadan opak string olarak gönderilir ve doğrulanır (`string|min:1|max:64`), böylece UUID/ULID birincil anahtarlar değişmeden geçer.

Controller aksiyonu kaydeder, çalıştırır ve JSON değil Inertia flash yanıtı döner:

```php
$dispatcher = new BulkActionDispatcher;
$dispatcher->register($bulkDelete);

$result = $dispatcher->dispatch($request->user(), $request->validated('action'), $items);
// ['processed' => 12, 'skipped' => 1, 'failed' => [], 'message' => '...']

return back()->with('success', $result['message']);
```

`dispatch()` kayıtlı olmayan bir anahtarda hata fırlatır, bu yüzden önce `$dispatcher->has($key)` ile kontrol edin. Kitin controller'ı bilinmeyen anahtara `error` flash'ı ile yanıt verir. Filtrelenmiş küme 5.000 satır sınırına (`UserBulkSelectionQuery::MAX_ITEMS`) ulaştığında ayrıca bir `warning` flash'ı ekler, çünkü sonraki satırlara dokunulmaz.

### Stub Örnekleri

**BulkDeleteUserAction**, kullanıcının kendi hesabını ve policy'nin silmesine izin vermediği kullanıcıları atlar:

```php
class BulkDeleteUserAction extends BulkDeleteAction
{
    public function authorize(Authenticatable $user, Collection $items): Collection
    {
        $items->loadMissing(['roles.permissions', 'permissions']);

        return $items->filter(
            fn (User $target): bool => ! $user->is($target) && $user->can('delete', $target),
        )->values();
    }

    protected function deleteItem(Model $model): void
    {
        app(DeleteUserAction::class)->execute($model, ($id = Auth::id()) === null ? null : (string) $id);
    }
}
```

**BulkDeleteRoleAction** aynı şekilde çalışır. `roles.delete` ister; sistem rollerini, kullanıcının seviyesindeki ve üstündeki rolleri ve kullanıcıda olmayan bir izni taşıyan rolleri atlar.

## Özel Hücre Slot'ları

`SkDatatable`, kolon bazlı slot'ları `cell-{column.key}` isim kalıbı ile dışarı açar. Her slot şu verileri alır:

- `row`: satırın tüm objesi
- `value`: ilgili kolon anahtarı için çözülen değer

Slot içeriğinin dahili badge görünümü ile aynı olmasını istiyorsan PrimeVue'nun `<Tag>` bileşenini kullan (auto-import, ayrıca import gerekmez). `severity` hem 6 PrimeVue severity'sini hem de desteklenen SK palet adlarını (ör. `indigo`, `emerald`) kabul eder; soft/outlined `p-tag-soft` / `p-tag-outlined` sınıflarıyla opt-in'dir:

```vue
<template>
    <SkDatatable :config="tableConfig">
        <template #cell-status="{ row, value }">
            <Tag :value="String(value)" :severity="row.is_active ? 'success' : 'danger'" rounded class="p-tag-soft" />
        </template>
    </SkDatatable>
</template>
```

Eşleşen bir `cell-*` slot'u varsa o kolonun dahili görünümü, definition tag'leri dahil olmak üzere, bununla override edilir.

## Sütun Görünürlüğü ve Sıralama

Toolbar'da canlı `görünür/toplam` sayaçlı bir sütun menüsü butonu bulunur. Menüden kullanıcı:

- sütunları açıp kapatabilir — `locked()` sütunlar her zaman görünür kalır, işareti kaldırılamaz
- tutamaçtan sürükleyerek sütunları yeniden sıralayabilir — dahili ID ve seçim checkbox sütunları sabittir, yerinden oynamaz
- "Tümünü göster" ile her şeyi geri getirebilir

Sütun durumu (sıra + gizli küme) tablo route'u başına `localStorage` içinde tutulur, sayfa geçişlerinde kaybolmaz; arama, sıralama, sayfa ve filtreler `sessionStorage`'da kalır. Özelliğin tamamı `columnToggle(false)` ile kapatılır.

## Kayıtlı Görünümler

`savedViews()` toolbar'a bir yer imi butonu ekler. Kullanıcı mevcut arama, sıralama, sayfa boyutu, filtreler ve sütun sırası/görünürlüğüne bir ad verir ("Aktif müşteriler", "Bu ay eklenenler") ve sonra tek tıkla yeniden uygular; kayıtlı bir adın üzerine yazılabilir ya da silinebilir.

```ts
DB.table<User>().route(users.dtApi.url()).savedViews()
```

Görünümler varsayılan olarak `localStorage`'da `dt:views:<route>` anahtarıyla saklanır: hesap başına değil tarayıcı başınadır, kullanıcıyla başka cihaza taşınmaz. Bir görünümü uygulamak sayfayı 1'e döndürür ve satır seçimini temizler. Tablonun artık tanımlamadığı bir filtre ya da sütun yok sayılır; artık sıralanamayan bir sütundaki sıralama varsayılana döner.

`SkDatatable` her veri çekişinde görünür sütun anahtarlarını `columns=key1,key2` query parametresiyle gönderir. Opt-in yapmayan backend'ler bunu yok sayar; `DatatableQueryBuilder::columns()` tanımlayan backend'ler payload'ı seçime göre şekillendirir (aşağıya bakın).

### Hesapta saklanan görünümler

`savedViews({ server: key })` görünümleri kullanıcının hesabında saklar; böylece başka cihaza taşınır ve paylaşılabilir. Key'i, tabloyu açan permission ile kaydedin; kit `users` key'ini (permission `users.read`) kendisi kaydeder ve Kullanıcılar sayfası bunu kullanır. İki key yalnızca büyük/küçük harfle ayrılamaz. İki tablo için `php artisan migrate` çalıştırın.

```php
// app/Providers/AppServiceProvider.php, boot()
use Lvntr\StarterKit\Facades\DatatableViews;

DatatableViews::register('orders', 'orders.read');
```

```ts
DB.table<Order>().route(orders.dtApi.url()).savedViews({ server: 'orders' })
```

Uç noktalar `/datatable-views/{key}` altındadır. Bir kullanıcı tablo başına en fazla 50 kendi görünümünü tutar; var olan bir adla kaydetmek (büyük/küçük harf yok sayılır) o görünümü değiştirir.

### Paylaşma

Sahibi görünümü kullanıcılar butonuyla paylaşır. Paylaşmak ve zaten paylaşılmış bir görünümün üzerine yazmak `saved-views.share` permission'ı ister; paylaşımı durdurmak istemez. Paylaşılan görünümü sahibi veya bir `system_admin` silebilir. Paylaşım durdurulunca görünüm diğer kullanıcıların varsayılanı olmaktan da çıkar. Kullanıcı taklidi sırasında görünüm paylaşılamaz; paylaşılmış bir görünümün üzerine yazılamaz ve o görünüm silinemez.

**Paylaşılan görünüm, arama metnini ve filtrelerini tabloyu açabilen herkese gösterir.** Kişisel veya gizli veri arayan bir görünümü paylaşmayın.

### Varsayılanlar ve açılış sırası

Yıldız butonu, kendi ya da paylaşılan bir görünümü kullanıcının o tablodaki varsayılanı yapar. Tablo açılırken şunlardan ilk bulunanı uygulanır:

1. Sayfa URL'indeki bu tabloya ait durum (arama, sıralama, sayfa, sayfa boyutu, filtreler).
2. Sayfa yenilendiyse `sessionStorage`'daki durum.
3. Varsayılan görünüm.
4. Tablonun kendi ayarları.

Görünüm listesi yüklenemezse tablo görünümler olmadan açılır.

### Tarayıcıda kalan görünümler

Tablo hesaba geçmeden önce bu tarayıcıda kaydedilen görünümler menüde ayrı listelenir. Uygulanabilir, silinebilir veya **Hesabıma kaydet** ile taşınabilir; yerel kopya ancak sunucu kaydettikten sonra silinir.

### Sunucu kaynaklı sütun listesi

Backend sütun listesini tanımladığında response `columns` meta dizisi taşır. `SkDatatable` bu listeyi key bazında lokal config'in üzerine merge eder: mevcut sütunları, sırayı, label'ları ve varsayılan görünürlüğü sunucu listesi belirler — frontend config'inde hiç olmayan (ör. başlangıçta gizli ekstra) sütunlar dahil — render katmanını (tag, custom render, sticky) ise lokal `DB.column()` config'i sağlamaya devam eder. Sunucu listesinde olmayan client-only sütunlar listenin ardından render edilmeye devam eder.

## Toolbar Slot'ları

- `#toolbar-start` — aksiyon grubunun içinde, **create butonunun solunda** render edilir (ör. bir Dışa Aktar butonu)
- `#toolbar` — create butonundan sonra render edilir (bulk-action toolbar'ı burayı kullanır)
- `#toolbar-end` — **sağ tarafta**, satır içi filtre pill'lerinden ve filtre/kolon butonlarından sonra render edilir

```vue
<SkDatatable :config="tableConfig">
    <template #toolbar-start>
        <Button label="Dışa aktar" icon="pi pi-download" severity="secondary" outlined />
    </template>
</SkDatatable>
```

## Backend Builder

Controller içinde ya da özel query sınıflarında `DatatableQueryBuilder` kullanın:

```php
return DatatableQueryBuilder::for(User::query())
    ->searchable(['name', 'email'])
    ->sortable(['id', 'name', 'email', 'created_at'])
    ->filterable(['status'])
    ->columns([
        ['key' => 'name', 'locked' => true],
        'email',
        ['key' => 'created_at', 'visible' => false],
    ])
    ->alwaysInclude(['name'])
    ->defaultSort('-created_at')
    ->response();
```

### Sütun tanımı ve payload şekillendirme

`columns()` tablonun sunduğu sütun listesini tanımlar. Her giriş bir key string'i ya da opsiyonel `label`, `sortable`, `visible`, `locked` bayraklı bir dizidir. Liste `columns` meta'sı olarak döner — böylece frontend menüsü başlangıçta gizli sütunları da sunabilir — ve payload şekillendirmeyi açar: **fail-closed** — satırın tamamı yalnızca istekte `columns` parametresi hiç yoksa döner. Parametre mevcutsa her satır, `alwaysInclude()` anahtarlarına (varsayılan `['id']`) ve tanımlı bir sütun anahtarıyla gerçekten eşleşen istek anahtarlarına indirgenir; hiçbir anahtar eşleşmese bile satır yalnızca `alwaysInclude()` anahtarlarına indirgenir — tam satıra asla geri dönmez. Satır aksiyonlarının görünürlükten bağımsız ihtiyaç duyduğu alanlar (confirm diyaloğu için isim, URL'ler vb.) için `alwaysInclude()` kullanın. `role.name` gibi dot anahtarlarda üst seviye `role` segmenti korunur. Tanımlı sütun anahtarları frontend sütun anahtarlarıyla birebir eşleşmelidir, aksi halde ilgili hücreler boş render edilir.

### Arama semantiği

`searchable()` gelen `filter[search]` değerini boşluklara göre kelimelere
böler. Her kelime listelenen her kolona `LIKE '%kelime%'` ile eşlenir
(kolonlar arası OR) ve **tüm kelimelerin eşleşmesi gerekir** (kelimeler
arası AND). Yani `['name', 'email']` üzerinde `filter[search]=ali veli`
sorgusu; hem `ali` hem `veli`'nin name veya email alanlarından birinde
geçtiği satırları döner. Arama değerindeki `%` ve `_` karakterleri
escape'lenerek literal olarak aranır.

Çağıran tarafın `perPage()` kullanmadığı ve `?per_page=` parametresinin
bulunmadığı durumda varsayılan sayfa büyüklüğü
`config('starter-kit.datatable.default_per_page')` (veya
`STARTER_KIT_DATATABLE_PER_PAGE` env var'ı) üzerinden okunur ve tanımlı
değilse `10`'a düşer. `SkDatatable` her zaman `per_page` gönderir; bu yüzden
değer yalnız API istemcileri gibi diğer çağıranları etkiler. Bir tablonun ilk
sayfa büyüklüğünü `DB.table().perPage(20)` ile belirleyin.

`?per_page=` değerinin üst sınırı `config('starter-kit.datatable.max_per_page')`
(veya `STARTER_KIT_DATATABLE_MAX_PER_PAGE` env var'ı) ile belirlenir; bu
anahtar tanımlı değilse `100`'e düşer. Üst sınırın üstündeki istekler
sessizce bu tavana çekilir — meşru çağrıları kırmadan sunucuyu kazara
veya kötü niyetli büyük-payload taleplerinden korur.

## Dışa Aktarma (CSV)

Tablo, toolbar'a mevcut sonuç kümesini CSV olarak indiren bir "Dışa aktar" butonu ekleyebilir: kullanıcının gördüğü arama, filtre, sıralama ve görünür sütunlarla aynı.

**Backend** — zinciri `->response()` yerine `->export('basename')` ile bitirin; ayrı bir route ve controller metodunda (builder `columns()` ister):

```php
// routes/web/product-route.php
Route::get('export', 'export')->name('export');   // route adı: products.export

// ProductController
public function export(ProductDatatableQuery $query): StreamedResponse
{
    return $query->builder()->export('products');  // products-2026-12-05_101500.csv
}
```

Route adı `<resource>.export` olmalıdır; `CheckResourcePermission` gereken `<resource>.export` iznini bu addan türetir, yani indirme diğer admin route'ları gibi yetkiyle korunur. `config/permission-resources.php` girdisi açık ability listesi veren (`null` olmayan) bir tüketici kaynağı `export` eklemelidir; her uygulama izni oluşturup rollere vermek için `php artisan sk:seed-permissions` çalıştırır.

**Frontend** — export URL'ini yalnız kullanıcı kullanabiliyorsa verin:

```ts
DB.table<Product>()
    .route(products.dtApi.url())
    .exportable(can('products.export') ? products.export.url() : null)
```

`null`/`false` butonu kapalı bırakır. Tablo boşken ya da filtrelenmiş toplam `export_max_rows` değerini aşınca buton devre dışıdır; `queue` seçeneği verilirse `export_queued_max_rows` değerine kadar açık kalır (bkz. [Büyük dışa aktarmalar (kuyruk)](#büyük-dışa-aktarmalar-kuyruk)).

**Config** (`config/starter-kit.php` → `datatable`):

| Anahtar | Env | Varsayılan | Anlamı |
|---|---|---|---|
| `export_max_rows` | `STARTER_KIT_DATATABLE_EXPORT_MAX_ROWS` | `10000` | Filtrelenmiş sonuç bunu aşarsa 422 ile reddedilir, hiçbir şey akıtılmaz |
| `export_delimiter` | `STARTER_KIT_DATATABLE_EXPORT_DELIMITER` | `,` | Tek karakterlik alan ayırıcı. Türkçe/AB Excel için `;` yapın. Daha uzun değer `,`'ye düşer |

**Dosyada ne olur**

- BOM'lu UTF-8 (Excel Türkçe karakterleri doğru açar). `sep=` satırı yazılmaz.
- Sütunlar tabloyu izler: `columns` parametresi yoksa `visible => false` olmayan tanımlı sütunlar; varsa istenen ve tanımlı sütunlar, istenen sırada. Tanımsız anahtarlar asla dışa aktarılmaz.
- `id` her zaman ilk sütundur; tanımlı bir sütun zaten `id` ise tekrar eklenmez.
- Sütun `'definition' => '<key>'` taşıyabilir (ör. `['key' => 'status', 'definition' => 'userStatus']`); ham değer yerine definition etiketi yazılır.
- Listeler `, ` ile birleştirilir; nesne listesi için `roles.*.name` gibi joker anahtar kullanın. Boolean değerler `1`/`0` olur.
- Tarihler görüntüleme saat diliminde (`resolve_display_timezone()`) `Y-m-d H:i:s` yazılır; dosya adındaki zaman damgası da öyle.
- Formül enjeksiyonu koruması: `=`, `+`, `-`, `@`, tab, satır başı (`\r`) veya satır sonu (`\n`) ile başlayan metin hücresinin başına `'` eklenir. Düz sayılar (`-5`) değişmez.
- Her dışa aktarma, indirme başlamadan önce `audit` activity-log kaydı yazar (event `export`, açıklama `datatable.export`; kaynak, satır sayısı, filtreler, sütunlar).

Başarısız bir doğrudan dışa aktarma (403 veya satır limitini aşan 422) indirme düz bir navigasyon olduğu için tarayıcı sekmesinde JSON hata sayfası olarak açılır.

### Büyük dışa aktarmalar (kuyruk)

`export_max_rows` değerini aşan bir sonuç bunun yerine kuyrukta hazırlanabilir. Tabloyu bir anahtarla kaydedin ve aynı anahtarı `queue` seçeneği olarak verin. Doğrudan export route'u kalır: küçük sonuçlar yine oradan iner.

```php
use App\Models\User;
use Lvntr\StarterKit\Facades\DatatableExports;

// AppServiceProvider::boot()
DatatableExports::register(
    'products',          // anahtar: harf, rakam, - ve _
    'products.export',   // zorunlu izin
    fn (User $user) => app(ProductDatatableQuery::class)->builder($user),
);
```

```ts
.exportable(can('products.export') ? products.export.url() : null, { queue: 'products' })
```

Closure, dışa aktarmayı isteyen kullanıcıyı alır ve `DatatableQueryBuilder` döndürür (`columns()` ile, `->response()` olmadan). Worker'da oturum açmış kullanıcı yoktur; satırları `auth()` ile değil `$user` ile daraltın. Kit kendi Kullanıcılar tablosu için `users` anahtarını (izin `users.export`) kaydeder; `DatatableExports::forget('users')` bu kaydı kaldırır.

`export_max_rows` üstünde buton, geçerli arama, filtre, sıralama ve sütunları `POST /datatable-exports/{key}` adresine gönderir. Dosya hazır olunca zildeki [bildirim](notifications.tr.md) indirme bağlantısını verir. Dosyayı yalnızca aynı kullanıcı, izni sürdüğü müddetçe indirebilir. Dosya o anın kopyasıdır: kullanıcının satır düzeyindeki erişimi sonradan daraltılırsa dosyadaki satırlar değişmez. Bu önemliyse `export_retention_hours` değerini kısaltın.

| Anahtar | Env | Varsayılan | Anlamı |
|---|---|---|---|
| `export_queued_max_rows` | `STARTER_KIT_DATATABLE_EXPORT_QUEUED_MAX_ROWS` | `100000` | Kuyruklu dışa aktarmanın satır sınırı |
| `export_disk` | `STARTER_KIT_DATATABLE_EXPORT_DISK` | `local` | Dosyaların durduğu disk |
| `export_retention_hours` | `STARTER_KIT_DATATABLE_EXPORT_RETENTION_HOURS` | `24` | Dosyanın indirilebildiği süre (en az 1) |

**Sunucu gereksinimleri**

- Çalışan bir kuyruk worker'ı.
- `retry_after` değeri 600 saniyenin üstünde bir kuyruk bağlantısı (Amazon SQS'te kuyruğun visibility timeout değeri).
- Web ve worker sunucularının ortak kullandığı bir `export_disk` (sunucular ayrıysa `local` çalışmaz). Disk asla herkese açık olmamalıdır. Yerel diskte worker ile PHP-FPM aynı işletim sistemi kullanıcısıyla çalışmalıdır; dosyalar özel (private) izinle yazılır.
- Saatlik [`datatable:purge-exports`](artisan-commands.tr.md#datatablepurge-exports) için scheduler.

## İçe Aktarma (CSV)

Tablo, toolbar'a CSV dosyasından kayıt oluşturan bir "CSV İçe Aktar" butonu ekleyebilir. Kullanıcı şablonu indirir, dosyasını seçer, kolonları eşleştirir, satır hatalarını gösteren önizlemeye bakar ve onaylar. İçe aktarma yalnız yeni kayıt oluşturur; var olan kayıtları güncellemez.

`BaseCsvImportAction` sınıfını genişleten bir action yazın, onu bir anahtarla kaydedin ve aynı anahtarı `importable()` metoduna verin:

```php
namespace App\Domain\Product\Actions;

use App\Models\Product;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\Rule;
use Lvntr\StarterKit\Domain\DatatableImport\BaseCsvImportAction;

class ImportProductsAction extends BaseCsvImportAction
{
    public function authorize(Authenticatable $user): bool
    {
        return $user instanceof Authorizable && $user->can('products.create');
    }

    public function columns(Authenticatable $user): array
    {
        return [
            ['key' => 'sku', 'label' => 'SKU', 'required' => true, 'distinct' => true],
            ['key' => 'name', 'label' => 'validation.attributes.name', 'required' => true],
            ['key' => 'status', 'label' => 'validation.attributes.status', 'options' => ['active' => 'Active', 'passive' => 'Passive']],
        ];
    }

    public function rules(Authenticatable $user): array
    {
        return [
            'sku' => ['required', 'string', 'max:50', 'unique:products,sku'],
            'name' => ['required', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['active', 'passive'])],
        ];
    }

    public function importRow(array $row, Authenticatable $user): void
    {
        Product::create([
            'sku' => $row['sku'],
            'name' => $row['name'],
            'status' => $row['status'] ?? 'active',
        ]);
    }
}
```

```php
use App\Domain\Product\Actions\ImportProductsAction;
use Lvntr\StarterKit\Facades\DatatableImports;

// AppServiceProvider::boot()
DatatableImports::register(
    'products',                   // anahtar: harf, rakam, - ve _
    'products.import',            // zorunlu izin
    ImportProductsAction::class,
);
```

```ts
.importable(can('products.import') && can('products.create') ? 'products' : null)
```

`null`/`false` butonu kapalı bırakır. `config/permission-resources.php` girdisi açık ability listesi veren (`null` olmayan) bir tüketici kaynağı `import` eklemeli, ardından `php artisan sk:seed-permissions` çalıştırmalıdır. Route yazmanız gerekmez: kit `/datatable-imports/{key}` adresini kendisi sunar ve her istekte kayıtlı izni ve `authorize()` sonucunu kontrol eder. Kit kendi Kullanıcılar tablosu için `users` anahtarını kaydeder; `DatatableImports::forget('users')` bu kaydı kaldırır.

**Action**

| Metot | Anlamı |
|---|---|
| `columns($user)` | Dosyanın doldurabileceği kolonlar, şablon sırasıyla: `key`, `label` (çeviri anahtarı veya metin) ve isteğe bağlı `required` (kolon eşleştirilmek zorunda), `distinct` (dosya içinde değer tekrarlanamaz, büyük/küçük harf ayrımı yok), `options` (değer => etiket; hücre ikisinden birini taşıyabilir) |
| `rules($user)` | Tek satırın, kolon anahtarına göre doğrulama kuralları. `options` hücreyi kısıtlamaz; bunun için kural ekleyin |
| `importRow(array $row, $user)` | Geçerli tek satırı kaydeder. Yalnız eşleştirilmiş kolonları taşır; boş hücre `null` olur |
| `authorize($user)` | Kayıtlı izne ek, isteğe bağlı kontrol. Varsayılan `true` |
| `maxRows()` | İsteğe bağlı. Varsayılan `import_max_rows` |

**Ya hep ya hiç.** İlk yazmadan önce tüm satırlar doğrulanır ve bütün `importRow()` çağrıları tek bir veritabanı transaction'ında çalışır. Bir satır bile hatalıysa hiçbir şey yazılmaz ve hatalı satırlar listelenir (önizleme ilk 100 hatayı gösterir). Dosya önizleme için bir kez, içe aktarma için bir kez daha gönderilir ve sunucuda saklanmaz. Başarılı bir içe aktarma, kaynak ve satır sayısıyla bir `audit` activity-log kaydı yazar (event `import`, açıklama `datatable.import`).

**Mail ve job'lar.** `importRow()` transaction içinde çalışır; geri alma, çoktan gönderilmiş bir maili veya job'ı geri getiremez. Bunları `afterCommit()` ile kuyruğa verin (ya da `ShouldQueueAfterCommit` / `ShouldDispatchAfterCommit` uygulayın) veya `DB::afterCommit()` içinden başlatın.

**Kabul edilen dosyalar**

- `.csv` veya `.txt`; ilk satır başlıktır.
- Ayraç `,`, `;` veya sekme; başlık satırından algılanır.
- Başlıktaki kolon sayısından fazla değer içeren satır hatadır; kaymış bir satır asla kaydedilmez.
- BOM'lu veya BOM'suz UTF-8. Geçerli UTF-8 olmayan dosya `import_fallback_encoding` kodlamasıyla okunur. UTF-16 ve ikili dosyalar (ör. `.xlsx`) reddedilir.
- Başlıklar, çevrilmiş etiket veya kolon anahtarıyla büyük/küçük harf, aksan ve noktalama farkı gözetmeden eşleştirilir; kullanıcı eşleştirmeyi değiştirebilir.

Şablon, çevrilmiş etiketlerden oluşan tek bir başlık satırıdır; ayracı `export_delimiter` değeridir (`,`, `;` veya sekme; başka bir değer `,`'ye düşer). Önizleme ve içe aktarma, kullanıcı başına dakikada 30 istek sınırını paylaşır.

**Config** (`config/starter-kit.php` → `datatable`):

| Anahtar | Env | Varsayılan | Anlamı |
|---|---|---|---|
| `import_max_rows` | `STARTER_KIT_DATATABLE_IMPORT_MAX_ROWS` | `1000` | Dosya başına veri satırı; daha uzun dosya 422 ile reddedilir. İçe aktarma istek içinde çalışır |
| `import_max_kilobytes` | `STARTER_KIT_DATATABLE_IMPORT_MAX_KILOBYTES` | `2048` | En büyük dosya boyutu; PHP'nin `upload_max_filesize` ve `post_max_size` sınırları ayrıca geçerlidir |
| `import_fallback_encoding` | `STARTER_KIT_DATATABLE_IMPORT_FALLBACK_ENCODING` | `Windows-1254` | UTF-8 olmayan dosya için varsayılan kodlama |

## Önerilen Kullanım

Büyük modüllerde datatable mantığını `app/Domain/*/Queries/*DatatableQuery.php` altında tutup controller içine o query sınıfını enjekte edin.

## Beklenen Yanıt Yapısı

`SkDatatable` şu tipte bir payload bekler:

```json
{
    "data": [],
    "total": 0,
    "per_page": 15,
    "current_page": 1,
    "last_page": 1,
    "from": null,
    "to": null,
    "export_max_rows": 10000,
    "export_queued_max_rows": 100000
}
```

`export_max_rows` ve `export_queued_max_rows`, [dışa aktarma](#dışa-aktarma-csv) sınırlarıdır. Bunları `DatatableQueryBuilder::response()` ekler; kendiniz kurduğunuz payload'da olmayabilirler.

Backend `columns()` tanımladığında payload ek olarak bir `columns` dizisi taşır (`[{ "key": "email", "visible": false, ... }]`).

## Dahili Davranışlar

`SkDatatable` şunları hazır olarak getirir:

- server-side arama, sıralama, sayfalama ve filtreleme
- tag kolonları ve definition tabanlı filtreler için otomatik definition yükleme
- PrimeVue `<Tag>` üzerinden definition tabanlı label, severity ve icon gösterimi
- paylaşılabilir tablo URL'leri için query string senkronizasyonu
- sayfa yenilemelerinde `sessionStorage` kalıcılığı
- `refresh-key` ile opsiyonel refresh bus entegrasyonu
- dahili per-page kontrolleri
- görünürlük anahtarları ve sürükle-bırak sıralamalı sütun menüsü (ID/checkbox sütunları sabit)
- sütun bazlı veri çekme: görünür sütunlar `columns=` ile gönderilir, açıksa sunucu tarafında şekillendirilir
- `cell-{column.key}` slot'ları ile kolon bazlı özel render override'ı
- çekilen satırları dışarı veren `load` eventi

## İyi Kullanım Alanları

- admin kullanıcı listeleri
- rol listeleri
- işlem kayıtları
- filtre, aksiyon ve sunucu taraflı sayfalama gerektiren tüm kaynaklar
