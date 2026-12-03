# inspector-rest/sdk

**Durum:** Yayında
**Tür:** Bağımsız kütüphane / ürün
**Yayın:** Packagist (`inspector-rest/sdk`)

inspector.rest için PHP SDK'sı (Composer paketi `inspector-rest/sdk`, PSR-4 `InspectorRest\`, PHP ≥ 8.1, çalışma zamanı bağımlılıkları yalnızca `ext-curl`, `ext-json`, `psr/http-message`; Guzzle yalnızca dev/suggest). HTTP isteklerini kaydeder: Guzzle middleware'i (`GuzzleMiddleware`) ve herhangi bir client için yaşam döngüsü kancaları (`Inspector::onRequest`, `onResponse`, `onBody`, `onRetry`, `onError`, `onSettled`). Wire biçimi ve config adları Node SDK'sı (`inspector-rest-sdk-node`) ile aynıdır. Müşteriye yönelik doküman: `README.md` (İngilizce).

Bu repoda kod yorumları İngilizcedir (workspace dil kuralının istisnası); repo dokümanları (`CLAUDE.md`, `LEARNINGS.md`) Türkçedir.

## Komutlar

- `composer install`, `vendor/bin/phpunit`. Testler PHP 8.1–8.4'te geçer (CI matrisi `.github/workflows/test.yml`; yalnızca `workflow_dispatch` ile elle tetiklenir). APCu testleri `ext-apcu` ve `apc.enable_cli=1` ile çalışır, yoksa atlanır; zstd testleri `ext-zstd` yoksa atlanır.
- `scripts/sync-schema.sh`: Node SDK'sındaki `schema/` klasörünü (şema + fixture'lar) `tests/schema/`'ya kopyalar.

## Yapı

- `src/Inspector.php`: genel API. Olayları istek başına `Internal\Rec`'te birleştirir, örnekleme / host-path filtresi uygular, biten kaydı `Transport`'a verir. Kayıt anında gövde okunmaz; gövdeler `BodySource` (okunmamış PSR-7 stream) olarak tutulur ve istek bitince `Internal\BodyReader` ile sınırlı okunur. Shutdown fonksiyonu `fastcgi_finish_request()` (yalnızca gönderilecek bir şey varken) sonrası gönderir. Her genel metot `Throwable`'ı yutar.
- `src/Transport.php`: kuyruk (bayt sınırlı, `Memory::queueBound`), batch kurma, gönderim, durum makinesi (ingest yanıtları: 2xx / 401 / 403 `organization_suspended` / 413 bölme / 415 gzip'e dönüş / 429 `quota_exceeded` / 5xx), devre kesici, kota duraklatması ve probe. PHP-FPM gibi istek ömürlü süreçte (`long_running` false) gönderim yalnızca kapanışta olur ve başarısız batch yeniden denenmez (sayılıp `dropped`'a yazılır); CLI işçisinde (`cli` SAPI) zamana ve boyuta göre gönderilir, başarısız batch aynı `batch_id` ile geri-çekilmeyle yeniden denenir.
- Süreçler arası durum `Store` arayüzündedir: `ApcuStore` (havuzdaki bütün FPM işçileri paylaşır), yoksa süreç içi `MemoryStore`. Anahtarlar `inspector_rest:<sha1(origin|key) ilk 16>:` önekini taşır: `open` / `fail` (devre kesici), `pause` / `probe` (kota), `disabled` (401), `dropped_*` (sayaçlar), `warn:*`.
- `src/Internal/`: `Config`, `Key` (key → origin), `Rec` / `Attempt` (istek kaydı), `Serializer` (kayıt → wire JSON; batch kurulurken, istek akışı dışında), `Redactor`, `Bodies` (içerik türü / UTF-8 kuralları), `BodyReader`, `Memory` (memory_limit'e göre bütçeler), `UrlFilter`, `Batch`, `Log` (dakikada bir sınırlı `error_log`).
- `src/CurlSender.php`: varsayılan `Sender`; `CURLOPT_CONNECTTIMEOUT_MS` 200, `CURLOPT_NOSIGNAL`, tutamak yeniden kullanılır. `Sender` arayüzü testlerde ve özel taşıma için değiştirilebilir.
- `src/RuntimeIdentity.php`: `server_host`, `app_package`, `app_commit` label'ları. İlk batch kurulurken (yanıttan sonra) çözülür, çağıran dosyaya göre APCu'da önbelleğe alınır.
- `src/Labels.php` (`Labels::with` / `current` / `normalize`), `src/ErrorSerializer.php` (`getPrevious` → `cause`), `src/HttpError.php` (wire adı `HttpError`).

## Test düzeni

- `tests/Support/`: `FakeSender` (betiklenen sender), `SdkTestCase` (sahte saat, `MemoryStore`, `error_log` yakalama), `Schema` (opis/json-schema ile `tests/schema/ingest.schema.json` doğrulaması; `strict` varyantı `additionalProperties: false` ekler), `FakeIngest` (gerçek `php -S` sunucusu; tek süreç, `PHP_CLI_SERVER_WORKERS` kullanılmaz), `fpm_child.php` (FPM benzetimi), `memory_child.php` (`memory_limit=64M` altında senaryolar).
- Şema Node SDK'sının `schema/` klasörünün kopyasıdır (paket ve testleri başka bir repoya bağımlı olmasın diye); `SchemaTest` yan yana klonlu Node repo varsa kopyanın güncel olduğunu denetler.

## Bağlantılar

- Ingest key biçimi `irk_<org-slug>_<secret>`, adres `https://<org-slug>.api.inspector.rest`, uç `POST /api/ingest`, header `x-inspector-key`. Key biçimi, header adı ya da uç yolu değişirse `inspector-rest-sdk-node`, `inspector-rest-api` ve bu repo birlikte güncellenir.
- Wire şeması Node SDK'sında tanımlıdır (`inspector-rest-sdk-node/schema/ingest.schema.json`). Şema değişirse önce Node SDK'sı güncellenir, sonra burada `scripts/sync-schema.sh` çalıştırılır ve `Serializer` / `Transport` uyarlanır.
- Node ve PHP SDK'ları aynı config adlarını, label birleştirme sırasını ve kayıt biçimini paylaşır; birinde değişirse diğerini de güncelle. PHP'ye özgü config: `connect_timeout_ms`, `long_running`, `sender`, `store` (süreçler arası durumu tutan `Store`; varsayılan APCu varsa `ApcuStore`, yoksa `MemoryStore`). Yalnızca testler için: `finish_request` (`fastcgi_finish_request()` yerine çağrılan callable), `clock` (saniye döndüren saat; flush aralığı, geri çekilme, devre kesici ve kota duraklaması bunu kullanır). Node'a özgü olup burada olmayanlar: `worker_thread`, `fetch`, `max_in_flight`, `max_cpu_share`, `max_bytes_per_second`.
- Otomatik label'lar (`server_host`, `app_package`, `app_commit`) `inspector-rest-app`'teki otomatik label anahtarlarıyla eşleşir.
- Tüketicileri görmek için `updeps graph`.

## Yayın

- Paket Packagist'te yayındadır; sürüm git tag'inden gelir (`composer.json`'da `version` yoktur). Sürümler semver'e göre artırılır, her sürüm `CHANGELOG.md`'ye `## [x.y.z] - tarih` başlığıyla yazılır. Kırıcı değişiklik yeni bir major sürümle çıkar.
- Yayın `.github/workflows/publish.yml` ile yapılır (yalnızca elle: `gh workflow run publish.yml --ref main`): `CHANGELOG.md`'nin en üstteki sürümü için tag yoksa testler, `v<sürüm>` tag'i ve GitHub Release oluşturulur, Packagist'e güncelleme bildirilir (`PACKAGIST_USERNAME`, `PACKAGIST_TOKEN` secret'ları).
- Akış: `CHANGELOG.md`'ye yeni sürüm başlığı eklenir, commit + push, iş akışı çalıştırılır, Packagist sayfasıyla doğrulanır. Projenin `/deploy` skill'i bunu yapar.
