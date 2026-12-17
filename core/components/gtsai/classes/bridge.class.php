<?php

/**
 * Мост gtsAI → gtsAPI.
 *
 * Принцип: ИИ ходит за данными ТЕМ ЖЕ путём, что менеджер мышкой, — через
 * обычный CRUD gtsAPI. Отсюда бесплатно получаем права, триггеры, пересчёт и
 * лог. Своего доступа к базе у ИИ нет.
 *
 * Сужение по сравнению с человеком — в gtsAPI (table.class.php::checkAIAccess),
 * включается флагом config.ai_mode, который ставит этот мост:
 *   - таблица должна быть помечена `ai = 1`;
 *   - действие должно быть помечено в конфиге таблицы: actions: { update:
 *     {'ai': 1} }. Нет пометки — нет действия, даже если у юзера права есть;
 *   - у чата должен стоять общий рубильник записи (allow_write);
 *   - вызов «пакет/метод» вдобавок обязан быть объявлен в actions таблицы.
 */
class gtsAIBridge
{
    /** @var modX */
    protected $modx;

    /** @var gtsAPI свежий экземпляр, чтобы флаг ai_mode не протёк в обычные запросы */
    protected $api;

    /**
     * @var array рубильники уровня чата: write (запись вообще) и rollback.
     * ЧТО именно можно — решает конфиг таблицы: actions: { update: {'ai': 1} }.
     */
    protected $mode = [];

    private $serviceActions = [];

    // Скрытые действия не всегда возвращаются в options. Берём правила сервера,
    // а права текущего пользователя при вызове повторно проверяет gtsAPI.
    public function services($table)
    {
        if (isset($this->serviceActions[$table])) return $this->serviceActions[$table];
        $obj = $this->modx->getObject('gtsAPITable', ['table'=>$table, 'active'=>1, 'ai'=>1]);
        if (!$obj) return [];
        $p = json_decode($obj->get('properties'), true);
        $out = [];
        foreach (['actions', 'hide_actions'] as $key) {
            foreach (($p[$key] ?? []) as $name => $cfg) {
                $action = $cfg['action'] ?? $name;
                if (!empty($cfg['ai']) && strpos($action, '/') !== false) $out[$action] = $cfg;
            }
        }
        return $this->serviceActions[$table] = $out;
    }

    public function readAction($table, $action, array $params, array $scope)
    {
        $cfg = $this->services($table)[$action] ?? [];
        if (empty($cfg['ai_read'])) return ['success'=>false, 'message'=>'run_action только для чтения. Для записи используй write_rows.'];
        if (!empty($cfg['ai_scope']) && empty($scope[$cfg['ai_scope']])) {
            return ['success'=>false, 'message'=>'Открой нужную страницу для работы с её данными.'];
        }
        return $this->call($table, $action, $scope + $params);
    }

    public function __construct(modX &$modx, array $mode = [])
    {
        $this->modx = &$modx;
        $this->mode = array_merge(['write' => false, 'rollback' => false], $mode);

        $corePath = MODX_CORE_PATH . 'components/gtsapi/';
        require_once $corePath . 'model/gtsapi.class.php';
        $this->api = new gtsAPI($this->modx, ['ai_mode' => $this->mode]);
    }

    /**
     * Разрешить откат на уже созданном мосте. Отдельно от записи: откат
     * инициирует пользователь кнопкой, модель этого действия не получает.
     */
    public function allowRollback()
    {
        $this->mode['rollback'] = true;
        $this->api->config['ai_mode'] = $this->mode;
    }

    /**
     * Таблицы, которые видит ИИ И видит текущий пользователь.
     * Проверка прав повторяет gtsAPI::checkPermissions на уровне таблицы —
     * сам запрос её всё равно сделает ещё раз, здесь это нужно только чтобы не
     * показывать модели то, чего она не откроет.
     */
    public function listTables()
    {
        $c = $this->modx->newQuery('gtsAPITable');
        $c->where(['ai' => 1, 'active' => 1]);
        // ⚠️ Без sortby('table'): `table` — зарезервированное слово MySQL, а xPDO
        // в sortby его не экранирует. Получается «ORDER BY table ASC», запрос
        // падает МОЛЧА и коллекция приходит пустой. Сортируем в PHP.

        $rows = [];
        foreach ($this->modx->getCollection('gtsAPITable', $c) as $obj) {
            $rule = $obj->toArray();
            if (!$this->userCanTable($rule)) continue;
            $rows[] = [
                'table'       => $rule['table'],
                'description' => (string)$rule['description'],
            ];
        }
        usort($rows, function ($a, $b) {
            return strcmp($a['table'], $b['table']);
        });
        return $rows;
    }

    protected function userCanTable(array $rule)
    {
        if (!empty($rule['authenticated']) && !($this->modx->user->id > 0)) return false;
        if (!empty($rule['groups'])) {
            $groups = array_map('trim', explode(',', $rule['groups']));
            if (!$this->modx->user->isMember($groups)) return false;
        }
        if (!empty($rule['permissions'])) {
            foreach (array_map('trim', explode(',', $rule['permissions'])) as $pm) {
                if (!$this->modx->hasPermission($pm)) return false;
            }
        }
        return true;
    }

    /**
     * Конфиг таблицы: поля, фильтры, действия, лимит.
     *
     * Берётся действием options — тем же, которым конфиг получает интерфейс.
     * Руками ничего не описываем: что умеет таблица, уже описано в gtsAPI, и
     * ИИ видит ровно то же, что видит менеджер.
     */
    public function tableConfig($table)
    {
        $resp = $this->call($table, 'options', ['limit' => 1]);
        if (!$resp['success']) return $resp;

        $data = isset($resp['data']) && is_array($resp['data']) ? $resp['data'] : [];

        $fields = [];
        foreach ((array)(isset($data['fields']) ? $data['fields'] : []) as $name => $f) {
            $one = [];
            foreach (['label', 'type', 'table', 'readonly', 'field', 'FractionDigits'] as $k) {
                if (isset($f[$k]) && $f[$k] !== '') $one[$k] = $f[$k];
            }
            // select-поля: без списка значений модель не знает, что можно ставить.
            if (isset($f['select_data'])) $one['select_data'] = $f['select_data'];
            $fields[$name] = $one;
        }

        // Какие действия ИИ реально доступны — видно по пометке ai в конфиге.
        $actions = [];
        foreach ((array)(isset($data['actions']) ? $data['actions'] : []) as $name => $cfg) {
            if (!is_array($cfg)) continue;
            $actions[$name] = !empty($cfg['ai']);
        }
        foreach ($this->services($table) as $name => $cfg) {
            if (empty($cfg['ai_undo'])) $actions[$name] = true;
        }

        return [
            'success'  => true,
            'table'    => $table,
            'fields'   => $fields,
            'filters'  => isset($data['filters']) ? $data['filters'] : null,
            'actions'  => $actions,
            'limit'    => isset($data['limit']) ? $data['limit'] : null,
        ];
    }

    /**
     * Чтение строк — СКВОЗНОЙ проброс запроса в gtsAPI.
     *
     * Принимаем тот же запрос, что шлёт интерфейс: filters (с matchMode и
     * constraints), sortField/sortOrder, multiSortMeta, limit, offset, ids.
     * Свой узкий набор параметров тут не нужен — у таблицы уже есть контракт,
     * и переписывать его половинками значит каждый раз чего-то недодать
     * (так потерялись сначала total, потом сортировка).
     *
     * Сервер добавляет от себя только три вещи: область работы, потолок
     * лимита и подсчёт общего количества.
     */
    public function read($table, array $request, array $scope = [], array $fields = [], $action = 'read')
    {
        // autocomplete — тот же поиск по названию, которым пользуется
        // интерфейс: одна строка запроса вместо перебора каталога страницами.
        $action = $action === 'autocomplete' ? 'autocomplete' : 'read';
        $limit = isset($request['limit']) ? (int)$request['limit'] : 20;
        $request['limit'] = max(1, min($limit, 50));
        $request['offset'] = isset($request['offset']) ? max(0, (int)$request['offset']) : 0;
        // Общее количество нужно всегда: без него модель не знает, поместилась
        // выборка или надо листать, и начинает перебирать таблицу вслепую.
        $request['setTotal'] = 1;

        $filters = isset($request['filters']) && is_array($request['filters']) ? $request['filters'] : [];
        // Триггеры доступа читают filters[field].value до разбора фильтров gtsAPI.
        foreach ($this->scopeFor($table, $scope) as $key => $value) {
            $filters[$key] = ['value' => $value, 'matchMode' => 'equals'];
        }
        $request['filters'] = $filters;

        $resp = $this->call($table, $action, $request);
        if (!$resp['success']) return $resp;

        $data = isset($resp['data']) && is_array($resp['data']) ? $resp['data'] : [];
        // У автокомплита ответ приходит списком подсказок, а не rows.
        $rows = isset($data['rows']) ? $data['rows'] : (isset($data['results']) ? $data['results'] : (is_array($data) && isset($data[0]) ? $data : []));

        // Просили конкретные колонки — остальные не тащим в контекст.
        if ($fields && $rows) {
            $keep = array_fill_keys($fields, true);
            $keep['id'] = true;
            foreach ($rows as $i => $row) {
                $rows[$i] = array_intersect_key((array)$row, $keep);
            }
        }

        return [
            'success' => true,
            'total'   => isset($data['total']) ? (int)$data['total'] : null,
            'offset'  => $request['offset'],
            'rows'    => $rows,
        ];
    }

    /**
     * Пишущее действие над строкой — СКВОЗНОЙ проброс в gtsAPI.
     *
     * Никаких своих «функций записи»: действие называется так же, как в конфиге
     * таблицы (update, create, insert, пакет/метод), а payload повторяет то,
     * что шлёт интерфейс. Контракт уже описан в gtsAPI, и половинить его
     * нельзя — иначе каждый раз чего-то недостаёт.
     *
     * $batchId уходит в gtsAPILog и склеивает N правок одного жеста: по нему
     * потом откатывается всё разом, а не построчно.
     */
    public function writeRow($table, $action, array $row, $batchId, array $scope = [])
    {
        $request = $row;

        if (strpos($action, '/') !== false) {
            $cfg = $this->services($table)[$action] ?? [];
            if (!$cfg || !empty($cfg['ai_read']) || !empty($cfg['ai_undo'])) {
                return ['success'=>false, 'message'=>'Действие недоступно для записи.'];
            }
            if (!empty($cfg['ai_scope']) && empty($scope[$cfg['ai_scope']])) {
                return ['success'=>false, 'message'=>'Не задана область записи.'];
            }
            return $this->call($table, $action, ['batch_id'=>$batchId] + $scope + $row);
        }

        // ⚠️ Область работы уходит ФИЛЬТРАМИ, а не обычным полем.
        // Так её передаёт интерфейс, и из фильтров gtsAPI берёт значения по
        // умолчанию при создании (addDefaultFields). Полем она отсеивалась
        // защитой от массового присвоения: строка создавалась с raschet_id = 0,
        // и пересчёт падал с «Не найден расчет 0».
        $tree = [];
        $scopeFields = $this->scopeFor($table, $scope, $tree);
        if (!empty($tree['aiChildInsertScope']) && $action === 'update' && array_key_exists($tree['parentIdField'], $request)) {
            return ['success' => false, 'message' => 'При правке не передавай поле родителя.'];
        }
        if (!empty($tree['aiChildInsertScope']) && in_array($action, ['insert', 'create', 'insert_child'], true)) {
            $field = $tree['parentIdField'];
            $key = $tree['aiChildInsertScope'];
            // Контекст создания задают только страница и явное поле родителя.
            if (!empty($request['filters']) || isset($request['id'])) {
                return ['success' => false, 'message' => "Для добавления передай поля без id и filters, родителя укажи в {$field}."];
            }
            $parent = array_key_exists($field, $request) ? $request[$field] : 0;
            if ((!is_int($parent) && !is_string($parent)) || filter_var($parent, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
                return ['success' => false, 'message' => "Некорректный {$field}."];
            }
            if ($action === 'insert_child' || ($parent && $action !== 'insert')) {
                return ['success' => false, 'message' => "Для дочерней строки используй insert с {$field}."];
            }
            if ($parent) {
                // Проверяем при применении: за время подтверждения родителя могли удалить.
                $snap = !empty($scopeFields[$key]) ? $this->rowSnapshot($table, $parent, [$key], $scope) : null;
                if (!$snap || (int)($snap[$key] ?? 0) !== (int)$scopeFields[$key]) {
                    return ['success' => false, 'message' => 'Родительская строка недоступна в текущей области.'];
                }
                $request[$field] = (int)$parent;
            }
        }
        if ($scopeFields) {
            $filters = isset($request['filters']) && is_array($request['filters']) ? $request['filters'] : [];
            foreach ($scopeFields as $key => $value) {
                $filters[$key] = ['value' => $value, 'matchMode' => 'equals'];
            }
            $request['filters'] = $filters;
        }

        $request['batch_id'] = $batchId;
        return $this->call($table, $action, $request);
    }

    /**
     * Текущие значения строки — нужны, чтобы показать «было → стало».
     *
     * ⚠️ Область работы обязательна. Строки расчёта без raschet_id не читаются
     * вовсе (так устроена защита gtsShop), и снимок приходил пустым — правка
     * отменялась с сообщением «строка недоступна», хотя строка на месте.
     */
    public function rowSnapshot($table, $id, array $fields = [], array $scope = [])
    {
        // Только ids снимает фильтр корня table_tree; область страницы остаётся.
        $resp = $this->read($table, ['ids' => [(int)$id], 'limit' => 1], $scope, $fields);
        if (!$resp['success'] || (int)($resp['rows'][0]['id'] ?? 0) !== (int)$id) return null;
        return (array)$resp['rows'][0];
    }

    /**
     * Записи лога одного пакета правок, новые первыми.
     * Порядок важен: откатывать надо в обратную сторону, иначе две правки
     * одной строки развернутся не туда.
     */
    public function batchLog($batchId)
    {
        $c = $this->modx->newQuery('gtsAPILog');
        $c->where(['batch_id' => $batchId]);
        $c->sortby('id', 'DESC');

        $rows = [];
        foreach ($this->modx->getCollection('gtsAPILog', $c) as $obj) {
            $rows[] = $obj->toArray();
        }
        return $rows;
    }

    /** Откат одной записи лога к состоянию «до правки». */
    public function restoreVersion($table, $versionId)
    {
        return $this->call($table, 'restore_version', ['version_id' => (int)$versionId]);
    }

    public function undoService(array $log)
    {
        if (!empty($this->mode['rollback'])) {
            foreach ($this->services($log['log_table']) as $action => $cfg) {
                if (!empty($cfg['ai_undo']) && $cfg['ai_undo'] === $log['log_action']) {
                    return $this->call($log['log_table'], $action, ['version_id'=>(int)$log['id']]);
                }
            }
        }
        return ['success'=>false, 'message'=>'Для этой операции не настроена отмена.'];
    }

    /**
     * Удалить строку, которую ИИ только что создал.
     *
     * Это действие ШЛЮЗА, а не модели: созданную строку нечем вернуть через
     * restore_version (он правит существующую), поэтому откат создания — это
     * удаление ровно того id, который записан в логе этого же пакета.
     */
    public function deleteRow($table, $id)
    {
        return $this->call($table, 'delete', ['id' => (int)$id, 'ids' => (string)(int)$id]);
    }

    /**
     * Область работы, которую задаёт сервер (например raschet_id открытой
     * страницы). Применяется только к таблицам, у которых такое поле есть, —
     * иначе фильтр по чужому полю уронил бы запрос. Модель эти значения не
     * передаёт и перебить не может: они приходят из GET страницы.
     */
    protected function scopeFor($table, array $scope, &$tree = null)
    {
        if (!$scope && $tree === null) return [];

        $obj = $this->modx->getObject('gtsAPITable', ['table' => $table, 'active' => 1]);
        if (!$obj) return [];
        if ($tree !== null) {
            $properties = json_decode($obj->get('properties'), true);
            $tree = $properties['table_tree'] ?? [];
        }
        if (!$scope) return [];
        $class = $obj->get('class') ? $obj->get('class') : $obj->get('table');

        $fields = $this->modx->getFields($class);
        if (!is_array($fields)) return [];

        $out = [];
        foreach ($scope as $k => $v) {
            if (array_key_exists($k, $fields)) $out[$k] = $v;
        }
        return $out;
    }

    /** Вызов gtsAPI так, будто пришёл обычный запрос на /api/{table}. */
    public function call($table, $action, array $request = [])
    {
        $request['api_action'] = $action;
        $uri = ['', 'api', $table];

        try {
            $resp = $this->api->route($uri, 'POST', $request);
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, '[gtsAI bridge] ' . $e->getMessage());
            return ['success' => false, 'message' => 'Ошибка обращения к данным: ' . $e->getMessage()];
        }
        if (!is_array($resp)) return ['success' => false, 'message' => 'Пустой ответ gtsAPI'];
        return $resp;
    }
}
