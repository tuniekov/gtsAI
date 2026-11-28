<?php
/**
 * Токен CSRF и кнопка «Обновить список моделей».
 *  - токен не хранится в сессии ($_SESSION['gtsai_csrf'] не пишется), одинаков в одной сессии и у одного
 *    пользователя, другой у другой сессии и у другого пользователя;
 *  - handleRequest('refresh_models'): не администратор — отказ; несуществующее подключение — ошибка;
 *    подключение с ключом — список моделей у провайдера и тот же кэш, что читает чат (/gtsai/models);
 *  - неизвестное действие — ошибка.
 * Сеть: один запрос списка моделей к провайдеру (бесплатно), если у подключения есть ключ.
 *
 * Запуск: php tests/php/csrf_models.php   (MODX_ROOT, по умолчанию дев vk-24)
 */
define('MODX_API_MODE', true);
require (getenv('MODX_ROOT') ?: 'V:/OSPanel/home/modx.pl/public') . '/index.php';
$modx->setLogLevel(modX::LOG_LEVEL_FATAL);

$src = dirname(__DIR__, 2) . '/core/components/gtsai/';
require_once $src . 'model/gtsai.class.php';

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

$ai = $modx->getObject('modUser', ['username' => 'ai']);
$modx->user = $ai;
$g = new gtsAITest($modx, ['classesPath' => $src . 'classes/']);

// --- токен ----------------------------------------------------------------
@session_start();
$_SESSION = [];
$t1 = $g->csrfToken();
$t2 = $g->csrfToken();
check('токен стабилен в сессии и не пишется в неё', $t1 === $t2 && strlen($t1) === 64 && !isset($_SESSION['gtsai_csrf']));
session_write_close();
session_id('gtsaitest' . mt_rand());
@session_start();
check('другая сессия — другой токен', $g->csrfToken() !== $t1);
$other = $modx->getObject('modUser', ['id:!=' => $ai->id]);
$modx->user = $other;
$t3 = $g->csrfToken();
$modx->user = $ai;
check('другой пользователь — другой токен', $t3 !== $g->csrfToken());

// --- refresh_models ---------------------------------------------------------
$plain = null;
$q = $modx->newQuery('modUser', ['active' => 1, 'id:!=' => $ai->id]);
$q->limit(200);
foreach ($modx->getIterator('modUser', $q) as $u) if (!$u->isMember(['Administrator'])) { $plain = $u; break; }
$conn = $modx->getObject('gtsAIConn', ['active' => 1]);

if ($plain) {
    $modx->user = $plain;
    $r = $g->handleRequest('refresh_models', ['id' => $conn ? $conn->id : 1]);
    $modx->user = $ai;
    check('не администратор — отказ', !$r['success'] && $r['message'] === 'Доступ запрещен');
}
check('нет подключения — ошибка', !$g->handleRequest('refresh_models', ['id' => 999999])['success']);
check('неизвестное действие — ошибка', !$g->handleRequest('nope', [])['success']);

if ($conn && trim((string)$conn->get('api_key')) !== '') {
    $r = $g->handleRequest('refresh_models', ['id' => $conn->id]);
    check('список моделей у провайдера', $r['success'] && count($r['models']) > 0, mb_substr($r['message'], 0, 100));
    $g->setConn($conn->toArray());
    $cache = $modx->cacheManager->get($g->call('modelsCacheKey'), ['cache_prefix' => 'gtsai/']);
    check('лёг в кэш, который читает чат', is_array($cache) && count($cache) === count($r['models']));
} else {
    echo "SKIP провайдер: у активного подключения нет ключа\n";
}

echo $fail ? "\nПровалено: $fail\n" : "\nВсё прошло\n";
exit($fail ? 1 : 0);
