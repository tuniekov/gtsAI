<?php
// CLI only. All calculation and log tables are shadowed on this connection.
if (PHP_SAPI !== 'cli' || !is_file(__DIR__.'/../../../index.php')) exit(1);
$root = realpath(__DIR__.'/../../..');
if (basename(dirname($root)) !== 'modx28.loc') exit(1);
define('MODX_API_MODE', true);
require $root.'/index.php';
require_once MODX_CORE_PATH.'components/gtsai/classes/bridge.class.php';
function verifyComposition($condition, $label) {
    if (!$condition) throw new RuntimeException($label);
}
$user = $modx->getObject('modUser', ['username'=>'ai','active'=>1,'sudo'=>0]);
verifyComposition($user && $user->passwordMatches(getenv('AI_PASSWORD')), 'local login');
$modx->user = $user;
$modx->user->addSessionContext('web');
$_SESSION['gtsshop']['autoraschet'] = in_array('--auto', $argv, true);
$modx->addPackage('gtsshop', MODX_CORE_PATH.'components/gtsshop/model/');
$bridge = new gtsAIBridge($modx, ['write'=>true]);
$sample = $modx->query('SELECT product_id FROM '.$modx->getTableName('gsRaschetProduct').' WHERE product_type_id=3 AND calculated=1 GROUP BY product_id ORDER BY COUNT(*) DESC LIMIT 1')->fetchColumn();
verifyComposition(parse_url($modx->getOption('gtsshop_service_url'), PHP_URL_HOST) === 'gtsshop-server.loc', 'local calculator');
foreach (['gsRaschet','gsRaschetProduct','gsRaschetProductDop','gsRaschetProductMat','gsRaschetProductFixParam','gtsAPILog'] as $class) {
    $table = $modx->getTableName($class);
    $ddl = $modx->query("SHOW CREATE TABLE $table")->fetchColumn(1);
    verifyComposition(strpos($ddl, 'CREATE TABLE ') === 0, $class);
    verifyComposition($modx->exec('CREATE TEMPORARY '.substr($ddl, 7)) !== false, $class);
}
$calc = $modx->getTableName('gsRaschet');
$products = $modx->getTableName('gsRaschetProduct');
verifyComposition($modx->exec("INSERT INTO $calc (id,block) VALUES (71001,0),(71002,1)") === 2, 'fixture');
$catalog = (int)$sample;
$parent = in_array('--child',$argv,true) ? 81004 : 0;
verifyComposition($modx->exec("INSERT INTO $products (id,raschet_id,product_type_id,parent_id,parent_id0,product_id,`count`,fixed,is_maked,changed) VALUES (81001,71001,1,0,0,1,1,1,1,0),(81002,71001,3,$parent,$parent,$catalog,1,1,1,0),(81003,71002,3,0,0,$catalog,1,1,1,0),(81004,71001,3,0,0,$catalog,1,1,1,0)") === 4, 'rows');
$scope = ['raschet_id'=>71001];
$table = 'gsRaschetProduct';
$save = 'gtsshop/ai_composition_save';
$read = function () use ($bridge,$scope,$table) {
    $resp = $bridge->readAction($table,'gtsshop/ai_composition',['raschet_product_id'=>81002],$scope);
    verifyComposition(!empty($resp['success']), 'read: '.($resp['message'] ?? ''));
    return $resp['data'];
};
$batch = 'ai'.date('YmdHis').bin2hex(random_bytes(4));
$mat = ['kind'=>'material','material_id'=>(int)$modx->getObject('gsMaterial',['price:>'=>0])->get('id'),'count'=>2];
$job = ['kind'=>'naryad','naryad_id'=>(int)$modx->getObject('gsNaryad',['id:>'=>0])->get('id'),'time'=>10,'price'=>50,'fullname'=>'Test'];
foreach ([[81001,$job,$scope],[81003,$mat,$scope],[81003,$mat,['raschet_id'=>71002]]] as list($id,$row,$s)) {
    verifyComposition(empty($bridge->writeRow($table,$save,['raschet_product_id'=>$id]+$row,$batch,$s)['success']), 'forbidden');
}
$read();
foreach ([$mat,$job] as $row) {
    $resp = $bridge->writeRow($table,$save,['raschet_product_id'=>81002]+$row,$batch,$scope);
    verifyComposition(!empty($resp['success']), 'save: '.($resp['message'] ?? ''));
}
$data = $read();
verifyComposition(count($data['dop_mats']) === 1 && count($data['naryads']) === 1, 'composition');
$item = reset($data['dop_mats']);
$change = ['raschet_product_id'=>81002,'item_id'=>$item['id'],'kind'=>'material','count'=>4,'expected_item'=>$item];
$resp = $bridge->writeRow($table,$save,$change,$batch,$scope);
verifyComposition(!empty($resp['success']), 'update: '.($resp['message'] ?? ''));
verifyComposition(empty($bridge->writeRow($table,$save,$change,$batch,$scope)['success']), 'stale');
$bridge->allowRollback();
$logs = $bridge->batchLog($batch);
verifyComposition(count($logs) === 3, 'batch log');
foreach ($logs as $log) {
    $resp = $bridge->undoService($log);
    verifyComposition(!empty($resp['success']), 'undo: '.($resp['message'] ?? ''));
}
$data = $read();
verifyComposition(empty($data['dop_mats']) && empty($data['naryads']), 'restore');
echo "composition dev OK\n";
