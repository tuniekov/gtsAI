<?php
// Pipe the gsRaschetProduct properties from the package config to stdin.
require_once __DIR__.'/../core/components/gtsai/classes/bridge.class.php';
require_once __DIR__.'/../core/components/gtsai/model/gtsai.class.php';

function checkComposition($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
}

class CompositionBridgeTest extends gtsAIBridge {
    public $writes = [];
    public function __construct() {
        $this->modx = new class {
            public function getObject($class, $where) { return $this; }
            public function get($name) { return stream_get_contents(STDIN); }
        };
    }
    public function call($table, $action, array $request = []) {
        if ($action === 'gtsshop/ai_composition') {
            checkComposition($request['raschet_id'] === 7, 'scope read');
            return ['success'=>true, 'data'=>['dop_mats'=>[['id'=>2,'count'=>3,'material_id'=>5]]]];
        }
        $this->writes[] = [$action,$request];
        return ['success'=>true,'data'=>['id'=>9]];
    }
    public function allowRollback() { $this->mode['rollback'] = true; }
    public function batchLog($batchId) {
        return [['log_table'=>'gsRaschetProduct','log_action'=>'composition','id'=>17,'data_before'=>'{}','data_after'=>'{}']];
    }
}

class CompositionChatTest extends gtsAI {
    public $pending;
    public function __construct($bridge) {
        $this->bridge = $bridge;
        $this->setting = ['allow_write'=>1];
        $this->askConfirm = false;
        $this->config['classesPath'] = __DIR__.'/../core/components/gtsai/classes/';
    }
    protected function savePending($table, $action, array $rows, $reason, array $diff, array $scope = []) {
        $this->pending = compact('table','action','rows','scope','diff');
        return 1;
    }
    protected function sse($event, array $data = []) {}
    public function tool($name,$input,$scope = ['raschet_id'=>7]) { return $this->runTool($name,$input,$scope); }
    public function apply() { return $this->applyWrite(...array_values($this->pending)); }
    public function undo($batch) { return $this->rollbackBatch($batch); }
}

$bridge = new CompositionBridgeTest();
$chat = new CompositionChatTest($bridge);
$row = ['raschet_id'=>23,'raschet_product_id'=>9,'kind'=>'material','item_id'=>2,'count'=>4,'expected_item'=>['id'=>999]];
$input = ['table'=>'gsRaschetProduct','action'=>'gtsshop/ai_composition_save','rows'=>[$row]];
checkComposition(isset($chat->tool('run_action',$input)['error']), 'no writes via run_action');
checkComposition(isset($chat->tool('write_rows',$input,[])['error']), 'scope required');
checkComposition(isset($chat->tool('write_rows',['action'=>'gtsshop/ai_composition_undo']+$input)['error']), 'no model rollback');
checkComposition(isset($chat->tool('write_rows',$input)['status']) && !$bridge->writes, 'must confirm');
checkComposition($chat->pending['diff'][0]['was']['count'] === 3, 'old value');
$result = $chat->apply();
checkComposition($result['success'] && $bridge->writes[0][1]['expected_item']['id'] === 2, 'snapshot');
checkComposition($bridge->writes[0][1]['raschet_id'] === 7 && $bridge->writes[0][1]['batch_id'] === $result['batch_id'], 'scope write');
checkComposition($chat->undo($result['batch_id'])['restored'] === 1 && $bridge->writes[1] === ['gtsshop/ai_composition_undo',['version_id'=>17]], 'undo');
echo "composition bridge OK\n";
