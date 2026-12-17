<?php
require_once __DIR__ . '/../core/components/gtsai/classes/bridge.class.php';

class ChildBridgeTest extends gtsAIBridge
{
    public $writes = [];

    public function __construct()
    {
        $this->modx = new class {
            public function getObject($class, $where) { return $this; }
            public function get($key) {
                return $key === 'properties'
                    ? '{"table_tree":{"parentIdField":"parent_id","aiChildInsertScope":"raschet_id"}}'
                    : 'gsRaschetProduct';
            }
            public function getFields($class) { return ['raschet_id' => 0]; }
        };
    }

    public function call($table, $action, array $request = [])
    {
        if (($request['filters']['raschet_id']['value'] ?? null) !== 7) throw new Exception('scope');
        if ($action === 'read') {
            $id = $request['ids'][0] ?? 0;
            $rows = [10 => ['id'=>10, 'raschet_id'=>7, 'parent_id'=>0],
                     11 => ['id'=>11, 'raschet_id'=>7, 'parent_id'=>10],
                     12 => ['id'=>12, 'raschet_id'=>8, 'parent_id'=>0]];
            return ['success'=>true, 'data'=>['rows'=>isset($rows[$id]) ? [$rows[$id]] : []]];
        }
        $this->writes[] = $request['parent_id'] ?? 0;
        return ['success'=>true];
    }
}

$bridge = new ChildBridgeTest();
foreach ([0, 10, '11', 12, 99, -1, 'bad', null] as $parent) {
    $result = $bridge->writeRow('gsRaschetProduct', 'insert', ['parent_id'=>$parent, 'product_id'=>5], 'batch', ['raschet_id'=>7]);
    if ($result['success'] !== in_array($parent, [0, 10, '11'], true)) throw new Exception('parent validation');
}
$bridge->writeRow('gsRaschetProduct', 'insert', ['parent_id'=>10], 'batch');
$bridge->writeRow('gsRaschetProduct', 'insert', ['filters'=>['parent_id'=>12]], 'batch', ['raschet_id'=>7]);
if ($bridge->writes !== [0, 10, 11]) throw new Exception('unexpected writes');
echo "child insert OK\n";
