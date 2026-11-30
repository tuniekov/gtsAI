<?php
/**
 * Большие PDF в чате: разбор poppler, карточка, pdf_find / pdf_pages / pdf_page_image, загрузка кусками.
 *  - разбор: число страниц как у pdfinfo, форматы, кривая кодировка cp1251 вылечена (нет «Ïåðå…»);
 *  - карточка: оглавление вместо файла, в пределах 8 000 символов, с file_id и подсказкой по инструментам;
 *  - find пачкой, pages ≤ 28 КБ с next_page, render листа и фрагмента (длинная сторона ≤ 1568);
 *  - шлюз: большой PDF → карточка + инструменты pdf_*, маленький (≤ 20 стр., ≤ 5 МБ) → целиком; чужой file_id — отказ;
 *  - загрузка кусками: файл собирается байт в байт, кусок вне очереди — ошибка.
 * Файлы проекта в пакет не кладём (чужие документы): путь — аргументом, по умолчанию «Загрузки».
 *
 * Запуск: php tests/php/pdf_index.php [большой.pdf]   POPPLER=<папка poppler> (на деве — V:/OSPanel/addons/poppler/…/bin)
 */
define('MODX_API_MODE', true);
require (getenv('MODX_ROOT') ?: 'V:/OSPanel/home/modx.pl/public') . '/index.php';
$modx->setLogLevel(modX::LOG_LEVEL_FATAL);
$poppler = getenv('POPPLER') !== false ? getenv('POPPLER') : 'V:/OSPanel/addons/poppler/poppler-26.09.0/Library/bin';
if ($poppler !== '' && is_dir($poppler)) $modx->setOption('gtsai_poppler_path', $poppler);

$src = dirname(__DIR__, 2) . '/core/components/gtsai/';
require_once $src . 'model/gtsai.class.php';
require_once $src . 'classes/pdf.class.php';

class gtsAITest extends gtsAI
{
    public function call($method, ...$args) { return $this->$method(...$args); }
    public function setConn(array $c) { $this->conn = $c; }
}

$fail = 0;
function check($name, $ok, $extra = '')
{
    global $fail;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . ($extra !== '' ? '  [' . $extra . ']' : '') . "\n";
    if (!$ok) $fail++;
}

$big = $argv[1] ?? 'C:/Users/sasha/Downloads/БСБ-20-05.26-ОВ1.pdf';
if (!is_file($big)) { echo "Нет файла $big — передайте путь к PDF больше 20 страниц\n"; exit(1); }

$modx->user = $modx->getObject('modUser', ['username' => 'ai']);
$cache = sys_get_temp_dir() . '/gtsai_pdf_test_' . getmypid() . '/';
$pdf = new gtsAIPdf($modx, $cache);
check('poppler найден', $pdf->available(), (string)$modx->getOption('gtsai_poppler_path'));
if (!$pdf->available()) exit(1);

// --- разбор -----------------------------------------------------------------
$t = microtime(true);
$meta = $pdf->index($big, $err);
$sec = round(microtime(true) - $t, 1);
check('разбор: страницы и форматы', $meta && $meta['pages'] > 20 && count($meta['list']) === $meta['pages']
    && $meta['list'][1]['f'] !== '?', $meta['pages'] . ' стр. за ' . $sec . ' с ' . $err);
$texts = $pdf->texts($big);
$moji = 0;
foreach ($texts as $tx) if (preg_match_all('~[\x{00C0}-\x{00FF}]~u', $tx) > 20) $moji++;
check('кривая кодировка вылечена', $moji === 0, 'страниц с «Ïåðå…»: ' . $moji);
check('кривая кодировка: функция', $pdf->clean(str_repeat('Ïåðåãîðîäêà EI 90 800õ300 ', 3)) === trim(str_repeat('Перегородка EI 90 800х300 ', 3)));

$card = $pdf->card(77, basename($big), $meta);
check('карточка: оглавление, file_id, инструменты', mb_strlen($card) < 8000 && strpos($card, 'file_id=77') !== false
    && strpos($card, 'pdf_find') !== false && preg_match('~стр\. \d+–\d+ \[~u', $card), mb_strlen($card) . ' символов');

// --- find / pages / render ------------------------------------------------------
$word = '';
foreach ($texts as $tx) if (preg_match('~\b([А-Яа-я]{6,})\b~u', $tx, $m)) { $word = $m[1]; break; }
$f = $pdf->find($big, [$word, 'zzzнетнигде'], 3);
check('find пачкой: найдено и не найдено', $f[0]['pages_total'] > 0 && count($f[0]['hits']) <= 3 && $f[1]['pages_total'] === 0, $word);

$p = $pdf->pages($big, 1, $meta['pages']);
check('pages: ≤ 28 КБ и next_page', strlen($p['text']) <= 28100 && $p['next_page'] === $p['to'] + 1 && $p['from'] === 1,
    'до стр. ' . $p['to']);

$widest = 1;
foreach ($meta['list'] as $n => $pg) if ($pg['w'] * $pg['h'] > $meta['list'][$widest]['w'] * $meta['list'][$widest]['h']) $widest = $n;
$png = $pdf->render($big, $widest, $meta, [], 1568, $e);
$s = $png ? getimagesizefromstring($png) : [0, 0];
check('render листа: длинная сторона ~1568', $png && max($s[0], $s[1]) <= 1570 && max($s[0], $s[1]) > 1000, "стр. $widest {$s[0]}×{$s[1]} $e");
$png = $pdf->render($big, $widest, $meta, ['x' => 0.4, 'y' => 0.4, 'w' => 0.2, 'h' => 0.2], 1568, $e);
$s2 = $png ? getimagesizefromstring($png) : [0, 0];
check('render фрагмента: крупнее листа', $png && max($s2[0], $s2[1]) > 1000, "{$s2[0]}×{$s2[1]}");

// --- шлюз: карточка / целиком, инструменты --------------------------------------
$g = new gtsAITest($modx, ['classesPath' => $src . 'classes/']);
$g->setConn(['protocol' => 'anthropic', 'model' => 'm']);
$b = $g->call('pdfBlock', 5, 'big.pdf', $big);
check('большой PDF → карточка', $b && $b['type'] === 'text' && strpos($b['text'], 'file_id=5') !== false);
$names = array_column($g->call('pdfToolDefs'), 'name');
check('инструменты pdf_* появились', $names === ['pdf_find', 'pdf_pages', 'pdf_page_image']);

$r = $g->call('runTool', 'pdf_find', ['file_id' => 5, 'queries' => array_fill(0, 30, $word), 'limit' => 50], []);
check('find на 30 запросов влезает в потолок ответа', strlen(json_encode($g->call('capResult', $r), JSON_UNESCAPED_UNICODE)) < 40000
    && !isset($r['error']), $r['note'] ?? '');
$r = $g->call('runTool', 'pdf_page_image', ['file_id' => 5, 'page' => $widest, 'region' => ['x' => 0.5, 'y' => 0.5, 'w' => 0.3, 'h' => 0.3]], []);
$imgs = $g->call('pullImages', $r);
check('pdf_page_image → картинка для модели', count($imgs) === 2 && $imgs[1]['type'] === 'image');
check('чужой file_id — отказ', isset($g->call('runTool', 'pdf_pages', ['file_id' => 999, 'from' => 1], [])['error']));
check('страница вне файла — отказ', isset($g->call('runTool', 'pdf_pages', ['file_id' => 5, 'from' => 999999], [])['error']));

// Маленький PDF (2 страницы из большого) уходит целиком.
$bin = rtrim((string)$modx->getOption('gtsai_poppler_path'), '/');
$ext = DIRECTORY_SEPARATOR === '\\' ? '.exe' : '';
$tmp = sys_get_temp_dir() . '/gtsai_small_' . getmypid();
@mkdir($tmp);
$sep = ($bin !== '' ? $bin . '/' : '') . 'pdfseparate' . $ext;
$uni = ($bin !== '' ? $bin . '/' : '') . 'pdfunite' . $ext;
// Без оболочки: на Windows escapeshellarg съедает %d в шаблоне имени.
proc_close(proc_open([$sep, '-f', '1', '-l', '2', $big, $tmp . '/p%d.pdf'], [], $pp));
proc_close(proc_open([$uni, $tmp . '/p1.pdf', $tmp . '/p2.pdf', $tmp . '/small.pdf'], [], $pp));
if (is_file($tmp . '/small.pdf')) {
    check('маленький PDF (2 стр.) → целиком, как раньше', $g->call('pdfBlock', 6, 'small.pdf', $tmp . '/small.pdf') === null);
    $g->setConn(['protocol' => 'openai', 'model' => 'm']);
    $b = $g->call('pdfBlock', 6, 'small.pdf', $tmp . '/small.pdf');
    check('на OpenAI-подключении и маленький — карточкой', $b && strpos($b['text'], 'file_id=6') !== false);
} else {
    echo "SKIP маленький PDF: нет pdfseparate / pdfunite\n";
}
array_map('unlink', glob($tmp . '/*') ?: []);
@rmdir($tmp);

// --- загрузка кусками ---------------------------------------------------------------
$data = random_bytes(2500000);
$chunk = 900 * 1024;
$total = (int)ceil(strlen($data) / $chunk);
$id = 'test' . bin2hex(random_bytes(6));
$res = null;
for ($i = 0; $i < $total; $i++) {
    $f = tempnam(sys_get_temp_dir(), 'chk');
    file_put_contents($f, substr($data, $i * $chunk, $chunk));
    $res = $g->call('uploadChunk', ['upload_id' => $id, 'chunk_index' => $i, 'chunk_total' => $total,
        'file_size' => strlen($data), 'file_name' => 'x.bin'], ['tmp_name' => $f, 'name' => 'blob'], 100 * 1048576);
    @unlink($f);
}
check('куски собраны байт в байт', isset($res['tmp_name']) && md5_file($res['tmp_name']) === md5($data), $total . ' кусков');
if (isset($res['tmp_name'])) @unlink($res['tmp_name']);
$f = tempnam(sys_get_temp_dir(), 'chk');
file_put_contents($f, 'x');
$r = $g->call('uploadChunk', ['upload_id' => 'test' . bin2hex(random_bytes(6)), 'chunk_index' => 1, 'chunk_total' => 3],
    ['tmp_name' => $f, 'name' => 'blob'], 100 * 1048576);
@unlink($f);
check('кусок вне очереди — ошибка', isset($r['success']) && !$r['success']);

// Кэш теста убираем.
$rm = function ($d) use (&$rm) { foreach ((array)glob($d . '/*') as $x) is_dir($x) ? $rm($x) : @unlink($x); @rmdir($d); };
$rm(rtrim($cache, '/'));

echo $fail ? "\nПровалено: $fail\n" : "\nВсё прошло\n";
exit($fail ? 1 : 0);
