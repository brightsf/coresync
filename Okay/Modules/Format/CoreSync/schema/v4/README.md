# Satellite snapshot contract v4 (`schema_version = 4.0.0`)

v4 is selected only from the last persisted describe response when all three conditions are true:

- `snapshot_schema_versions` is a well-formed unique list containing `4.0.0`;
- `product_content_languages` is a non-empty, unique, canonically sorted list;
- `product_documents` is exactly `{ "version": "1.0.0" }`, with no extra keys.

Any missing or malformed document capability falls back through the existing v3, v2 and v1 rules.
Versions 1–3 retain their frozen rows, manifests and file sets.

The v4 product is structurally v3 plus the required `documents` list. Every item contains the stable
core document id, title, position, content-addressed snapshot filename, SHA-256, byte size, original
filename and nullable `language`/`type`. The latter two values are emitted only when source
provenance has a valid HTTP(S) URL, exact match basis, and its digest and size match the attached bytes. Manual or
unvalidated metadata is represented by JSON `null`. Source URLs and provenance never enter the wire
contract.

Each unique PDF is stored once as `document-<sha256>.pdf`. Its manifest entry has
`role: product_document`, `kind: application/pdf`, and `rows: 0`. Document entries follow the frozen
NDJSON order and are sorted by filename. The producer checks media identity, MIME, `%PDF-` signature,
size and digest through bounded streams before atomically publishing the artifact.

Producer limits are 20 MiB per PDF, 8 attached documents per product, 512 unique PDFs and 2 GiB of
unique PDF bytes per snapshot. Exceeding a limit fails the new snapshot and removes its directory;
the previous published snapshot remains available.

### Сохранение цены существующего варианта

Получатель с настроенным `source_instance` объявляет
`full_variant_price_hold: {"version":"1.0.0"}`. В полном снапшоте v4 или v5
`price: null` вместе с `price_action: "hold"` и исходными ID товара и
варианта означает, что текущие цена и валюта витрины сохраняются.
Получатель проверяет ID, владельца карты и принадлежность варианта
товару. При несовпадении такой вариант не создаётся. Обычные строки
с объектом `price` сохраняют прежнее поведение.

### SEO фильтра: `filter_seo` 1.0.0

Истина контракта: b2bCRM `docs/contracts/satellite/filter-seo/v1/` (README, схемы строк и отчёта,
golden). Копия golden для тестов модуля: `tests/Modules/Format/CoreSync/fixtures/golden-filter-seo/`.

- Describe заявляет `filter_seo: {"version":"1.0.0"}` только при совместимом Format/SeoFilter: есть
  класс `Okay\Modules\Format\SeoFilter\Exchange\ExchangeApi`, модуль установлен и включён,
  `apiVersion() === 1`, `schemaReady() === true` (`Core/FilterSeoCapability.php`). Номер версии модуля
  не проверяется. Модуль сняли: способность пропадает со следующим describe, записи обмена в его
  таблицах остаются.
- Манифест: ключ `filter_seo` ровно `{"version":"1.0.0"}` допустим только в V5 `full`; тогда в
  `files` по одной обычной ndjson-записи `filter-landings.ndjson.gz` и `filter-meta.ndjson.gz`. Без
  ключа этих файлов быть не должно. Иначе манифест отвергается. Если SeoFilter выключили или его
  схема не готова после describe, снимок не отвергается: остальное применяется, а блок отчитывается
  `failed` = rows каждого файла и одним `write_failed` на файл с `ref: "seofilter_unavailable"`, свои
  записи не трогаются.
- Применение (`Core/Apply/FilterSeoApplier.php`) идёт в full V5 после товаров и редиректов, пишет
  только через ExchangeApi. Своя запись = строка карты `filter_landing` / `filter_meta` (ключ =
  `external_id` строки). В `applied_hash` строки карты лежит отпечаток: хэш строки плюс переведённые
  местные номера и решения сайта; совпал = `unchanged` без записи. Перенятая через `adopt_existing`
  ручная посадочная помечается в карте (`image_state = adopted`) и при удалении записи в ядре
  освобождается (`releaseLanding`), а не удаляется.
- Сведённые свойства: если два и больше разных свойства ядра в условиях посадочной или в паре меты
  `feature_feature` переводятся в одно местное свойство (план сайта свёл их, условие "A И B" на
  сайте невыразимо, в том числе когда значения сошлись в одно местное), запись не применяется как
  при несопоставленной ссылке: новая `skipped`, своя выключается без перезаписи условий с
  `disabled_reason = feature_merged` (`disabled`), отпечаток не запоминается; issue
  `unmapped_feature` с `ref` = номера свойств ядра группы через "+" по возрастанию (`531+702`). Мету
  `feature`, `brand_feature` и `feature_feature` с "любым" вторым свойством это не касается; сведение
  нескольких значений ядра одного свойства в одно местное значение (ИЛИ) остаётся дедупом.
- Ключа нет в манифесте: свои записи не трогаются. Ключ с пустым файлом: свои записи удаляются.
- Ошибка строки (схема, hash, нет языка сайта, `text_too_long`) пропускает строку; ошибка файла
  (sha256, порядок или дубль `external_id`, нечитаемая строка) не применяет файл целиком. Сбой
  скачивания файла SEO фильтра не роняет снимок. Отчёт: `stats.filter_seo` по
  `apply-report.schema.json`, не больше 50 issues, `adopted` и `released` первыми. Ошибка в блоке не
  меняет статус прогона.
- Интеграционный тест на настоящем ExchangeApi и MySQL: `tools/filter-seo-integration/run.sh`
  (основной `tools/php74-suite` его не исполняет: нужна база).

### Старая цена варианта: `variant_old_price` 1.0.0

Истина контракта: b2bCRM `docs/contracts/satellite/variant-old-price/v1/` (README, три схемы, golden
`full` и `price_stock`), решение ADR-0068. Копия golden для тестов модуля:
`tests/Modules/Format/CoreSync/fixtures/golden-variant-old-price/`.

- Describe заявляет `variant_old_price: {"version":"1.0.0"}` всегда: поле `ok_variants.compare_price`
  штатное в OkayCMS 4.2.1 и 4.5.x, отдельный модуль не нужен.
- Манифест: ключ `variant_old_price` ровно `{"version":"1.0.0"}` допустим только в V5 `full` или
  `price_stock`. Другое значение или ключ в V1-V4 = манифест отвергается (V6 модуль не принимает).
- Строка варианта V5: необязательное поле `old_price`, `null` или объект `{"amount","currency"}` по
  `old-price.schema.json`. Поле вырезается до проверки строгой vendored-схемой V5. `old_price` в пакете
  без ключа манифеста = ошибка файла (снимок не применяется). Неверная форма или `currency` не равна
  `price.currency` этой строки = ошибка строки: вариант не применяется и не обнуляется как пропавший,
  `stats.errors` растёт, в журнале предупреждение с кодом `old_price_invalid` или
  `old_price_currency_mismatch`, соседние варианты применяются. Последствие для прогона следует
  правилам режима V5 (README контракта): full = прогон `failed` без контрольной точки файла товаров,
  соседние варианты записаны; price_stock = `applied`.
- Применение (`priceStockProductLine` и `reconcileVariants`): объект пишет `compare_price = amount`
  рядом с ценой (валюта та же, `currency_id` пишется с ценой), `null` пишет `compare_price = NULL`,
  ключа нет = колонка не трогается. Старая цена идёт только вместе с ценой: удержание цены
  (`price_action: hold`, ключа там нет по контракту, пришедший игнорируется) и `sync_prices = false`
  её не трогают. Новые товары и варианты в `price_stock` по-прежнему не создаются.
- Отпечаток варианта включает `old_price` только при наличии ключа в строке: снимок без поля даёт
  прежний хэш, первый снимок с полем один раз переписывает варианты.
- Отчёт: при ключе манифеста в `stats` добавляются `old_price_written` и `old_price_cleared`.

### Optional variant identifiers

Describe advertises variant_identifiers version 1.0.0 after the module storage has
been installed. A producer may send variant_sku and variant_code as a pair on
variant rows. variant_sku is non-empty text and variant_code is non-empty text or
null. Old input without the pair leaves stored identifiers intact. The extension
does not alter the pinned base JSON schemas or the external_id identity. FULL
applies the selected site SKU to the mapped variant. price_stock keeps the site
SKU and processes the two source identifiers separately from money and stock.
