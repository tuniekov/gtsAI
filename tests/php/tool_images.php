<?php
/**
 * Картинки из ответа инструмента (контракт ai_images) и данные страницы.
 *  - {data, mime} → блок изображения; ai_images из JSON убирается;
 *  - большая картинка ужимается до TOOL_IMAGE_SIDE по длинной стороне;
 *  - не картинка → images_error, а не падение; больше TOOL_IMAGES_MAX — «показаны первые»;
 *  - {svg} → PNG, если на сервере есть rsvg-convert или Imagick с SVG; иначе внятная ошибка;
 *  - ход для истории — без картинок, с пометкой;
 *  - Anthropic: данные страницы вторым блоком system; OpenAI: картинки из tool_result — сообщением user;
 *  - pageContext: пустое без настройки и без allow_gtsapi.
 *
 * Запуск: php tests/php/tool_images.php   (сайт — MODX_ROOT, по умолчанию дев vk-24)
 */
define('MODX_API_MODE', true);
require (getenv('MODX_ROOT') ?: 'V:/OSPanel/home/modx.pl/public') . '/index.php';
$modx->setLogLevel(modX::LOG_LEVEL_FATAL);

$src = dirname(__DIR__, 2) . '/core/components/gtsai/';
require_once $src . 'model/gtsai.class.php';

class gtsAITest extends gtsAI
{
    public function call($method, ...$args) { return $this->$method(...$args); }
    public function pull(&$r) { return $this->pullImages($r); }
    public function setSetting(array $s) { $this->setting = $s; }
}

$fail = 0;
function check($name, $ok, $extra = '')
{
    global $fail;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . ($extra !== '' ? '  [' . $extra . ']' : '') . "\n";
    if (!$ok) $fail++;
}
function png($w, $h, $compression = -1)
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 200, 30, 30));
    ob_start(); imagepng($im, null, $compression); imagedestroy($im);
    return ob_get_clean();
}

$modx->user = $modx->getObject('modUser', ['username' => 'ai']);
$g = new gtsAITest($modx, ['classesPath' => $src . 'classes/']);
require_once $src . 'classes/providers/anthropic.class.php';
require_once $src . 'classes/providers/openai.class.php';

// --- data + mime ---------------------------------------------------------
$probe = new class($modx, ['classesPath' => $src . 'classes/']) extends gtsAITest {
    protected function needBridge($rollback = false) {}
    protected function runAction(array $input, array $scope = []) { return $input; }
};
$large = base64_encode(png(128, 128, 0));
$r = $probe->call('runTool', 'run_action', ['product_id' => 929, 'ai_images' => [['mime' => 'image/png', 'data' => $large]]], []);
$b = $probe->pull($r);
check('run_action: PNG больше 40 КБ проходит отдельно от текста', strlen($large) > 40000
    && ($b[1]['type'] ?? '') === 'image' && $probe->call('capResult', $r) === ['product_id' => 929]);
check('лимит текста сохранён', isset($probe->call('capResult', ['text' => $large])['error']));

$r = ['product_id' => 1, 'ai_images' => [['name' => 'чертёж', 'mime' => 'image/png', 'data' => base64_encode(png(40, 30))]]];
$b = $g->pull($r);
check('картинка → блок image, перед ней подпись', count($b) === 2 && $b[0]['text'] === 'Картинка: чертёж'
    && $b[1]['type'] === 'image' && $b[1]['source']['media_type'] === 'image/png');
check('ai_images убран из ответа', !isset($r['ai_images']) && $r['product_id'] === 1);

$r = ['ai_images' => [['name' => 'большая', 'mime' => 'image/png', 'data' => base64_encode(png(3000, 1000))]]];
$b = $g->pull($r);
$size = getimagesizefromstring(base64_decode($b[1]['source']['data']));
check('большая ужата по длинной стороне до ' . gtsAI::TOOL_IMAGE_SIDE, $size[0] === gtsAI::TOOL_IMAGE_SIDE
    && abs($size[1] - round(1000 * gtsAI::TOOL_IMAGE_SIDE / 3000)) <= 1, $size[0] . '×' . $size[1]);

$r = ['ai_images' => [['name' => 'текст', 'mime' => 'text/plain', 'data' => base64_encode('hello')]]];
$b = $g->pull($r);
check('не картинка → images_error, без блоков', !$b && strpos($r['images_error'], 'текст') !== false);

$five = array_fill(0, 5, ['name' => 'x', 'mime' => 'image/png', 'data' => base64_encode(png(10, 10))]);
$r = ['ai_images' => $five];
$b = $g->pull($r);
check('больше ' . gtsAI::TOOL_IMAGES_MAX . ' — показаны первые', count($b) === 2 * gtsAI::TOOL_IMAGES_MAX
    && strpos($r['images_error'], 'показаны первые 4 из 5') !== false);

// --- svg ------------------------------------------------------------------
$svg = '<svg xmlns="http://www.w3.org/2000/svg" width="340" height="230" viewBox="0 0 340 230">'
    . '<rect x="10" y="10" width="100" height="60" fill="none" stroke="#000"/><text x="20" y="100">A1</text></svg>';
$r = ['ai_images' => [['name' => 'эскиз', 'svg' => $svg]]];
$b = $g->pull($r);
if ($b) {
    $s = getimagesizefromstring(base64_decode($b[1]['source']['data']));
    check('SVG → PNG 1200 в ширину с пропорциями viewBox', $b[1]['source']['media_type'] === 'image/png'
        && $s[0] === 1200 && abs($s[1] - 812) <= 1, $s[0] . '×' . $s[1]);
} else {
    check('без рендерера SVG — внятная ошибка (на этом сервере рендера нет)',
        strpos($r['images_error'] ?? '', 'rsvg-convert') !== false, $r['images_error'] ?? '');
}

// --- ход для истории --------------------------------------------------------
$turn = [
    ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'run_action', 'input' => []]]],
    ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => [
        ['type' => 'text', 'text' => '{"ok":1}'],
        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'AAAA']],
    ]]]],
];
$t = $g->call('turnWithoutImages', $turn);
$json = json_encode($t, JSON_UNESCAPED_UNICODE);
check('ход для истории — без base64, с пометкой', strpos($json, 'AAAA') === false
    && strpos($json, 'картинка была показана') !== false && strpos($json, '{\"ok\":1}') !== false);

// --- провайдеры -------------------------------------------------------------
$a = new gtsAIProviderAnthropic(['base_url' => 'x', 'api_key' => 'k', 'model' => 'm']);
$body = $a->body(['model' => 'm', 'system' => 'SYS', 'system_context' => 'CTX', 'messages' => [['role' => 'user', 'content' => 'q']]]);
check('Anthropic: данные страницы вторым блоком system с точкой кэша', count($body['system']) === 2
    && $body['system'][1]['text'] === 'CTX' && isset($body['system'][1]['cache_control']));
$body = $a->body(['model' => 'm', 'system' => 'SYS', 'messages' => [['role' => 'user', 'content' => 'q']]]);
check('Anthropic: без данных страницы — один блок', count($body['system']) === 1);

$o = new gtsAIProviderOpenAI(['base_url' => 'x', 'api_key' => 'k', 'model' => 'm']);
$body = $o->body(['model' => 'm', 'system' => 'SYS', 'system_context' => 'CTX', 'messages' => array_merge(
    [['role' => 'user', 'content' => 'q']], $turn)]);
$m = $body['messages'];
check('OpenAI: данные страницы в system', $m[0]['content'] === "SYS\n\nCTX");
$last = end($m);
$tool = $m[count($m) - 2];
check('OpenAI: tool — текст, картинки — следом сообщением user', $tool['role'] === 'tool' && $tool['content'] === '{"ok":1}'
    && $last['role'] === 'user' && $last['content'][1]['type'] === 'image_url'
    && $last['content'][1]['image_url']['url'] === 'data:image/png;base64,AAAA');

// --- pageContext ------------------------------------------------------------
$g->setSetting(['name' => 'x', 'allow_gtsapi' => 1, 'context_action' => '']);
check('без действия контекста — пусто', $g->call('pageContext', ['raschet_id' => 1]) === '');
$g->setSetting(['name' => 'x', 'allow_gtsapi' => 0, 'context_action' => 'gsProduct:gtsshop/ai_raschet_context']);
check('без allow_gtsapi — пусто', $g->call('pageContext', ['raschet_id' => 1]) === '');

echo $fail ? "\nПровалено: $fail\n" : "\nВсё прошло\n";
exit($fail ? 1 : 0);
