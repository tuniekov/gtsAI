# Автотесты gtsAI

В пакет не входят: сборка берёт `core/` и `assets/`.

PHP на деве: `V:/OSPanel/modules/PHP-7.4/PHP/php.exe`. Скрипты, которым нужен MODX, берут сайт из `MODX_ROOT`
(по умолчанию дев vk-24 `V:/OSPanel/home/modx.pl/public`) и ходят от пользователя `ai`.

## PHP (`tests/php/`)

| Скрипт | Что проверяет | Запуск |
|---|---|---|
| `openai_convert.php` | адаптер OpenAI: история Anthropic (`tool_use` / `tool_result` / `image`) → `tool_calls` / `role: tool` / `image_url`; без базы и сети | `php tests/php/openai_convert.php` |
| `chat_files_rename.php` | текстовый файл больше старых 60 000 символов приходит целиком (предел — `gtsai_file_max_chars`, при обрезке «показано N из M»); файл без текста уходит модели без пустого текстового блока, заголовок чата — имя файла, в истории `file_names`; `/gtsai/rename`: свой чат, пустое имя, чужой чат у не-админа; `read_attachment`: инструкция в пометке, инструмент только при обрезке и без `allow_gtsapi`, хвост дочитывается кусками без пропусков (через `capResult`), `find`, отказ на чужой id. В транзакции с откатом | `php tests/php/chat_files_rename.php` |
| `sheet_attach.php` | приложенная таблица не влезла: в пометке по листу «показано K из N», `from_row` = следующая строка Excel (с пустыми строками), не показанный лист — `from_row=1`; обрезка по объёму целыми строками без битого UTF-8; `sheet_*` без `allow_gtsapi` и без чата; `sheet_read` с `from_row` из пометки отдаёт следующую позицию. Книгу собирает PHPExcel, в транзакции | `php tests/php/sheet_attach.php` |
| `tool_images.php` | картинки из ответа инструмента (`ai_images`): блок image, ужатие до 1568, не картинка и больше 4 — `images_error`, SVG → PNG при наличии рендера (иначе внятная ошибка); ход для истории без base64; Anthropic — данные страницы вторым блоком system, OpenAI — картинки из `tool_result` сообщением user; `pageContext` пуст без настройки / `allow_gtsapi` | `php tests/php/tool_images.php` || `csrf_models.php` | токен CSRF не в сессии: стабилен в сессии, разный у сессий и пользователей; `refresh_models`: не админ — отказ, нет подключения / неизвестное действие — ошибка, с ключом — список моделей у провайдера в кэш чата | `php tests/php/csrf_models.php` || `pdf_index.php` | большие PDF: разбор poppler (страницы, форматы, кривая кодировка cp1251), карточка вместо файла, `pdf_find` пачкой в потолке ответа, `pdf_pages` ≤ 28 КБ, картинка листа и фрагмента, маленький PDF — целиком (на OpenAI — карточкой), чужой file_id — отказ, загрузка кусками байт в байт. Нужен poppler (`POPPLER=<папка>`), PDF — аргументом (документы заказчика в пакет не кладём) | `php tests/php/pdf_index.php <проект.pdf>` |

## Браузер (`tests/e2e/`)

Playwright — из `Extras/GtsApiTests`, логин `ai` — из `Extras/.claude/ai_user.env`. Страница чата — `/administrator/ai.html`.

| Скрипт | Что проверяет | Запуск |
|---|---|---|
| `chat_list.mjs` | список чатов выпадашкой, «Новый чат»; файл без текста — модель называет кодовое слово из файла (**один настоящий запрос к модели**); переименование из списка, имя после перезагрузки, 📎 в открытом заново чате; фон списка в тёмной схеме. Снимки `list-light.png` / `list-dark.png` — во второй аргумент. Создаёт чат «Проверка ПЕЛИКАН…» у `ai` — после прогона скрыть (`deleted = 1`) | `node tests/e2e/chat_list.mjs http://modx.local <папка снимков>` |
| `chat_long_file.mjs` | модель сама дочитывает обрезанный файл: слово в хвосте за пределом, в ответе — оно и вызов `read_attachment`. На время прогона `gtsai_file_max_chars = 2000` (PHP на том же деве), потом прежнее; свой чат скрывает. **Настоящий запрос к модели** | `node tests/e2e/chat_long_file.mjs http://modx.local` |
| `chat_long_sheet.mjs` | модель дочитывает приложенный xlsx: 420 позиций со случайными количествами, спрашиваем про 387-ю (за первыми 300) — в ответе верное число и вызов `sheet_read` / `sheet_find`. Книгу собирает PHPExcel на деве; свой чат скрывает. **Настоящий запрос к модели** | `node tests/e2e/chat_long_sheet.mjs http://modx.local` |
