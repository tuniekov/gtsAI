<?php
/**
 * Приложенная таблица Excel, которая не влезла в запрос:
 *  - в пометке по каждому неполному листу — сколько показано и from_row для sheet_read (номер строки Excel,
 *    с учётом пустых строк), не показанный вовсе лист — from_row=1;
 *  - обрезка по объёму идёт целыми строками, UTF-8 не рвётся;
 *  - sheet_* доступны для вложения и в чате без allow_gtsapi и без сохранённого чата;
 *  - sheet_read с from_row из пометки возвращает ровно следующую строку.
 * Книга собирается в файлы чата и удаляется, база в транзакции с откатом.
 *
 * Запуск: php tests/php/sheet_attach.php
 */
define('MODX_API_MODE', true);
require (getenv('MODX_ROOT') ?: 'V:/OSPanel/home/modx.pl/public') . '/index.php';
$modx->setLogLevel(modX::LOG_LEVEL_ERROR);
$modx->setLogTarget('ECHO');

require_once dirname(__DIR__, 2) . '/core/components/gtsai/model/gtsai.class.php';

class gtsAITest extends gtsAI
{
    public function call($method, ...$args) { return $this->$method(...$args); }
    public function setSetting(array $s) { $this->setting = $s; $this->sheets = null; }
    public function setConn(array $c) { $this->conn = $c; }
}

$fail = 0;
function check($name, $ok, $extra = '')
{
    global $fail;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . ($extra !== '' ? '  [' . $extra . ']' : '') . "\n";
    if (!$ok) $fail++;
}

$modx->user = $modx->getObject('modUser', ['username' => 'ai']);
$g = new gtsAITest($modx);
$g->setConn(['protocol' => 'anthropic', 'model' => 'm']);
$g->setSetting(['name' => 'x', 'save_history' => 0, 'allow_gtsapi' => 0]);

// --- книга: «Позиции» 400 строк с пустой строкой после каждой десятой, «Итог» 3 строки ---
require_once gtsAPI::phpExcelPath($modx) . 'PHPExcel.php';
$book = new PHPExcel();
$s1 = $book->getActiveSheet();
$s1->setTitle('Позиции');
$s1->setCellValue('A1', 'Наименование');
$s1->setCellValue('B1', 'Кол-во');
$r = 2;
for ($i = 1; $i <= 400; $i++) {
    $s1->setCellValue('A' . $r, 'Воздуховод круглый №' . $i);
    $s1->setCellValue('B' . $r, $i);
    $r++;
    if ($i % 10 === 0) $r++; // пустая строка
}
$s2 = $book->createSheet();
$s2->setTitle('Итог');
foreach (['Всего', 'Сварка', 'Фланцы'] as $k => $v) $s2->setCellValue('A' . ($k + 1), $v);

$dir = $g->call('filesPath');
$stored = 'test_' . uniqid() . '.xlsx';
PHPExcel_IOFactory::createWriter($book, 'Excel2007')->save($dir . $stored);

// Номер строки Excel для позиции №n (после каждой десятой — пустая).
$rowOf = function ($n) { return 1 + $n + intdiv($n - 1, 10); };

$modx->beginTransaction();
try {
    $f = $modx->newObject('gtsAIFile', [
        'user_id' => $modx->user->id, 'name' => 'Заявка.xlsx', 'path' => $stored,
        'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'size' => filesize($dir . $stored), 'createdon' => date('Y-m-d H:i:s'),
    ]);
    $f->save();
    $fid = (int)$f->id;

    // --- по строкам: 300 из 401 ------------------------------------------
    $msgs = $g->call('buildMessages', null, 'что в заявке', [$fid]);
    $text = $msgs[count($msgs) - 1]['content'][0]['text'];
    $last = $rowOf(299); // шапка + позиции 1..299 = 300 строк
    check('пометка: лист «Позиции» 300 из 401, from_row = следующая строка Excel',
        mb_strpos($text, 'лист «Позиции»: показано строк 300 из 401, последняя показанная — строка ' . $last . ' Excel') !== false
        && mb_strpos($text, 'sheet="Позиции", from_row=' . ($last + 1)) !== false, 'строка ' . $last);
    check('полный лист «Итог» в пометку не попал', mb_strpos($text, 'лист «Итог»') === false);
    check('в пометке — sheet_find и «сначала дочитай»', mb_strpos($text, 'sheet_find') !== false
        && mb_strpos($text, 'сначала дочитай') !== false);

    $names = array_column($g->call('toolDefs'), 'name');
    check('sheet_* есть без allow_gtsapi и без сохранённого чата', in_array('sheet_read', $names, true)
        && in_array('sheet_find', $names, true), implode(',', $names));

    $r = $g->call('runTool', 'sheet_read', ['file' => 'Заявка.xlsx', 'sheet' => 'Позиции', 'from_row' => $last + 1, 'rows' => 3], []);
    $json = json_encode($r, JSON_UNESCAPED_UNICODE);
    check('sheet_read с from_row из пометки отдаёт позицию №300', mb_strpos($json, 'Воздуховод круглый №300') !== false
        && mb_strpos($json, 'Воздуховод круглый №299') === false, mb_substr($json, 0, 160));

    // --- по объёму: целыми строками, без битого UTF-8 ----------------------
    $t = $g->call('sheetToText', $dir . $stored, 'Заявка.xlsx', 1000, 3000);
    check('обрезка по объёму не рвёт UTF-8', mb_check_encoding($t, 'UTF-8'));
    preg_match('~показано строк (\d+) из 401, последняя показанная — строка (\d+) Excel~u', $t, $m);
    $shown = isset($m[1]) ? (int)$m[1] : 0;
    check('по объёму: последняя показанная строка совпадает с текстом',
        $shown > 1 && (int)$m[2] === $rowOf($shown - 1)
        && mb_strpos($t, "Воздуховод круглый №" . ($shown - 1) . "\t") !== false
        && mb_strpos($t, "Воздуховод круглый №" . $shown . "\t") === false, 'показано ' . $shown);
    check('не показанный лист — from_row=1', mb_strpos($t, 'лист «Итог»: показано строк 0 из 3, не показан вовсе') !== false
        && mb_strpos($t, 'sheet="Итог", from_row=1') !== false);

    // --- маленькая таблица: пометки нет ----------------------------------
    $t = $g->call('sheetToText', $dir . $stored, 'Заявка.xlsx', 1000, 1000000);
    check('влезла целиком — без пометки', mb_strpos($t, 'КАК ДОЧИТАТЬ') === false);
} finally {
    $modx->rollBack();
    @unlink($dir . $stored);
}

echo $fail ? "\nПровалено: $fail\n" : "\nВсё прошло\n";
exit($fail ? 1 : 0);
