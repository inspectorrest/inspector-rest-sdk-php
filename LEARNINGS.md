# Learnings

## 2026-10-29 — JSON kaçışı gövdeyi 6 kata kadar büyütür; bellek bütçesi buna göre küçük tutulmalı
Sıfır baytlarla dolu 7 MB'lık bir metin gövdesi `\u0000` kaçışıyla 42 MB JSON'a, batch birleştirme ve sıkıştırmayla birlikte 64 MB `memory_limit`'te fatal'a yol açtı. Fatal hiçbir `catch` ile yakalanamaz. Bu yüzden tek gövde için okuma bütçesi boş belleğin 1/32'si (en çok 16 MB), serileştirmede ise 1/20'si olarak sınırlandı; batch gövdesi tek `implode` ile kurulur (fazladan kopya yok).

## 2026-10-29 — `php -S` ve `PHP_CLI_SERVER_WORKERS`: ana süreç öldürülünce işçiler yetim kalır
Test sunucusunda `PHP_CLI_SERVER_WORKERS` kullanınca `proc_terminate` yalnızca ana süreci kapattı; yetim işçiler `phpunit | tail` gibi boru hattını sonsuza kadar açık tuttu. Sahte ingest tek süreçli çalışır.

## 2026-10-29 — Süreçler arası devre kesici yarı-açık durumda tek hatada yeniden açılmalı
Hata sayacı eşiğe ulaşınca sıfırlanırsa, devre süresi dolduktan sonra her işçi yeniden `failure_threshold` kadar deneme yapar. Sayaç açılışta `eşik - 1`'e ayarlandığı için süre dolunca tek bir hata devreyi yeniden açar, başarı sayacı siler.

## 2026-10-29 — Kota duraklaması varken kimse kayıt üretmediği için probe'u kimse tetiklemez
Yakalama durduğunda shutdown flush'ı çalışacak kayıt kalmaz. Duraklama süresi dolunca ilk `onRequest` APCu'da `probe` kilidini `apcu_add` ile alır ve gönderim kapanışta (yanıttan sonra) boş batch ile yapılır; kilit havuzdaki tek işçinin probe etmesini sağlar.

## 2026-10-29 — `composer.lock` PHP 8.1 matrisiyle çalışsın diye `config.platform.php` 8.1.0
Kilit dosyası geliştirici makinesinin PHP sürümüyle çözülürse 8.2+ gerektiren paketler 8.1 CI işinde kurulamaz. Platform 8.1.0 olarak sabitlendi; PHPUnit 10.5 8.1–8.5'te çalışır.

## 2026-10-29 — PHP 8.5'te `NAN` / `INF` değerlerinin `(int)` ve string dönüşümü uyarı üretir
Tüketicinin kancalara verdiği sayısal alanlar sonlu olmayabilir. `Rec` içindeki dönüşümler `is_finite` ile korunur; aksi halde SDK kullanıcının log'una uyarı yazar ya da hata işleyicisi istisnaya çevirirse boşa iş yapar.
