# Как катать релиз модуля CoreSync

Версия модуля — **не ручное поле**, а следствие тега. Единственный источник
истины — тег релиза; `Init/module.json.version` обязан ему совпадать (CI красит
сборку при расхождении).

**Формат тега:** `<engine>-vX.Y.Z` (движко-префикс + semver). Сейчас: `okay-v1.5.0`.
Второй движок поедет тегами `simpla-vX.Y.Z` (добавить триггер в `release.yml`).

## От чего начинать следующий релиз

Линия версий одна на все сайты, отдельных веток под сайт нет. Последняя версия на живом сайте: 1.13.0, коммит `a64b5dd`
(17.12.2026, t-ind.ru), продолжает 1.12.0. 1.13.1 продолжает 1.13.0, 1.13.2 продолжает 1.13.1. Следующую версию начинай от 1.13.2. Блок для сотрудников по умолчанию выключен.

## Цикл релиза

1. **Бамп.** Подними `version` в `Okay/Modules/Format/CoreSync/Init/module.json`
   до целевой (напр. `1.3.0`). Больше версию нигде править не нужно.
2. **Проверка (по желанию).** `tools/release-check.sh okay-v1.3.0` → `OK`;
   сборку можно прогнать заранее: `tools/build-artifact.sh okay-v1.3.0`.
3. **Коммит + тег.** Закоммить бамп, тег той же версии:
   `git tag okay-v1.3.0 && git push origin okay-v1.3.0`.
4. **CI (`.github/workflows/release.yml`, по пушу тега `okay-v*`):** `release-check`
   (красит при расхождении тег⇄module.json) → тесты модуля (suite `CoreSync`) →
   `build-artifact` (детерминированный `okay-v1.3.0.tar.gz` с единственным корнем
   `CoreSync/` + `.sha256`) → GitHub Release с обоими файлами (штатный `GITHUB_TOKEN`).

## Гейт PHP 7.4

Перед релизом модуль обязан пройти тесты на том же PHP 7.4-рантайме, что и
витрина. Из корня канона:

```bash
tools/php74-suite/run.sh
```

По умолчанию команда запускает одноразовый `artazru-web:latest` (PHP 7.4.33 с
реальным набором расширений витрины), монтирует канонические module/tests и
read-only Okay host project, проверяет `php -l` всего модуля и тестов, затем
исполняет каждый test class. В конце обязательна строка
`CORESYNC-SUITE runtime=... classes_executed=... classes_skipped=...`;
ненулевой exit, неполный JUnit class count или неописанный skip красит гейт.

Дополнительные прогоны той же матрицы:

```bash
tools/php74-suite/run.sh --runtime=7.4-cli  # vanilla php:7.4-cli
tools/php74-suite/run.sh --runtime=8.0      # coresatellites-web parity
```

Vanilla CLI-образ не содержит `ext-gd`, поэтому его дополнительный skip
записан с причиной в `tools/php74-suite/skip-list.php74-cli.txt`. Он не
заменяет основной storefront-гейт: основной 7.4 и parity 8.0 используют один
`skip-list.txt` и обязаны исполнить одинаковый набор классов.

### Хост сьюта, образы, skip-лист

- Основной хост гейта: OkayCMS 4.5.2 (`azs-evrokub.ru`, read-only, с
  `vendor/phpunit`): `CORESYNC_OKAY_ROOT=/Volumes/ex/repo/artaz/azs-evrokub.ru`.
  Контракт обязателен: `CORESYNC_CONTRACTS_ROOT=<b2bCRM>/backend/tests/contracts`.
- Второй прогон на OkayCMS 4.2.1 (`/Volumes/ex/repo/artaz/artaz.ru`, прод-версия
  artaz.ru) даёт тот же результат с тем же skip-листом: в каноне нет веток под
  версию ядра, тесты 4.5.x-only отсутствуют, отдельный 4.2.1-лист не нужен.
  Прогон на 4.2.1 перед релизом обязателен, потому что CoreSync работает на нём в проде.
- Образы: 7.4 = `artazru-web:latest` (локальная сборка витрины artaz.ru), 8.0 =
  `cslock-php80-parity:local` (локальный parity-образ, передаётся через
  `CORESYNC_PHP80_IMAGE`; дефолт `coresatellites-web:latest` на машинах, где он есть).
  Оба образа локальные, в реестре их нет; происхождение `cslock-php80-parity:local`
  в каноне не зафиксировано (его собрал p24), перенос на другую машину требует пересборки.
- `run.sh` вызывает docker напрямую. Тяжёлый прогон оборачивает вызывающий, например
  `bash docs/stages/exec/heavy-run.sh planner-N env CORESYNC_OKAY_ROOT=... bash tools/php74-suite/run.sh`.
  `CORESYNC_SAFE_RUN` остаётся необязательным: если задан, он должен читаться, а его
  exit-код передаётся без изменений.
- Skip-лист (оба 7.4 и 8.0, по одному классу с причиной):
  `DatabaseTransactionDelegationTest` проверяет патч `Okay\Core\Database`
  (D-OKAY-DB-NO-TX), которого нет в стоковом 4.2.1 и 4.5.2; модуль везде страхуется
  `method_exists`. `ProductImagesHostThemesNullGuardTest` проверяет темы хоста, а не
  модуль; в темах 4.2.1/4.5.x `count(null)` не защищён.
- Ожидание на 2026-11-27: 986 тестов, 92 класса выполнено, 2 пропущено, `unexpected_skips=0`.

Раннер использует штатный PHPUnit/vendor Okay-проекта, но отдельный bootstrap:
общий `vendor/composer/platform_check.php` требует PHP >=8 из-за пакетов, не
участвующих в CoreSync, хотя установленный PHPUnit 9.5 совместим с PHP 7.4.
Bootstrap не загружает общий platform check, а любой реально достигнутый
PHP-8-only vendor/module путь всё равно падает под целевым интерпретатором.

Локальные пути можно переопределить без правки канона:

```bash
CORESYNC_OKAY_ROOT=/path/to/okay \
CORESYNC_CONTRACTS_ROOT=/path/to/contracts \
tools/php74-suite/run.sh
```

Все suite-запуски идут блокирующе. Если задан необязательный `CORESYNC_SAFE_RUN`
(`safe-run --class targeted --oneoff`) и он вернул EXIT=6 из-за запрещённого `ps`,
разовый fallback разрешается только явно и оставляет audit-строку:

```bash
SAFE_RUN_ALLOW_BARE='safe-run EXIT=6: <точная причина>' tools/php74-suite/run.sh
```

Детектор проверяется временной PHP-8-only мутацией в исполняемом module path
(например, named argument): 7.4 lint обязан стать красным с именем файла.
После пробы мутация снимается, исходный md5 восстанавливается и тот же полный
гейт запускается заново.

## Целостность и частые ошибки

- Сверка артефакта: `sha256sum -c okay-vX.Y.Z.tar.gz.sha256`. Подпись пока не
  делается — долг **D-SAT-UPDATE-SIGNING** (sha256 не защищает от подмены кода
  скомпрометированным ядром; закрыть до выхода за доверенные витрины).
- Забыл бампнуть `module.json` → CI красный на `release-check`. Тег не той формы
  (`v1.3.0` без движка) → CI не триггерится.

## Канон vs рабочий репо (важно)

Этот репозиторий (`brightsf/coresync`) — **канон модуля**: только
`Okay/Modules/Format/CoreSync` + `tests/Modules/Format/CoreSync` + релиз-обвязка.
Ядра Okay CMS здесь нет ⇒ тесты модуля здесь **не запускаются** (им нужны
`Okay\Core\*`). Тест-гейт релиза — полный сьют `--testsuite CoreSync` в рабочем
репо (coreSatellites, полный сайт) на независимой приёмке каждого этапа.
Канон-CI гейтит: release-check (тег ⇄ module.json) + детерминированную сборку.

⚠ Правка `Okay/Core/Database.php` (tx-делегаты, stage-sat-harden) — часть
рабочего репо, НЕ канона и НЕ артефакта: артефакт пакует только `CoreSync/`.
Модуль работает и на непатченном ядре (guard `method_exists` → graceful
degradation до до-harden семантики); патч ядра ставится вручную на наших
витринах при желании честных транзакций.

## Категорийные фильтры и предпросмотр

- `category_feature_settings` 1.0.0 передаётся в V5 FULL. Настройка модуля
  `format_coresync_category_feature_settings_enabled` по умолчанию выключена.
  Capability появляется в `describe` при включённой настройке и готовом
  хранилище. При выключении витрина возвращается к штатным правилам. Сохранённое
  поколение остаётся в БД и снова вступает в силу после включения до нового FULL.
- При удержании витрина сохраняет последнее опубликованное поколение. Каталог
  завершает FULL по своим правилам, а причина удержания передаётся в
  `stats.category_feature_settings.warning`. После любого FULL, который
  применял SEO под кандидатом и завершился без его публикации, модуль повторяет
  применение SEO-файлов с опубликованными правилами. Это относится к удержанию,
  отмене и сбоям после подготовки проекции. `stats.filter_seo` показывает исходы
  повторного прохода и сохраняет события перенятия (`adopted`) и освобождения
  (`released`) посадочных, уже произошедшие в первом проходе.
- Перед пилотом Artaz 4.2.1 сравнить `filter_seo` до и после на копии. Сверить
  видимость и причины отключения посадочных, адреса и фасет наличия. Чтение
  штатной фильтруемости по паре «категория — свойство» действует и без capability.

Адресные проверки на стенде, каждая через `heavy-run.sh` на общем dev:

```bash
bash tools/category-feature-settings/frontend.sh /path/to/okay-4.5.2 /path/to/pedrollo-theme
bash tools/filter-seo-integration/run.sh category-feature-settings-store
```
