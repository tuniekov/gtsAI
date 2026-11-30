export default {
    // Цены моделей для подсчёта стоимости в логе: $ за млн токенов.
    // Нет модели в списке — в лог пишется 0, но токены остаются.
    'prices': {
        xtype: 'textarea',
        value: '{"claude-opus-5-5":{"in":10,"out":50},"claude-opus-5":{"in":5,"out":25},"claude-sonnet-5":{"in":2,"out":10}}',
        area: 'gtsai_main',
    },
    // Настройки `gtsai_p_chat` здесь нет намеренно: её держит резолвер страниц
    // (`_build/configs/resources.js` → `config_name`) и хранит в ней id страницы
    // «Чат ИИ». Что на странице показывать — задаётся не настройкой, а файлом
    // `core/components/gtsai/elements/resources/web/ai.tpl`.

    // Источник файлов для вложений настройки чата. Здесь имя источника
    // (или его номер): у одного и того же источника на разных площадках
    // разные id, поэтому в конфиге таблицы стоит имя ЭТОЙ настройки, а не
    // число. Пусто - поле выбора файла останется без источника.
    'media_source': {
        xtype: 'textfield',
        value: 'gtsAPIFile',
        area: 'gtsai_main',
    },

    // Где лежат вложения чата: присланные файлы и собранные моделью выгрузки.
    // Пусто - core/components/gtsai/files/ (каталог компонента). Можно указать
    // свой путь: абсолютный или от корня сайта.
    //
    // ⚠️ Каталог должен быть ВНЕ веб-корня: файлы выдаёт шлюз по правам
    // (/gtsai/file/{id}), прямой ссылки на них быть не должно.
    'files_path': {
        xtype: 'textfield',
        value: '',
        area: 'gtsai_main',
    },

    // Сколько символов текстового вложения (txt, md, json…) уходит модели.
    // Хвост сверх предела отрезается, и модель видит, сколько показано из
    // скольких. 300 000 символов — около 100 тыс. токенов: регламент на сотню
    // страниц влезает целиком. Вложение едет с каждым сообщением чата (кешем
    // провайдера, но всё же), поэтому совсем без предела не оставляем.
    'file_max_chars': {
        xtype: 'numberfield',
        value: '300000',
        area: 'gtsai_main',
    },

    // Предел загружаемого файла, МБ. Виджет шлёт большие файлы кусками по
    // 900 КБ, поэтому лимиты PHP и nginx его не касаются (docs/ustanovka-pdf.md).
    'upload_max_mb': {
        xtype: 'numberfield',
        value: '100',
        area: 'gtsai_main',
    },

    // --- PDF и картинки (docs/ustanovka-pdf.md) -------------------------
    //
    // Папка с программами poppler (pdfinfo, pdftotext, pdftoppm). Пусто —
    // ищутся в PATH (Linux: apt install poppler-utils). На Windows — путь к
    // Library/bin распакованной сборки, например C:/poppler/Library/bin.
    'poppler_path': {
        xtype: 'textfield',
        value: '',
        area: 'gtsai_pdf',
    },
    // PDF до стольких страниц (и до 5 МБ) уходит модели целиком — она видит и
    // картинки страниц. Больше — карточкой с оглавлением и инструментами pdf_*.
    'pdf_native_pages': {
        xtype: 'numberfield',
        value: '20',
        area: 'gtsai_pdf',
    },
    // rsvg-convert для эскизов SVG → PNG. Пусто или 'rsvg-convert' — из PATH.
    'rsvg_path': {
        xtype: 'textfield',
        value: 'rsvg-convert',
        area: 'gtsai_pdf',
    },

    // --- Доступ к базе только на чтение ---------------------------------
    //
    // ⚠️ Это ОТДЕЛЬНЫЙ пользователь MySQL с правом SELECT, а НЕ коннект MODX.
    // Как его завести — в README.md пакета. Пусто — инструмент SQL не работает,
    // даже если он разрешён в настройке чата.
    'sql_dsn': {
        xtype: 'textfield',
        value: '',
        area: 'gtsai_sql',
    },
    'sql_user': {
        xtype: 'textfield',
        value: '',
        area: 'gtsai_sql',
    },
    'sql_password': {
        xtype: 'text-password',
        value: '',
        area: 'gtsai_sql',
    },
    // Таблицы, которые не показываем никогда, даже на чтение.
    // Таблицы, закрытые даже на чтение. Имена пишутся БЕЗ префикса:
    // префикс у каждой площадки свой, а с зашитым «modx_» запрет на чужом
    // префиксе молча переставал работать.
    'sql_deny': {
        xtype: 'textfield',
        value: 'users,user_attributes,gtsapi_tokens',
        area: 'gtsai_sql',
    },

    // Страница админки: что показать в пункте меню gtsAI.
    // JSON здесь, а не в params пункта меню: меню менеджера рендерится через
    // Smarty, и фигурные скобки в params ломают страницу менеджера.
    'admin': {
        xtype: 'textarea',
        value: '{"mixVue":{"app":"gtsai","config":{"setting":"default","echo":true,"dock":"inline"}},"PVTabs":{"tabs":{"gtsAIConn":{"title":"Подключения","table":"gtsAIConn"},"gtsAISetting":{"title":"Настройки чатов","table":"gtsAISetting"},"gtsAIChat":{"title":"Чаты","table":"gtsAIChat"},"gtsAILog":{"title":"Лог вызовов","table":"gtsAILog"}}}}',
        area: 'gtsai_main',
    },
}
