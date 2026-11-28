<?php
/**
 * Чат gtsAI: вложения и переименование.
 *  - текстовый файл больше старого предела 60 000 символов приходит целиком,
 *    предел берётся из gtsai_file_max_chars, при обрезке видно «показано N из M»;
 *  - файл без текста: в запрос уходят одни файлы, без пустого текстового блока;
 *  - в историю пишутся имена вложений (file_names), заголовок чата — имена файлов;
 *  - /gtsai/rename: свой чат переименовывается, пустое имя и чужой чат — отказ.
 *
 * Класс берётся из рабочей копии пакета, база — дев (всё в транзакции с откатом).
 * Запуск: php tests/php/chat_files_rename.php
 */
define('MODX_API_MODE', true);
require (getenv('MODX_ROOT') ?: 'V:/OSPanel/home/modx.pl/public') . '/index.php';
$modx->setLogLevel(modX::LOG_LEVEL_ERROR);
$modx->setLogTarget('ECHO');

require_once dirname(__DIR__, 2) . '/core/components/gtsai/model/gtsai.class.php';

/** Открывает защищённые методы для проверки. */
class gtsAITest extends gtsAI
{
    public function call($method, ...$args) { return $this->$method(...$args); }
    public function setSetting(array $s) { $this->setting = $s; }
    public function setConn(array $c) { $this->conn = $c; }
}

$fail = 0;
function check($name, $ok, $extra = '')
{
    global $fail;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . ($extra !== '' ? '  [' . $extra . ']' : '') . "\n";
    if (!$ok) $fail++;
}

$ai = $modx->getObject('modUser', ['username' => 'ai']);
if (!$ai) { echo "Нет пользователя ai\n"; exit(1); }
// Для проверки «чужой чат» нужен кто-то не из администраторов.
$plain = null;
$q = $modx->newQuery('modUser', ['active' => 1, 'id:!=' => $ai->id]);
$q->limit(200);
foreach ($modx->getIterator('modUser', $q) as $u) {
    if (!$u->isMember(['Administrator'])) { $plain = $u; break; }
}
$modx->user = $ai;

$g = new gtsAITest($modx);
$g->setConn(['protocol' => 'anthropic', 'model' => 'm']);
$g->setSetting(['name' => 'test_' . uniqid(), 'save_history' => 1]);

$dir = $g->call('filesPath');
$stored = 'test_' . uniqid() . '.md';
$body = str_repeat("Строка регламента с кириллицей.\n", 3200) // ~102 тыс. символов
    . "## 9. Практика\nПоследний раздел.\n";
file_put_contents($dir . $stored, $body);
$total = mb_strlen($body, 'UTF-8');

$modx->beginTransaction();
try {
    // --- предел текста ---------------------------------------------------
    $modx->setOption('gtsai_file_max_chars', 300000);
    $t = $g->call('textToText', $dir . $stored, 'r.md');
    check('файл ' . $total . ' символов приходит целиком', mb_strpos($t, 'обрезан') === false
        && mb_strlen($t, 'UTF-8') > $total);

    $modx->setOption('gtsai_file_max_chars', 1000);
    $t = $g->call('textToText', $dir . $stored, 'r.md');
    check('при обрезке видно, сколько показано из скольких',
        mb_strpos($t, 'показано 1000 из ' . $total) !== false);
    $modx->setOption('gtsai_file_max_chars', 300000);

    // --- файл без текста -------------------------------------------------
    $file = $modx->newObject('gtsAIFile', [
        'user_id' => $ai->id, 'name' => 'Регламент.md', 'path' => $stored,
        'mime' => 'text/markdown', 'size' => strlen($body), 'createdon' => date('Y-m-d H:i:s'),
    ]);
    $file->save();
    $fid = (int)$file->id;

    $msgs = $g->call('buildMessages', null, '', [$fid]);
    $last = end($msgs);
    $types = array_column($last['content'], 'type');
    check('без текста — только блок файла, пустого текста нет', $types === ['text']
        && mb_strpos($last['content'][0]['text'], 'Файл «Регламент.md»') === 0, implode(',', $types));

    $msgs = $g->call('buildMessages', null, 'вопрос', [$fid]);
    $last = end($msgs);
    check('с текстом — файл, потом вопрос', count($last['content']) === 2
        && $last['content'][1]['text'] === 'вопрос');

    // --- дочитать обрезанный файл ----------------------------------------
    check('без обрезки инструмента дочитывания нет',
        !in_array('read_attachment', array_column($g->call('attachToolDefs'), 'name'), true));

    $modx->setOption('gtsai_file_max_chars', 1000);
    $msgs = $g->call('buildMessages', null, '', [$fid]);
    $note = end($msgs)['content'][0]['text'];
    check('в пометке — как дочитать: инструмент, file_id и from',
        mb_strpos($note, 'read_attachment, file_id=' . $fid) !== false && mb_strpos($note, 'from=1000') !== false);
    $g->setSetting(['name' => 'x', 'save_history' => 1, 'allow_gtsapi' => 0]);
    check('инструмент есть и в чате без данных системы',
        array_column($g->call('toolDefs'), 'name') === ['read_attachment']);

    $read = '';
    $from = 1000;
    $calls = 0;
    while ($from !== null && $calls < 20) {
        $r = $g->call('capResult', $g->call('runTool', 'read_attachment', ['file_id' => $fid, 'from' => $from], []));
        if (!isset($r['text'])) { check('кусок не урезан потолком ответа', false, json_encode($r, JSON_UNESCAPED_UNICODE)); break; }
        $read .= $r['text'];
        $from = $r['next_from'];
        $calls++;
    }
    check('дочитано кусками до конца, без пропусков и повторов',
        $read === mb_substr($body, 1000, null, 'UTF-8'), $calls . ' вызовов');

    $r = $g->call('runTool', 'read_attachment', ['file_id' => $fid, 'find' => '## 9. практика'], []);
    check('find находит раздел без учёта регистра', count($r['found']) === 1
        && mb_substr($body, $r['found'][0]['from'], 14, 'UTF-8') === '## 9. Практика');

    $r = $g->call('runTool', 'read_attachment', ['file_id' => $fid + 100000, 'from' => 0], []);
    check('чужой или необрезанный файл не читается', isset($r['error']));
    $modx->setOption('gtsai_file_max_chars', 300000);
    $g->setSetting(['name' => 'test_' . uniqid(), 'save_history' => 1]);

    $chat = $g->call('resolveChat', ['page' => '/test'], $g->call('fileNames', [$fid]));
    check('заголовок чата из файла без текста — имя файла', $chat && $chat->get('title') === 'Регламент.md');

    $g->call('saveMessage', $chat, 'user', '', 0, [$fid]);
    $row = $modx->getObject('gtsAIMessage', ['chat_id' => $chat->id, 'role' => 'user']);
    $b = json_decode($row->get('blocks'), true);
    check('в истории имена вложений', $b['file_ids'] === [$fid] && $b['file_names'] === 'Регламент.md');

    $msgs = $g->call('buildMessages', $chat, 'дальше', []);
    check('файл без текста из истории снова едет модели', is_array($msgs[0]['content'])
        && mb_strpos($msgs[0]['content'][0]['text'], 'Файл «Регламент.md»') === 0);

    // --- переименование --------------------------------------------------
    $r = $g->call('actionRename', ['chat_id' => $chat->id, 'title' => "  Разбор   регламента \n v25 "]);
    $modx->getObject('gtsAIChat', $chat->id);
    check('свой чат переименован, пробелы схлопнуты', $r['success']
        && $modx->getObject('gtsAIChat', $chat->id)->get('title') === 'Разбор регламента v25', $r['message'] ?? '');

    $r = $g->call('actionRename', ['chat_id' => $chat->id, 'title' => '   ']);
    check('пустое имя — отказ', !$r['success']);

    $r = $g->call('actionRename', ['chat_id' => 0, 'title' => 'x']);
    check('без chat_id — отказ', !$r['success']);

    if ($plain) {
        $modx->user = $plain;
        $r = $g->call('actionRename', ['chat_id' => $chat->id, 'title' => 'взлом']);
        $modx->user = $ai;
        check('чужой чат (не админ ' . $plain->username . ') — отказ', !$r['success']
            && $modx->getObject('gtsAIChat', $chat->id)->get('title') === 'Разбор регламента v25');
    } else {
        check('нашёлся пользователь не из администраторов', false);
    }
} finally {
    $modx->rollBack();
    @unlink($dir . $stored);
}

echo $fail ? "\nПровалено: $fail\n" : "\nВсё прошло\n";
exit($fail ? 1 : 0);
