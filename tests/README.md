# Автотесты gtsAI

В пакет не входят: сборка берёт `core/` и `assets/`.

PHP на деве: `V:/OSPanel/modules/PHP-7.4/PHP/php.exe`. Скрипты, которым нужен MODX, берут сайт из `MODX_ROOT`
(по умолчанию дев vk-24 `V:/OSPanel/home/modx.pl/public`) и ходят от пользователя `ai`.

## PHP (`tests/php/`)

| Скрипт | Что проверяет | Запуск |
|---|---|---|
| `openai_convert.php` | адаптер OpenAI: история Anthropic (`tool_use` / `tool_result` / `image`) → `tool_calls` / `role: tool` / `image_url`; без базы и сети | `php tests/php/openai_convert.php` |
| `chat_files_rename.php` | текстовый файл больше старых 60 000 символов приходит целиком (предел — `gtsai_file_max_chars`, при обрезке «показано N из M»); файл без текста уходит модели без пустого текстового блока, заголовок чата — имя файла, в истории `file_names`; `/gtsai/rename`: свой чат, пустое имя, чужой чат у не-админа; `read_attachment`: инструкция в пометке, инструмент только при обрезке и без `allow_gtsapi`, хвост дочитывается кусками без пропусков (через `capResult`), `find`, отказ на чужой id. В транзакции с откатом | `php tests/php/chat_files_rename.php` |

## Браузер (`tests/e2e/`)

Playwright — из `Extras/GtsApiTests`, логин `ai` — из `Extras/.claude/ai_user.env`. Страница чата — `/administrator/ai.html`.

| Скрипт | Что проверяет | Запуск |
|---|---|---|
| `chat_list.mjs` | список чатов выпадашкой, «Новый чат»; файл без текста — модель называет кодовое слово из файла (**один настоящий запрос к модели**); переименование из списка, имя после перезагрузки, 📎 в открытом заново чате; фон списка в тёмной схеме. Снимки `list-light.png` / `list-dark.png` — во второй аргумент. Создаёт чат «Проверка ПЕЛИКАН…» у `ai` — после прогона скрыть (`deleted = 1`) | `node tests/e2e/chat_list.mjs http://modx.local <папка снимков>` |
| `chat_long_file.mjs` | модель сама дочитывает обрезанный файл: слово в хвосте за пределом, в ответе — оно и вызов `read_attachment`. На время прогона `gtsai_file_max_chars = 2000` (PHP на том же деве), потом прежнее; свой чат скрывает. **Настоящий запрос к модели** | `node tests/e2e/chat_long_file.mjs http://modx.local` |
