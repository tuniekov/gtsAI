# Автотесты gtsAI

В пакет не входят: сборка берёт `core/` и `assets/`.

PHP на деве: `V:/OSPanel/modules/PHP-7.4/PHP/php.exe`. Скрипты, которым нужен MODX, берут сайт из `MODX_ROOT`
(по умолчанию дев vk-24 `V:/OSPanel/home/modx.pl/public`) и ходят от пользователя `ai`.

## PHP (`tests/php/`)

| Скрипт | Что проверяет | Запуск |
|---|---|---|
| `openai_convert.php` | адаптер OpenAI: история Anthropic (`tool_use` / `tool_result` / `image`) → `tool_calls` / `role: tool` / `image_url`; без базы и сети | `php tests/php/openai_convert.php` |
