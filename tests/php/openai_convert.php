<?php
/**
 * Адаптер OpenAI: история в формате Anthropic (tool_use / tool_result / image)
 * переводится в chat/completions (tool_calls / role: tool / image_url).
 * Базу и сеть не трогает.
 *
 * Запуск: php tests/php/openai_convert.php
 */
$dir = dirname(__DIR__, 2) . '/core/components/gtsai/classes/';
require_once $dir . 'provider.class.php';
require_once $dir . 'providers/openai.class.php';

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'OK   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fail++; }

$p = gtsAIProvider::factory(['protocol' => 'openai', 'base_url' => 'http://x', 'api_key' => 'k', 'model' => 'm']);
check('фабрика отдаёт адаптер openai', $p instanceof gtsAIProviderOpenAI);

$history = [
    ['role' => 'user', 'content' => 'простой текст'],
    ['role' => 'user', 'content' => [
        ['type' => 'text', 'text' => 'Файл «a.md»: ...'],
        ['type' => 'text', 'text' => 'вопрос'],
    ]],
    ['role' => 'assistant', 'content' => [
        ['type' => 'text', 'text' => 'Смотрю'],
        ['type' => 'tool_use', 'id' => 'c1', 'name' => 'read_rows', 'input' => ['table' => 't']],
        ['type' => 'tool_use', 'id' => 'c2', 'name' => 'list_tables', 'input' => []],
    ]],
    ['role' => 'user', 'content' => [
        ['type' => 'tool_result', 'tool_use_id' => 'c1', 'content' => '{"rows":[]}'],
        ['type' => 'tool_result', 'tool_use_id' => 'c2', 'content' => '{"tables":[]}'],
    ]],
    ['role' => 'user', 'content' => [
        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'AAA']],
        ['type' => 'text', 'text' => 'что на снимке'],
    ]],
];

$body = $p->body(['messages' => $history, 'system' => 'SYS', 'model' => 'm', 'max_tokens' => 100], true);
$m = $body['messages'];

check('системный промпт первым сообщением', $m[0] === ['role' => 'system', 'content' => 'SYS']);
check('строковое сообщение как есть', $m[1] === ['role' => 'user', 'content' => 'простой текст']);
check('текстовые блоки склеены в строку', $m[2]['content'] === "Файл «a.md»: ...\nвопрос");
check('ассистент: текст + tool_calls', $m[3]['role'] === 'assistant' && $m[3]['content'] === 'Смотрю'
    && count($m[3]['tool_calls']) === 2);
check('tool_call: id, имя, аргументы JSON', $m[3]['tool_calls'][0]['id'] === 'c1'
    && $m[3]['tool_calls'][0]['function']['name'] === 'read_rows'
    && $m[3]['tool_calls'][0]['function']['arguments'] === '{"table":"t"}');
check('пустые аргументы — объект {}, а не []', $m[3]['tool_calls'][1]['function']['arguments'] === '{}');
check('tool_result -> role: tool по одному на вызов', $m[4]['role'] === 'tool' && $m[4]['tool_call_id'] === 'c1'
    && $m[5]['role'] === 'tool' && $m[5]['tool_call_id'] === 'c2');
check('после tool_result нет пустого user', count($m) === 7);
check('картинка -> image_url data:, текст рядом частью', is_array($m[6]['content'])
    && $m[6]['content'][0]['type'] === 'image_url'
    && $m[6]['content'][0]['image_url']['url'] === 'data:image/png;base64,AAA'
    && $m[6]['content'][1] === ['type' => 'text', 'text' => 'что на снимке']);

echo $fail ? "\nПровалено: $fail\n" : "\nВсё прошло\n";
exit($fail ? 1 : 0);
