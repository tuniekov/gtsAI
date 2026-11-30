<?php

/**
 * Большой PDF для модели: разбор один раз в кэш и чтение по кусочкам.
 *
 * Проект ОВ на 800 листов (46 МБ) целиком в запрос не помещается и не должен:
 * в историю чата идёт КАРТОЧКА (оглавление по страницам), а модель сама ищет
 * (find), читает страницы (pages) и смотрит лист картинкой (render), в том
 * числе увеличенный фрагмент схемы.
 *
 * Инструменты - poppler (pdfinfo, pdftotext, pdftoppm). Где взять и как
 * поставить на Windows и Linux - docs/ustanovka-pdf.md. Путь - системная
 * настройка gtsai_poppler_path (папка с программами), пусто - ищутся в PATH.
 */
class gtsAIPdf
{
    /** @var modX */
    protected $modx;

    /** @var string папка кэша разборов */
    protected $cacheDir;

    /** @var bool|null есть ли poppler (проверяется один раз) */
    protected $ok = null;

    /** Версия формата кэша: поменялся разбор - старые кэши пересобираются. */
    const INDEX_VERSION = 1;

    public function __construct(modX $modx, $cacheDir)
    {
        $this->modx = $modx;
        $this->cacheDir = rtrim($cacheDir, '/') . '/';
    }

    /* ------------------------------------------------------------------ *
     *  poppler
     * ------------------------------------------------------------------ */

    protected function bin($name)
    {
        $dir = trim((string)$this->modx->getOption('gtsai_poppler_path', null, ''));
        $exe = $name . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
        return $dir !== '' ? rtrim(str_replace('\\', '/', $dir), '/') . '/' . $exe : $exe;
    }

    /**
     * Запуск программы без оболочки (массив аргументов): имена файлов с
     * пробелами и кириллицей не надо экранировать ни на Windows, ни на Linux.
     */
    protected function run(array $cmd, &$out = null, &$err = null, $timeout = 300)
    {
        $out = '';
        $err = '';
        if (!function_exists('proc_open')) return -1;
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) return -1;
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = time() + $timeout;
        while (true) {
            $out .= (string)stream_get_contents($pipes[1]);
            $err .= (string)stream_get_contents($pipes[2]);
            $st = proc_get_status($proc);
            if (!$st['running']) break;
            if (time() > $deadline) { proc_terminate($proc); break; }
            usleep(20000);
        }
        $out .= (string)stream_get_contents($pipes[1]);
        $err .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return isset($st['exitcode']) && $st['exitcode'] !== -1 ? $st['exitcode'] : $code;
    }

    /** Есть ли poppler. Проверяем pdfinfo -v: он есть во всех сборках. */
    public function available()
    {
        if ($this->ok === null) {
            $code = $this->run([$this->bin('pdfinfo'), '-v'], $out, $err, 20);
            $this->ok = $code === 0 || stripos($out . $err, 'pdfinfo') !== false;
        }
        return $this->ok;
    }

    /* ------------------------------------------------------------------ *
     *  Разбор
     * ------------------------------------------------------------------ */

    protected function dirFor($file)
    {
        return $this->cacheDir . md5(realpath($file) . '|' . @filesize($file) . '|' . @filemtime($file)) . '/';
    }

    /**
     * Оглавление файла: страницы, форматы, подписи. Нет в кэше - разбираем.
     * null - разобрать нечем или файл битый (причина в $error).
     */
    public function index($file, &$error = '')
    {
        $dir = $this->dirFor($file);
        $meta = @json_decode((string)@file_get_contents($dir . 'meta.json'), true);
        if (is_array($meta) && ($meta['version'] ?? 0) === self::INDEX_VERSION) return $meta;

        if (!$this->available()) { $error = 'на сервере нет poppler (pdfinfo / pdftotext)'; return null; }

        // Форматы листов: pdfinfo -f 1 -l N даёт «Page N size: W x H pts (A1)».
        $this->run([$this->bin('pdfinfo'), '-f', '1', '-l', '100000', $file], $info, $err, 120);
        if (!preg_match('~^Pages:\s+(\d+)~m', $info, $m)) { $error = 'pdfinfo не прочитал файл: ' . trim($err); return null; }
        $count = (int)$m[1];
        $sizes = [];
        if (preg_match_all('~^Page\s+(\d+) size:\s+([\d.]+) x ([\d.]+) pts(?: \(([^)]+)\))?~m', $info, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $row) $sizes[(int)$row[1]] = [(float)$row[2], (float)$row[3], isset($row[4]) ? $row[4] : ''];
        }

        // Текст: -layout держит строки таблиц (позиция рядом с маркой), длинные
        // пробелы ниже сжимаем. Страницы разделены \f.
        $tmp = tempnam(sys_get_temp_dir(), 'gtsaipdf');
        $this->run([$this->bin('pdftotext'), '-q', '-enc', 'UTF-8', '-layout', $file, $tmp], $o, $err, 600);
        $raw = (string)@file_get_contents($tmp);
        @unlink($tmp);
        if ($raw === '' && $count > 0) { $error = 'pdftotext не отдал текст: ' . trim($err); }

        $chunks = explode("\f", $raw);
        $pages = [];
        $texts = [];
        for ($i = 1; $i <= $count; $i++) {
            $t = $this->clean(isset($chunks[$i - 1]) ? $chunks[$i - 1] : '');
            $texts[$i] = $t;
            $s = isset($sizes[$i]) ? $sizes[$i] : [0, 0, ''];
            $pages[$i] = [
                'w'     => $s[0],
                'h'     => $s[1],
                'f'     => $this->format($s[0], $s[1], $s[2]),
                'chars' => mb_strlen($t, 'UTF-8'),
                'label' => $this->label($t),
            ];
        }

        $meta = [
            'version' => self::INDEX_VERSION,
            'pages'   => $count,
            'size'    => (int)@filesize($file),
            'chars'   => array_sum(array_column($pages, 'chars')),
            'list'    => $pages,
        ];
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        @file_put_contents($dir . 'pages.json', json_encode($texts, JSON_UNESCAPED_UNICODE));
        @file_put_contents($dir . 'meta.json', json_encode($meta, JSON_UNESCAPED_UNICODE));
        return $meta;
    }

    /** Тексты страниц [номер => текст] из кэша (index() должен был отработать). */
    public function texts($file)
    {
        $t = @json_decode((string)@file_get_contents($this->dirFor($file) . 'pages.json'), true);
        if (!is_array($t)) {
            $this->index($file);
            $t = @json_decode((string)@file_get_contents($this->dirFor($file) . 'pages.json'), true);
        }
        $out = [];
        foreach ((array)$t as $k => $v) $out[(int)$k] = (string)$v;
        return $out;
    }

    /**
     * Чистка текста страницы.
     *  - кривая кодировка: шрифт в cp1251 без таблицы юникода даёт «Ïåðåãîðîäêà»
     *    вместо «Перегородка» - на таких страницах перекодируем куски обратно;
     *  - длинные пробелы -layout сжимаем в « | »: строка таблицы остаётся
     *    строкой, а пустоты на огромных листах не съедают контекст.
     */
    public function clean($t)
    {
        $t = str_replace("\r", '', (string)$t);
        if (!mb_check_encoding($t, 'UTF-8')) $t = mb_convert_encoding($t, 'UTF-8', 'UTF-8');

        $latin = preg_match_all('~[\x{00C0}-\x{00FF}]~u', $t);
        $cyr = preg_match_all('~[\x{0400}-\x{04FF}]~u', $t);
        if ($latin > 20 && $latin > $cyr * 0.3) {
            $t = preg_replace_callback('~[\x{00A0}-\x{00FF}]+~u', function ($m) {
                $bytes = @mb_convert_encoding($m[0], 'ISO-8859-1', 'UTF-8');
                $fixed = @iconv('CP1251', 'UTF-8//IGNORE', (string)$bytes);
                return $fixed !== false && $fixed !== '' ? $fixed : $m[0];
            }, $t);
        }

        $lines = [];
        foreach (explode("\n", $t) as $line) {
            $line = trim(preg_replace('~[ \t]{3,}~u', ' | ', rtrim($line)), " |\t");
            if ($line === '' && (!$lines || end($lines) === '')) continue;
            $lines[] = $line;
        }
        return trim(implode("\n", $lines));
    }

    /** Формат листа: А0…А4 по pdfinfo, иначе в миллиметрах. */
    protected function format($w, $h, $name)
    {
        $mm = function ($pt) { return (int)round($pt * 25.4 / 72); };
        if (!$w || !$h) return '?';
        $orient = $w > $h ? ' альб.' : '';
        if ($name !== '' && preg_match('~^A\d$~', $name)) return str_replace('A', 'А', $name) . $orient;
        return $mm($w) . '×' . $mm($h) . ' мм';
    }

    /** Слова штампа и сетки осей - не подпись листа. */
    protected function noise($word)
    {
        static $stop = ['изм', 'кол', 'уч', 'лист', 'листов', 'док', 'подп', 'дата', 'инв', 'подл', 'взам', 'стадия',
            'формат', 'разраб', 'пров', 'контр', 'утв', 'гип', 'н', 'n', 'и', 'п', 'р'];
        $w = mb_strtolower(trim($word, " .,:;|()№\"'«»"), 'UTF-8');
        if ($w === '' || mb_strlen($w, 'UTF-8') < 2) return true;
        if (preg_match('~^[\d.,+\-x×хъ/<>=%]+$~u', $w)) return true;
        return in_array($w, $stop, true);
    }

    /** Короткая подпись страницы для оглавления. */
    public function label($t)
    {
        if (preg_match('~(Спецификаци[яи][^\n|]{0,70}|Ведомость[^\n|]{0,70}|Экспликаци[^\n|]{0,50}|План[ау]?\s[^\n|]{0,60}|Схема[^\n|]{0,60}|Разрез[^\n|]{0,40}|Аксонометри[^\n|]{0,50}|Общие данные[^\n|]{0,40}|Бланк заказ[^\n|]{0,40}|Условные обозначения[^\n|]{0,40})~u', $t, $m)) {
            $label = trim(preg_replace('~\s+~u', ' ', $m[1]));
        } else {
            $words = [];
            foreach (preg_split('~\s+~u', $t) as $w) {
                if ($this->noise($w)) continue;
                $words[] = $w;
                if (mb_strlen(implode(' ', $words), 'UTF-8') > 70) break;
            }
            $label = implode(' ', $words);
        }
        return mb_substr($label, 0, 80, 'UTF-8');
    }

    /* ------------------------------------------------------------------ *
     *  Карточка, поиск, чтение, картинка
     * ------------------------------------------------------------------ */

    /**
     * Карточка файла для модели: что это и где что лежит. Подряд идущие
     * страницы одного формата с похожей подписью сворачиваются в диапазон -
     * 600 паспортов оборудования становятся несколькими строками.
     */
    public function card($fileId, $name, array $meta, $maxLines = 140)
    {
        $groups = [];
        foreach ($meta['list'] as $n => $p) {
            $key = $p['f'] . '|' . mb_strtolower(mb_substr(preg_replace('~[\d\s.,]+~u', '', $p['label']), 0, 18, 'UTF-8'), 'UTF-8');
            $last = $groups ? count($groups) - 1 : -1;
            if ($last >= 0 && $groups[$last]['key'] === $key && $groups[$last]['to'] === $n - 1) {
                $groups[$last]['to'] = $n;
                $groups[$last]['chars'] += $p['chars'];
            } else {
                $groups[] = ['key' => $key, 'from' => $n, 'to' => $n, 'f' => $p['f'], 'label' => $p['label'], 'chars' => $p['chars']];
            }
        }
        // Всё ещё длинно - сворачиваем подряд идущие группы одного формата.
        while (count($groups) > $maxLines) {
            $merged = [];
            foreach ($groups as $g) {
                $last = $merged ? count($merged) - 1 : -1;
                if ($last >= 0 && $merged[$last]['f'] === $g['f']) {
                    $merged[$last]['to'] = $g['to'];
                    $merged[$last]['chars'] += $g['chars'];
                    $merged[$last]['more'] = true;
                } else {
                    $merged[] = $g;
                }
            }
            if (count($merged) === count($groups)) break;
            $groups = $merged;
        }

        $lines = [];
        foreach ($groups as $g) {
            $pages = $g['from'] === $g['to'] ? 'стр. ' . $g['from'] : 'стр. ' . $g['from'] . '–' . $g['to'];
            $lines[] = '- ' . $pages . ' [' . $g['f'] . ']: ' . ($g['label'] !== '' ? $g['label'] : '(без текста)')
                . (!empty($g['more']) ? ' и др.' : '') . ($g['chars'] < 50 ? ' — текста нет, только картинка' : '');
        }

        return 'Файл «' . $name . '» (file_id=' . $fileId . '): PDF, ' . $meta['pages'] . ' стр., '
            . round($meta['size'] / 1048576, 1) . ' МБ, текста ' . round($meta['chars'] / 1000) . ' тыс. символов. '
            . 'Целиком в запрос он не передаётся - работай с ним инструментами:' . "\n"
            . '- pdf_find - найти страницы по словам (марка, позиция, «Спецификация», «АДН 300x600»), пачкой до 30 запросов;' . "\n"
            . '- pdf_pages - прочитать текст страниц (таблицы: колонки разделены « | »);' . "\n"
            . '- pdf_page_image - посмотреть лист картинкой; большой чертёж смотри по частям через region (увеличение).' . "\n"
            . 'Сначала найди ведомость листов и спецификации, паспорта оборудования без нужды не читай.' . "\n"
            . 'Оглавление (страница [формат]: начало текста):' . "\n" . implode("\n", $lines);
    }

    /** Поиск: по каждому запросу - страницы и кусочек текста вокруг. */
    public function find($file, array $queries, $limit = 8, $from = 1, $to = 0)
    {
        $texts = $this->texts($file);
        $out = [];
        foreach (array_slice($queries, 0, 30) as $q) {
            $q = trim((string)$q);
            if ($q === '') continue;
            $hits = [];
            $total = 0;
            foreach ($texts as $n => $t) {
                if ($n < $from || ($to && $n > $to)) continue;
                $pos = mb_stripos($t, $q, 0, 'UTF-8');
                if ($pos === false) continue;
                $total++;
                if (count($hits) < $limit) {
                    $hits[] = [
                        'page' => $n,
                        'text' => preg_replace('~\s+~u', ' ', mb_substr($t, max(0, $pos - 80), 220, 'UTF-8')),
                        'count' => mb_substr_count(mb_strtolower($t, 'UTF-8'), mb_strtolower($q, 'UTF-8'), 'UTF-8'),
                    ];
                }
            }
            $out[] = ['query' => $q, 'pages_total' => $total, 'hits' => $hits];
        }
        return $out;
    }

    /** Текст страниц from..to не больше $maxBytes; next_page - откуда дальше. */
    public function pages($file, $from, $to, $maxBytes = 28000)
    {
        $texts = $this->texts($file);
        $count = count($texts);
        $from = max(1, (int)$from);
        $to = $to ? min($count, (int)$to) : $from;
        $parts = [];
        $used = 0;
        $last = $from - 1;
        for ($n = $from; $n <= $to; $n++) {
            $block = '=== стр. ' . $n . ' ===' . "\n" . ($texts[$n] ?? '');
            $len = strlen($block);
            if ($used + $len > $maxBytes) {
                if (!$parts) {
                    // Одна страница больше потолка - отдаём её начало.
                    $parts[] = mb_strcut($block, 0, $maxBytes, 'UTF-8') . "\n…(страница обрезана; посмотри картинкой или ищи pdf_find)";
                    $last = $n;
                }
                break;
            }
            $parts[] = $block;
            $used += $len;
            $last = $n;
        }
        return [
            'from'      => $from,
            'to'        => $last,
            'pages'     => $count,
            'next_page' => $last < $to ? $last + 1 : null,
            'text'      => implode("\n\n", $parts),
        ];
    }

    /**
     * Картинка листа или его части. region - доли листа {x, y, w, h} от 0 до 1:
     * чем меньше кусок, тем крупнее он выйдет (длинная сторона ~ $side px).
     * Возвращает PNG или null ($error - почему).
     */
    public function render($file, $page, array $meta, array $region = [], $side = 1568, &$error = '')
    {
        $p = isset($meta['list'][$page]) ? $meta['list'][$page] : null;
        if (!$p) { $error = 'нет страницы ' . $page; return null; }
        $x = isset($region['x']) ? max(0.0, min(1.0, (float)$region['x'])) : 0.0;
        $y = isset($region['y']) ? max(0.0, min(1.0, (float)$region['y'])) : 0.0;
        $w = isset($region['w']) ? max(0.02, min(1.0 - $x, (float)$region['w'])) : 1.0 - $x;
        $h = isset($region['h']) ? max(0.02, min(1.0 - $y, (float)$region['h'])) : 1.0 - $y;

        $wPt = $p['w'] * $w;
        $hPt = $p['h'] * $h;
        $dpi = max(10, min(400, (int)floor($side * 72 / max($wPt, $hPt, 1))));
        $k = $dpi / 72;
        $out = tempnam(sys_get_temp_dir(), 'gtsaipng');
        $cmd = [$this->bin('pdftoppm'), '-f', (string)$page, '-l', (string)$page, '-r', (string)$dpi,
            '-x', (string)(int)round($p['w'] * $x * $k), '-y', (string)(int)round($p['h'] * $y * $k),
            '-W', (string)(int)round($wPt * $k), '-H', (string)(int)round($hPt * $k),
            '-png', '-singlefile', $file, $out];
        $code = $this->run($cmd, $o, $err, 120);
        $png = (string)@file_get_contents($out . '.png');
        @unlink($out . '.png');
        @unlink($out);
        if ($code !== 0 || $png === '') { $error = 'pdftoppm: ' . trim($err !== '' ? $err : 'нет картинки'); return null; }
        return $png;
    }
}
