<?php
/**
 * ExportSevi
 * Exporta referencias, stock y (si se marca) precios a CSV: un archivo general y uno por cliente con enlace privado.
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/ExportseviUpdater.php';
require_once dirname(__FILE__) . '/classes/ExportseviEngine.php';

class ExportSevi extends Module
{
    /** @var ExportseviEngine|null */
    private $engine;

    public function __construct()
    {
        $this->name = 'exportsevi';
        $this->tab = 'administration';
        $this->version = '1.1.0';
        $this->author = 'Josra';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = [
            'min' => '1.6',
            'max' => _PS_VERSION_
        ];
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Export Sevi');
        $this->description = $this->l('Exporta referencias, stock y precios a CSV: un archivo general y uno por cliente, con enlace privado y estadísticas de lectura');
    }

    public function getEngine()
    {
        if (!$this->engine) {
            $this->engine = new ExportseviEngine($this);
        }

        return $this->engine;
    }

    public function install()
    {
        if (!parent::install()) {
            return false;
        }
        if (!$this->getEngine()->ensureReady()) {
            $this->_errors[] = 'No se pudieron crear las tablas del módulo: ' . Db::getInstance()->getMsgError();

            return false;
        }

        return $this->registerOwnHooks() && $this->getUpdater()->registerHooks();
    }

    /** Hooks propios que falten (instalación, actualización y autorreparación) */
    public function registerOwnHooks()
    {
        return $this->isRegisteredInHook('actionFrontControllerSetMedia') || $this->registerHook('actionFrontControllerSetMedia');
    }

    /** Valores por defecto que falten (no toca los que ya existen). También la usa la actualización. */
    public function setDefaults()
    {
        $defaults = [
            'EXPORTSEVI_GENERAL' => 1,
            'EXPORTSEVI_FREQUENCY' => 0, // en cada llamada del cron, como siempre
            'EXPORTSEVI_HOUR' => 6,
            'EXPORTSEVI_FOLDER' => _PS_ROOT_DIR_ . '/exports/',
            'EXPORTSEVI_FILENAME' => 'productos_stock.csv',
            'EXPORTSEVI_BATCH_SIZE' => 500,
            'EXPORTSEVI_SECURITY_TOKEN' => Tools::passwdGen(32),
            'EXPORTSEVI_EMAIL_NOTIFY' => 0,
            'EXPORTSEVI_EMAIL_ADDRESS' => Configuration::get('PS_SHOP_EMAIL'),
            'EXPORTSEVI_ALERT_HOURS' => 0,
            'EXPORTSEVI_ALERT_SINCE' => time(),
            'EXPORTSEVI_LOG_AUTO_DELETE' => 30, // días
        ];
        foreach (ExportseviEngine::defaultSettings() as $key => $value) {
            $defaults['EXPORTSEVI_' . $key] = $value;
        }
        foreach ($defaults as $key => $value) {
            $current = Configuration::get($key);
            if ($current === false || ($key === 'EXPORTSEVI_SECURITY_TOKEN' && $current === '')) {
                Configuration::updateValue($key, $value);
            }
        }

        return true;
    }

    /** La usa upgrade-1.0.1.php al actualizar desde la 1.0.0 */
    public function installTable()
    {
        return $this->getEngine()->installTables();
    }

    public function uninstall()
    {
        // Aviso al servidor de actualizaciones (no impide desinstalar si no responde)
        $this->getUpdater()->notifyUninstall();
        $this->getEngine()->uninstall();
        $keys = ['UPD_TS', 'UPD_INFO', 'UPD_SU', 'UPD_LT', 'SCHEMA', 'GENERAL', 'FREQUENCY', 'HOUR', 'FOLDER', 'FILENAME', 'BATCH_SIZE',
            'SECURITY_TOKEN', 'EMAIL_NOTIFY', 'EMAIL_ADDRESS', 'ALERT_HOURS', 'ALERT_SINCE', 'ALERT_TS', 'ALERT_STATE', 'FAIL_STATE',
            'LOG_AUTO_DELETE', 'LAST_DUPES', 'LAST_OK', 'LAST_TRY'];
        foreach (array_merge($keys, array_keys(ExportseviEngine::defaultSettings())) as $key) {
            Configuration::deleteByName('EXPORTSEVI_' . $key);
        }

        // primero se borra lo del módulo: si algo falla, que no quede desinstalado a medias
        return parent::uninstall();
    }

    /**
     * Dirección completa de la configuración. En PrestaShop 8/9 se abre por ruta Symfony, y una dirección relativa da
     * «Not Found» al guardar. En 9, además, los formularios solo llegan bien por esa ruta.
     */
    protected function baseUrl()
    {
        if (version_compare(_PS_VERSION_, '9.0.0', '>=')) {
            return $this->context->link->getAdminLink('AdminModules', true, ['route' => 'admin_module_configure_action', 'module_name' => $this->name]);
        }
        $params = ['configure' => $this->name, 'tab_module' => $this->tab, 'module_name' => $this->name];
        if (version_compare(_PS_VERSION_, '1.7.5.0', '>=')) {
            $url = $this->context->link->getAdminLink('AdminModules', true, [], $params);
        } else {
            $url = $this->context->link->getAdminLink('AdminModules', true);
        }
        if (strpos($url, 'configure=') === false && strpos($url, '/configure/') === false) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params, '', '&');
        }

        return $url;
    }

    /** Dirección de la configuración con parámetros de más */
    private function moduleUrl(array $extra = [])
    {
        $url = $this->baseUrl();

        return $extra ? $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($extra, '', '&') : $url;
    }

    private function esc($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }

    public function getUpdater()
    {
        return new ExportseviUpdater($this);
    }

    /** Aviso periódico al servidor de actualizaciones y aviso de stock sin actualizar */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->getUpdater()->maybePing();
        $this->getEngine()->maybeAlert();
    }

    /** Si el cron se para, quien se entera es la tienda: mira cada 5 minutos como mucho, y solo con el aviso activado */
    public function hookActionFrontControllerSetMedia($params)
    {
        $this->getEngine()->maybeAlert();
    }

    /** PS 8.1+: la versión nueva aparece en Gestor de módulos > Actualizaciones */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    /** Respuesta del cron (controlador cron y export.php): comprueba el token, exporta y contesta en JSON */
    public function respondCron()
    {
        $valid = (string) Configuration::get('EXPORTSEVI_SECURITY_TOKEN');
        $given = (string) Tools::getValue('token');
        if ($valid === '' || $given === '' || !hash_equals($valid, $given)) {
            $code = 403;
            $result = ['success' => false, 'message' => 'Falta el token de seguridad o no es correcto'];
        } else {
            $result = $this->getEngine()->runCron();
            $code = $result['success'] ? 200 : 500;
        }
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        if (!$result['success']) {
            error_log('[ExportSevi] Cron: ' . $result['message']);
        }
        die(json_encode([
            'status' => $result['success'] ? 'success' : 'error',
            'message' => $result['message'],
            'timestamp' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /* ------------------------------------------------------------------ */
    /* Configuración                                                       */
    /* ------------------------------------------------------------------ */

    public function getContent()
    {
        $updater = $this->getUpdater();
        $output = $updater->processRequest();
        $engine = $this->getEngine();
        if (!$engine->ensureReady()) {
            return $output . $this->displayError('No se pudieron crear las tablas del módulo: ' . $this->esc(Db::getInstance()->getMsgError()));
        }
        $this->registerOwnHooks();

        if (Tools::isSubmit('download_export')) {
            $this->sendFile($engine->generalPath(), (string) Configuration::get('EXPORTSEVI_FILENAME'));
        }
        if (Tools::isSubmit('download_feed') && ($feed = $engine->feed((int) Tools::getValue('download_feed')))) {
            $this->sendFile($engine->feedPath($feed), ExportseviEngine::feedFilename($feed));
        }
        if (Tools::isSubmit('preview_export')) {
            $this->previewExport();
        }
        if (Tools::isSubmit('list_folders')) {
            $this->clearBuffers();
            header('Content-Type: text/html; charset=utf-8');
            die($this->listPSDirectories(_PS_ROOT_DIR_));
        }

        if (Tools::isSubmit('delete_logs')) {
            $output .= Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'exportsevi_log`')
                ? $this->displayConfirmation($this->l('Historial borrado'))
                : $this->displayError('No se pudo borrar el historial: ' . $this->esc(Db::getInstance()->getMsgError()));
        }
        if (Tools::isSubmit('submit' . $this->name)) {
            $output .= $this->saveGeneral();
        }
        if (Tools::isSubmit('export_now')) {
            $output .= $this->resultMessage($engine->exportGeneral('manual'));
        }
        if (Tools::isSubmit('regenerate_token')) {
            Configuration::updateValue('EXPORTSEVI_SECURITY_TOKEN', Tools::passwdGen(32));
            $output .= $this->displayConfirmation($this->l('Token nuevo creado. Cambia la dirección en tu tarea programada: la anterior ya no vale.'));
        }

        $editing = null;
        if (Tools::isSubmit('submitExportseviFeed')) {
            $error = $this->saveFeedForm();
            if ($error !== '') {
                $output .= $this->displayError($error);
                $editing = (int) Tools::getValue('FEED_ID');
            } else {
                $output .= $this->displayConfirmation($this->l('Cliente guardado. Su archivo se genera en la próxima llamada del cron, al leer su enlace o con el botón Generar.'));
            }
        } elseif (Tools::isSubmit('feed_edit')) {
            $editing = (int) Tools::getValue('feed_edit');
        }
        $output .= $this->processFeedButtons();

        $panel = $updater->renderPanel();
        if ($editing !== null) {
            return $output . $this->renderFeedForm($editing);
        }
        if (Tools::isSubmit('feed_stats') && ($feed = $engine->feed((int) Tools::getValue('feed_stats')))) {
            return $output . $this->renderStats($feed);
        }

        $info = $updater->getInfo();
        $body = $this->renderWarnings() . $this->renderActions() . $this->renderFeeds() . $this->renderGeneralForm() . $this->renderHistory() . $this->renderAssets();

        return !empty($info['update_available']) ? $output . $panel . $body : $output . $body . $panel;
    }

    private function resultMessage(array $result)
    {
        return $result['success']
            ? $this->displayConfirmation($this->l('Exportación terminada:') . ' ' . $this->esc($result['message']))
            : $this->displayError($this->l('La exportación ha fallado:') . ' ' . $this->esc($result['message']));
    }

    private function clearBuffers()
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
    }

    private function sendFile($path, $filename)
    {
        $this->clearBuffers();
        if ($path === '' || !is_file($path)) {
            die('El archivo todavía no existe. Genéralo primero.');
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-cache');
        readfile($path);
        exit;
    }

    private function previewExport()
    {
        $engine = $this->getEngine();
        try {
            $settings = $engine->generalSettings();
            $rows = [];
            foreach ($engine->rows($settings, 10) as $row) {
                $rows[] = array_map([$this, 'esc'], $row);
            }
            $data = $rows
                ? ['success' => true, 'headers' => $engine->headers($settings), 'rows' => $rows, 'total' => $engine->countRows($settings)]
                : ['success' => false, 'message' => 'No hay productos con los filtros actuales'];
        } catch (Exception $e) {
            $data = ['success' => false, 'message' => $this->esc($e->getMessage())];
        } catch (Throwable $e) {
            $data = ['success' => false, 'message' => $this->esc($e->getMessage())];
        }
        $this->clearBuffers();
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode($data));
    }

    /* ------------------------------------------------------------------ */
    /* Guardar                                                             */
    /* ------------------------------------------------------------------ */

    /** Filtros, formato y columnas de un formulario (EXPORTSEVI_ o FEED_), ya limpios */
    private function readSettings($prefix)
    {
        $settings = ExportseviEngine::defaultSettings();
        $allowed = [
            'PRODUCT_STATUS' => ['all', 'active', 'inactive'],
            'CSV_DELIMITER' => [';', ',', "\t", '|'],
            'CSV_ENCODING' => ['UTF-8', 'ISO-8859-1', 'Windows-1252'],
            'DECIMAL' => ['.', ','],
        ];
        foreach ($allowed as $key => $values) {
            $value = (string) Tools::getValue($prefix . $key);
            if (in_array($value, $values, true)) {
                $settings[$key] = $value;
            }
        }
        foreach (['FILTER_CATEGORY', 'FILTER_MANUFACTURER'] as $key) {
            $ids = Tools::getValue($prefix . $key);
            $settings[$key] = is_array($ids) ? implode(',', array_filter(array_map('intval', $ids))) : '';
        }
        foreach (['FILTER_PRICE_MIN', 'FILTER_PRICE_MAX'] as $key) {
            $settings[$key] = trim((string) Tools::getValue($prefix . $key));
        }
        $columns = [];
        foreach (array_keys(ExportseviEngine::extraColumns()) as $column) {
            if ((int) Tools::getValue($prefix . 'COL_' . $column)) {
                $columns[] = $column;
            }
        }
        $settings['COLUMNS'] = implode(',', $columns);

        return $settings;
    }

    /** Motivo por el que no se pueden guardar, o cadena vacía */
    private function settingsError(array $settings)
    {
        foreach (['FILTER_PRICE_MIN', 'FILTER_PRICE_MAX'] as $key) {
            if ($settings[$key] !== '' && !preg_match('/^\d+([.,]\d+)?$/', $settings[$key])) {
                return $this->l('No se ha guardado: el precio mínimo y el máximo deben ser números.');
            }
        }

        return '';
    }

    private function saveGeneral()
    {
        $folder = trim((string) Tools::getValue('EXPORTSEVI_FOLDER'));
        $filename = trim((string) Tools::getValue('EXPORTSEVI_FILENAME'));
        $batch = (int) Tools::getValue('EXPORTSEVI_BATCH_SIZE');
        $mode = (int) Tools::getValue('EXPORTSEVI_EMAIL_NOTIFY');
        $alert = (int) Tools::getValue('EXPORTSEVI_ALERT_HOURS');
        $email = trim((string) Tools::getValue('EXPORTSEVI_EMAIL_ADDRESS'));
        $days = (int) Tools::getValue('EXPORTSEVI_LOG_AUTO_DELETE');
        $settings = $this->readSettings('EXPORTSEVI_');

        $error = $this->settingsError($settings);
        if ($folder === '' || $filename === '') {
            $error = $this->l('No se ha guardado: faltan la carpeta de destino o el nombre del archivo.');
        } elseif (ExportseviEngine::unsafeFilename($filename) || !preg_match('/\.(csv|txt)$/i', $filename)) {
            $error = $this->l('No se ha guardado: el nombre del archivo debe acabar en .csv o .txt y llevar solo letras, números, puntos, guiones y guiones bajos.');
        } elseif ($batch < 100 || $batch > 5000) {
            $error = $this->l('No se ha guardado: los productos por lote deben estar entre 100 y 5000.');
        } elseif ($days < 0) {
            $error = $this->l('No se ha guardado: los días del historial no pueden ser negativos.');
        } elseif (($mode || $alert) && ($email === '' || !Validate::isEmail($email))) {
            $error = $this->l('No se ha guardado: para recibir avisos hace falta un correo válido.');
        }
        if ($error !== '') {
            return $this->displayError($error);
        }

        $general = (int) (bool) Tools::getValue('EXPORTSEVI_GENERAL');
        $oldPath = $this->getEngine()->generalPath();
        $wasOn = (int) Configuration::get('EXPORTSEVI_GENERAL');
        if (($alert && !(int) Configuration::get('EXPORTSEVI_ALERT_HOURS')) || ($general && !$wasOn)) {
            Configuration::updateValue('EXPORTSEVI_ALERT_SINCE', time());
        }
        $values = [
            'GENERAL' => $general,
            'FREQUENCY' => $this->validFrequency(Tools::getValue('EXPORTSEVI_FREQUENCY'), true),
            'HOUR' => max(0, min(23, (int) Tools::getValue('EXPORTSEVI_HOUR'))),
            'FOLDER' => $folder,
            'FILENAME' => $filename,
            'BATCH_SIZE' => $batch,
            'EMAIL_NOTIFY' => in_array($mode, [0, 1, 2], true) ? $mode : 0,
            'EMAIL_ADDRESS' => $email,
            'ALERT_HOURS' => max(0, $alert),
            'LOG_AUTO_DELETE' => $days,
        ];
        foreach (array_merge($values, $settings) as $key => $value) {
            Configuration::updateValue('EXPORTSEVI_' . $key, $value);
        }

        $output = $this->displayConfirmation($this->l('Configuración guardada'));
        // Apagado, el archivo público no puede quedarse con un stock que ya no cambia
        if (!$general && $wasOn && $oldPath !== '' && is_file($oldPath)) {
            $output .= @unlink($oldPath)
                ? $this->displayConfirmation($this->l('El CSV general está apagado y su archivo público se ha borrado.'))
                : $this->displayError($this->l('El CSV general está apagado, pero no se pudo borrar su archivo. Bórralo a mano:') . ' ' . $this->esc($oldPath));
        }

        return $output;
    }

    private function saveFeedForm()
    {
        $engine = $this->getEngine();
        $id_feed = (int) Tools::getValue('FEED_ID');
        $name = trim(strip_tags((string) Tools::getValue('FEED_NAME')));
        $settings = $this->readSettings('FEED_');
        if ($id_feed && !$engine->feed($id_feed)) {
            return $this->l('No se ha guardado: ese cliente ya no existe.');
        }
        if ($name === '' || Tools::strlen($name) > 100) {
            return $this->l('No se ha guardado: pon un nombre de cliente de hasta 100 letras.');
        }
        $error = $this->settingsError($settings);
        if ($error !== '') {
            return $error;
        }
        $saved = $engine->saveFeed($id_feed, $name, (int) (bool) Tools::getValue('FEED_ACTIVE'), $this->validFrequency(Tools::getValue('FEED_FREQUENCY'), false), max(0, min(23, (int) Tools::getValue('FEED_HOUR'))), $settings);

        return $saved ? '' : 'No se ha guardado: ' . $this->esc(Db::getInstance()->getMsgError());
    }

    private function processFeedButtons()
    {
        $engine = $this->getEngine();
        foreach (['feed_run', 'feed_renew', 'feed_delete'] as $button) {
            if (!Tools::isSubmit($button)) {
                continue;
            }
            $feed = $engine->feed((int) Tools::getValue($button));
            if (!$feed) {
                return $this->displayError($this->l('Ese cliente ya no existe.'));
            }
            if ($button === 'feed_run') {
                return $this->resultMessage($engine->exportFeed($feed, 'manual'));
            }
            if ($button === 'feed_renew') {
                $ok = $engine->renewToken($feed['id_feed']);
                $text = sprintf($this->l('Enlace nuevo para %s. El anterior ya no vale.'), $this->esc($feed['name']));
            } else {
                $ok = $engine->deleteFeed($feed);
                $text = sprintf($this->l('%s se ha borrado, con su archivo y sus estadísticas.'), $this->esc($feed['name']));
            }

            return $ok ? $this->displayConfirmation($text) : $this->displayError('No se pudo hacer el cambio: ' . $this->esc(Db::getInstance()->getMsgError()));
        }

        return '';
    }

    private function frequencies($general)
    {
        $list = [];
        if ($general) {
            $list[0] = $this->l('En cada llamada del cron');
        }

        return $list + [
            5 => $this->l('Cada 5 minutos'),
            10 => $this->l('Cada 10 minutos'),
            15 => $this->l('Cada 15 minutos'),
            30 => $this->l('Cada 30 minutos'),
            60 => $this->l('Cada hora'),
            120 => $this->l('Cada 2 horas'),
            240 => $this->l('Cada 4 horas'),
            360 => $this->l('Cada 6 horas'),
            720 => $this->l('Cada 12 horas'),
            1440 => $this->l('Una vez al día'),
        ];
    }

    private function validFrequency($value, $general)
    {
        return array_key_exists((int) $value, $this->frequencies($general)) ? (int) $value : ($general ? 0 : 60);
    }

    /* ------------------------------------------------------------------ */
    /* Formularios                                                         */
    /* ------------------------------------------------------------------ */

    private function getCategoriesTree($id_lang, $id_parent = 2, $level = 0, $max_level = 10)
    {
        $categories = [];

        if ($level > $max_level) {
            return $categories;
        }

        // Get categories for this parent
        $sql = 'SELECT c.id_category, cl.name
                FROM ' . _DB_PREFIX_ . 'category c
                LEFT JOIN ' . _DB_PREFIX_ . 'category_lang cl ON (c.id_category = cl.id_category AND cl.id_lang = ' . (int)$id_lang . ')
                WHERE c.id_parent = ' . (int)$id_parent . ' AND c.active = 1
                ORDER BY cl.name ASC';

        $results = Db::getInstance()->executeS($sql);

        if ($results) {
            foreach ($results as $cat) {
                // Add indentation for hierarchy visualization
                $indent = str_repeat('&nbsp;&nbsp;&nbsp;', $level);
                $prefix = $level > 0 ? $indent . '└─ ' : '';

                $categories[] = [
                    'id' => $cat['id_category'],
                    'name' => $prefix . $cat['name']
                ];

                // Recursively get children
                $children = $this->getCategoriesTree($id_lang, $cat['id_category'], $level + 1, $max_level);
                $categories = array_merge($categories, $children);
            }
        }

        return $categories;
    }

    private function title($icon, $text)
    {
        return ['type' => 'html', 'name' => '', 'html_content' => '<h4><i class="' . $icon . '"></i> ' . $text . '</h4>'];
    }

    private function select($label, $name, array $options, $desc = '', $multiple = false)
    {
        $query = [];
        foreach ($options as $id => $text) {
            $query[] = ['id' => $id, 'name' => $text];
        }
        $input = ['type' => 'select', 'label' => $label, 'name' => $name, 'options' => ['query' => $query, 'id' => 'id', 'name' => 'name'], 'desc' => $desc];

        return $multiple ? $input + ['multiple' => true, 'size' => 15] : $input;
    }

    private function toggle($label, $name, $desc = '')
    {
        return ['type' => 'switch', 'label' => $label, 'name' => $name, 'is_bool' => true, 'desc' => $desc, 'values' => [
            ['id' => $name . '_on', 'value' => 1, 'label' => $this->l('Sí')],
            ['id' => $name . '_off', 'value' => 0, 'label' => $this->l('No')],
        ]];
    }

    private function hours()
    {
        $hours = [];
        for ($i = 0; $i < 24; ++$i) {
            $hours[$i] = sprintf('%02d:00', $i);
        }

        return $hours;
    }

    /** Campos comunes al CSV general y al de cada cliente: columnas, formato y filtros */
    private function settingsInputs($prefix)
    {
        $inputs = [$this->title('icon-columns', $this->l('Columnas de más'))];
        $descs = [
            'price_te' => $this->l('Se añaden a la derecha de las cuatro columnas de siempre, en este orden'),
            'sale_te' => $this->l('Vacía si el producto no está en oferta'),
            'sale_ti' => $this->l('Vacía si el producto no está en oferta'),
        ];
        foreach (ExportseviEngine::extraColumns() as $column => $label) {
            $inputs[] = $this->toggle($label, $prefix . 'COL_' . $column, isset($descs[$column]) ? $descs[$column] : '');
        }
        $inputs[] = $this->select($this->l('Decimales de los precios'), $prefix . 'DECIMAL', ['.' => $this->l('Con punto (12.50)'), ',' => $this->l('Con coma (12,50)')]);

        $inputs[] = $this->title('icon-file-text', $this->l('Formato del CSV'));
        $inputs[] = $this->select($this->l('Separador'), $prefix . 'CSV_DELIMITER', [';' => $this->l('Punto y coma') . ' (;)', ',' => $this->l('Coma') . ' (,)', "\t" => $this->l('Tabulador'), '|' => $this->l('Barra') . ' (|)']);
        $inputs[] = $this->select($this->l('Codificación'), $prefix . 'CSV_ENCODING', ['UTF-8' => 'UTF-8', 'ISO-8859-1' => 'ISO-8859-1 (Latin-1)', 'Windows-1252' => 'Windows-1252']);

        $categories = ['' => $this->l('-- Todas --')];
        foreach ($this->getCategoriesTree((int) Configuration::get('PS_LANG_DEFAULT')) as $category) {
            $categories[$category['id']] = $category['name'];
        }
        $manufacturers = ['' => $this->l('-- Todas --')];
        foreach (Db::getInstance()->executeS('SELECT id_manufacturer, name FROM ' . _DB_PREFIX_ . 'manufacturer WHERE active = 1 ORDER BY name') ?: [] as $manufacturer) {
            $manufacturers[$manufacturer['id_manufacturer']] = $manufacturer['name'];
        }
        $several = $this->l('Con Ctrl (o Cmd) se marcan varias');
        $inputs[] = $this->title('icon-filter', $this->l('Filtros de productos'));
        $inputs[] = $this->select($this->l('Productos'), $prefix . 'PRODUCT_STATUS', ['active' => $this->l('Solo activos'), 'inactive' => $this->l('Solo inactivos'), 'all' => $this->l('Todos')]);
        $inputs[] = $this->select($this->l('Categorías'), $prefix . 'FILTER_CATEGORY[]', $categories, $several, true);
        $inputs[] = $this->select($this->l('Marcas'), $prefix . 'FILTER_MANUFACTURER[]', $manufacturers, $several, true);
        $inputs[] = ['type' => 'text', 'label' => $this->l('Precio mínimo'), 'name' => $prefix . 'FILTER_PRICE_MIN', 'class' => 'fixed-width-sm', 'desc' => $this->l('Precio base sin IVA. Vacío = sin límite')];
        $inputs[] = ['type' => 'text', 'label' => $this->l('Precio máximo'), 'name' => $prefix . 'FILTER_PRICE_MAX', 'class' => 'fixed-width-sm', 'desc' => $this->l('Precio base sin IVA. Vacío = sin límite')];

        return $inputs;
    }

    private function settingsValues($prefix, array $settings)
    {
        $values = [];
        foreach ($settings as $key => $value) {
            $values[$prefix . $key] = $value;
        }
        foreach (['FILTER_CATEGORY', 'FILTER_MANUFACTURER'] as $key) {
            $values[$prefix . $key . '[]'] = $settings[$key] !== '' ? explode(',', $settings[$key]) : [];
        }
        $columns = explode(',', $settings['COLUMNS']);
        foreach (array_keys(ExportseviEngine::extraColumns()) as $column) {
            $values[$prefix . 'COL_' . $column] = (int) in_array($column, $columns, true);
        }

        return $values;
    }

    private function buildForm($title, $icon, array $inputs, array $values, $submit)
    {
        $lang = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->baseUrl();
        $helper->default_form_language = $lang;
        $helper->allow_employee_form_lang = $lang;
        $helper->title = $this->displayName;
        $helper->submit_action = $submit;
        $helper->fields_value = $values;

        return $helper->generateForm([['form' => [
            'legend' => ['title' => $title, 'icon' => $icon],
            'input' => $inputs,
            'submit' => ['title' => $this->l('Guardar')],
        ]]]);
    }

    private function renderGeneralForm()
    {
        $url = $this->publicUrl();
        $inputs = array_merge([
            $this->toggle($this->l('Generar el CSV general'), 'EXPORTSEVI_GENERAL', $this->l('Es el archivo de siempre, en una dirección pública. Si todos tus clientes usan ya su enlace privado, puedes apagarlo: se borra el archivo y quien lea esa dirección dejará de recibirlo.')),
            $this->select($this->l('Cada cuánto se genera'), 'EXPORTSEVI_FREQUENCY', $this->frequencies(true)),
            $this->select($this->l('Hora'), 'EXPORTSEVI_HOUR', $this->hours(), $this->l('Solo para «Una vez al día»')),
            [
                'type' => 'text', 'label' => $this->l('Carpeta de destino'), 'name' => 'EXPORTSEVI_FOLDER', 'required' => true,
                'desc' => $this->l('Ruta completa en el servidor') . ($url !== '' ? '<br>' . $this->l('Dirección del CSV:') . ' <a href="' . $this->esc($url) . '" target="_blank" rel="noopener">' . $this->esc($url) . '</a>' : ''),
            ],
            [
                'type' => 'html', 'name' => '',
                'html_content' => '<button type="button" class="btn btn-default" id="exportsevi-folders-btn"><i class="icon-folder-open"></i> ' . $this->l('Elegir otra carpeta') . '</button>'
                    . '<div id="exportsevi-folders" class="well" style="display:none;max-height:400px;overflow:auto;margin-top:10px"></div>',
            ],
            ['type' => 'text', 'label' => $this->l('Nombre del archivo'), 'name' => 'EXPORTSEVI_FILENAME', 'required' => true, 'desc' => $this->l('Acabado en .csv o .txt')],
        ], $this->settingsInputs('EXPORTSEVI_'), [
            $this->title('icon-envelope', $this->l('Avisos por correo')),
            $this->select($this->l('Resultado de las exportaciones'), 'EXPORTSEVI_EMAIL_NOTIFY', [0 => $this->l('No avisar'), 2 => $this->l('Solo cuando falle y cuando se recupere'), 1 => $this->l('En cada exportación')]),
            $this->select($this->l('Avisar si el stock deja de actualizarse'), 'EXPORTSEVI_ALERT_HOURS', [
                0 => $this->l('No avisar'), 1 => $this->l('Tras 1 hora de retraso'), 2 => $this->l('Tras 2 horas de retraso'), 6 => $this->l('Tras 6 horas de retraso'),
                12 => $this->l('Tras 12 horas de retraso'), 24 => $this->l('Tras 1 día de retraso'), 48 => $this->l('Tras 2 días de retraso'),
            ], $this->l('Vigila el CSV general y los de los clientes activos. Avisa aunque la tarea programada se haya parado.')),
            ['type' => 'text', 'label' => $this->l('Correo'), 'name' => 'EXPORTSEVI_EMAIL_ADDRESS', 'class' => 'fixed-width-xxl'],
            $this->title('icon-wrench', $this->l('Otros ajustes')),
            ['type' => 'text', 'label' => $this->l('Productos por lote'), 'name' => 'EXPORTSEVI_BATCH_SIZE', 'class' => 'fixed-width-sm', 'desc' => $this->l('De 100 a 5000. Menos productos gasta menos memoria.')],
            ['type' => 'text', 'label' => $this->l('Días que se guardan el historial y las lecturas'), 'name' => 'EXPORTSEVI_LOG_AUTO_DELETE', 'class' => 'fixed-width-sm', 'desc' => $this->l('0 = no borrar nunca')],
        ]);
        $values = $this->settingsValues('EXPORTSEVI_', $this->getEngine()->generalSettings());
        foreach (['GENERAL', 'FREQUENCY', 'HOUR', 'FOLDER', 'FILENAME', 'EMAIL_NOTIFY', 'ALERT_HOURS', 'EMAIL_ADDRESS', 'BATCH_SIZE', 'LOG_AUTO_DELETE'] as $key) {
            $values['EXPORTSEVI_' . $key] = Configuration::get('EXPORTSEVI_' . $key);
        }

        return $this->buildForm($this->l('CSV general y avisos'), 'icon-cogs', $inputs, $values, 'submit' . $this->name);
    }

    private function renderFeedForm($id_feed)
    {
        $feed = $id_feed ? $this->getEngine()->feed($id_feed) : null;
        if ($id_feed && !$feed) {
            return $this->displayError($this->l('Ese cliente ya no existe.')) . $this->backButton();
        }
        $inputs = array_merge([
            ['type' => 'hidden', 'name' => 'FEED_ID'],
            ['type' => 'text', 'label' => $this->l('Cliente'), 'name' => 'FEED_NAME', 'required' => true, 'class' => 'fixed-width-xxl'],
            $this->toggle($this->l('Activo'), 'FEED_ACTIVE', $this->l('Si lo apagas, su enlace deja de entregar el archivo')),
            $this->select($this->l('Cada cuánto se genera'), 'FEED_FREQUENCY', $this->frequencies(false), $this->l('La tarea programada debe llamar al menos así de a menudo. Si no llega, el archivo se genera cuando el cliente lo lee.')),
            $this->select($this->l('Hora'), 'FEED_HOUR', $this->hours(), $this->l('Solo para «Una vez al día»')),
        ], $this->settingsInputs('FEED_'));

        if (Tools::isSubmit('submitExportseviFeed')) {
            // No se pudo guardar: se conserva lo escrito
            $values = $this->settingsValues('FEED_', $this->readSettings('FEED_'));
            foreach (['FEED_ID', 'FEED_NAME', 'FEED_ACTIVE', 'FEED_FREQUENCY', 'FEED_HOUR'] as $key) {
                $values[$key] = Tools::getValue($key);
            }
        } else {
            $values = $this->settingsValues('FEED_', $feed ? ExportseviEngine::feedSettings($feed) : ExportseviEngine::defaultSettings()) + [
                'FEED_ID' => (int) $id_feed,
                'FEED_NAME' => $feed ? $feed['name'] : '',
                'FEED_ACTIVE' => $feed ? (int) $feed['active'] : 1,
                'FEED_FREQUENCY' => $feed ? (int) $feed['frequency'] : 60,
                'FEED_HOUR' => $feed ? (int) $feed['hour'] : 6,
            ];
        }

        return $this->backButton() . $this->buildForm($feed ? $this->l('Cliente:') . ' ' . $this->esc($feed['name']) : $this->l('Cliente nuevo'), 'icon-user', $inputs, $values, 'submitExportseviFeed');
    }

    private function backButton()
    {
        return '<p><a class="btn btn-default" href="' . $this->esc($this->moduleUrl()) . '"><i class="icon-arrow-left"></i> ' . $this->l('Volver') . '</a></p>';
    }

    /** Dirección pública del CSV general, o vacía si la carpeta está fuera de la tienda */
    private function publicUrl()
    {
        $path = $this->getEngine()->generalPath();
        $root = rtrim(_PS_ROOT_DIR_, '/') . '/';

        return $path !== '' && strpos($path, $root) === 0
            ? Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . ltrim(substr($path, strlen($root)), '/')
            : '';
    }

    /* ------------------------------------------------------------------ */
    /* Paneles                                                             */
    /* ------------------------------------------------------------------ */

    private function panel($icon, $title, $body, $footer = '')
    {
        return '<div class="panel"><div class="panel-heading"><i class="' . $icon . '"></i> ' . $title . '</div>' . $body
            . ($footer !== '' ? '<div class="panel-footer">' . $footer . '</div>' : '') . '</div>';
    }

    private function table(array $headers, array $rows)
    {
        $html = '<div class="table-responsive"><table class="table"><thead><tr><th>' . implode('</th><th>', $headers) . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><td>' . implode('</td><td>', $row) . '</td></tr>';
        }

        return $html . '</tbody></table></div>';
    }

    private function button($name, $value, $icon, $text, $confirm = '', $class = 'btn-default')
    {
        return '<form method="post" action="' . $this->esc($this->baseUrl()) . '" style="display:inline-block"'
            . ($confirm !== '' ? ' data-confirm="' . $this->esc($confirm) . '" onsubmit="return confirm(this.getAttribute(\'data-confirm\'))"' : '') . '>'
            . '<button type="submit" name="' . $name . '" value="' . $this->esc($value) . '" class="btn ' . $class . '"><i class="' . $icon . '"></i> ' . $text . '</button></form> ';
    }

    private function copyField($value)
    {
        return '<input type="text" class="form-control" readonly onclick="this.select()" value="' . $this->esc($value) . '">';
    }

    private function when($date)
    {
        $time = is_numeric($date) ? (int) $date : strtotime((string) $date);

        return $time ? date('d/m/Y H:i', $time) : '-';
    }

    private function renderWarnings()
    {
        $dupes = json_decode((string) Configuration::get('EXPORTSEVI_LAST_DUPES'), true);
        if (!is_array($dupes) || !$dupes || !(int) Configuration::get('EXPORTSEVI_GENERAL')) {
            return '';
        }
        $rows = [];
        foreach ($dupes as $ref => $names) {
            $rows[] = ['<code>' . $this->esc($ref) . '</code>', $this->esc(implode(' · ', (array) $names))];
        }

        return '<div class="alert alert-warning"><p><strong>' . sprintf($this->l('En la última exportación hay %d referencias repetidas.'), count($dupes)) . '</strong> '
            . $this->l('Quien lee el CSV solo puede quedarse con una línea por referencia, así que el stock del otro producto no se actualiza. Pon a cada producto su propia referencia.') . '</p>'
            . $this->table([$this->l('Referencia'), $this->l('Productos')], $rows) . '</div>';
    }

    private function renderActions()
    {
        $engine = $this->getEngine();
        $body = '';
        if ((int) Configuration::get('EXPORTSEVI_GENERAL')) {
            $last = (int) Configuration::get('EXPORTSEVI_LAST_OK');
            $body .= '<p>' . ($last ? $this->l('Última exportación correcta del CSV general:') . ' <strong>' . $this->when($last) . '</strong>' : $this->l('El CSV general todavía no se ha generado con esta versión.')) . '</p>'
                . '<div><button type="button" id="exportsevi-preview-btn" class="btn btn-default"><i class="icon-eye"></i> ' . $this->l('Vista previa') . '</button> '
                . $this->button('export_now', '1', 'icon-play', $this->l('Exportar ahora'), '', 'btn-primary');
            if ($engine->generalPath() !== '' && is_file($engine->generalPath())) {
                $body .= '<a class="btn btn-default" href="' . $this->esc($this->moduleUrl(['download_export' => 1])) . '"><i class="icon-download"></i> ' . $this->l('Descargar CSV') . '</a>';
            }
            $body .= '</div><div id="exportsevi-preview"></div><hr>';
        }
        $cron = $engine->url('cron', ['token' => Configuration::get('EXPORTSEVI_SECURITY_TOKEN')]);
        $body .= '<h4><i class="icon-time"></i> ' . $this->l('Tarea programada') . '</h4>'
            . '<p>' . $this->l('Haz que tu servidor llame a esta dirección cada 5 minutos. El módulo decide en cada llamada qué archivos toca generar.') . '</p>'
            . $this->copyField($cron)
            . '<p class="help-block">' . $this->l('Como comando:') . '</p>' . $this->copyField('curl -sL "' . $cron . '"') . $this->copyField('wget -q -O /dev/null "' . $cron . '"')
            . '<p class="help-block">' . (version_compare(_PS_VERSION_, '9.0.0', '>=')
                ? $this->l('La dirección antigua (modules/exportsevi/export.php) no funciona en PrestaShop 9. Usa esta.')
                : $this->l('La dirección antigua (modules/exportsevi/export.php) sigue funcionando.')) . '</p>'
            . $this->button('regenerate_token', '1', 'icon-refresh', $this->l('Cambiar el token'), $this->l('La dirección actual del cron dejará de funcionar. ¿Seguir?'));

        return $this->panel('icon-play-circle', $this->l('Exportar'), $body);
    }

    private function renderFeeds()
    {
        $engine = $this->getEngine();
        $feeds = $engine->feeds();
        $summary = $engine->hitSummary();
        $frequencies = $this->frequencies(false);
        $rows = [];
        foreach ($feeds as $feed) {
            $id = (int) $feed['id_feed'];
            $hits = isset($summary[$id]) ? $summary[$id] : ['today' => 0, 'week' => 0, 'last' => ''];
            $file = $feed['last_ok'] ? $this->when($feed['last_ok']) . '<br>' . (int) $feed['last_count'] . ' ' . $this->l('líneas') : $this->l('Sin generar');
            if ((string) $feed['last_error'] !== '') {
                $file .= '<br><span class="text-danger">' . $this->esc($feed['last_error']) . '</span>';
            }
            $rows[] = [
                '<strong>' . $this->esc($feed['name']) . '</strong><br>' . ($feed['active'] ? '<span class="label label-success">' . $this->l('Activo') . '</span>' : '<span class="label label-default">' . $this->l('Apagado') . '</span>'),
                $frequencies[$this->validFrequency($feed['frequency'], false)] . ((int) $feed['frequency'] === 1440 ? sprintf(' (%02d:00)', $feed['hour']) : ''),
                $file,
                ($hits['last'] ? $this->when($hits['last']) : $this->l('Nunca')) . '<br>' . sprintf($this->l('%1$d hoy, %2$d en 7 días'), $hits['today'], $hits['week']),
                $this->copyField($engine->feedUrl($feed)),
                '<a class="btn btn-default" href="' . $this->esc($this->moduleUrl(['feed_stats' => $id])) . '"><i class="icon-bar-chart"></i> ' . $this->l('Lecturas') . '</a> '
                    . '<a class="btn btn-default" href="' . $this->esc($this->moduleUrl(['feed_edit' => $id])) . '"><i class="icon-pencil"></i> ' . $this->l('Editar') . '</a> '
                    . $this->button('feed_run', $id, 'icon-play', $this->l('Generar'))
                    . (is_file($engine->feedPath($feed)) ? '<a class="btn btn-default" href="' . $this->esc($this->moduleUrl(['download_feed' => $id])) . '"><i class="icon-download"></i> ' . $this->l('Descargar') . '</a> ' : '')
                    . $this->button('feed_renew', $id, 'icon-key', $this->l('Cambiar enlace'), $this->l('El enlace actual de este cliente dejará de funcionar. ¿Seguir?'))
                    . $this->button('feed_delete', $id, 'icon-trash', $this->l('Borrar'), $this->l('Se borran el cliente, su archivo y sus estadísticas. ¿Seguir?')),
            ];
        }
        $body = '<p>' . $this->l('Cada cliente tiene su archivo, con sus filtros, sus columnas y su frecuencia. Solo se llega a él con su enlace privado, que vale para cualquier importador que lea una URL.') . '</p>'
            . ($rows
                ? $this->table([$this->l('Cliente'), $this->l('Se genera'), $this->l('Archivo'), $this->l('Última lectura'), $this->l('Enlace privado'), ''], $rows)
                : '<div class="alert alert-info">' . $this->l('Todavía no hay clientes.') . '</div>');

        return $this->panel('icon-group', $this->l('Archivos por cliente'), $body, '<a class="btn btn-primary" href="' . $this->esc($this->moduleUrl(['feed_edit' => 0])) . '"><i class="icon-plus"></i> ' . $this->l('Añadir cliente') . '</a>');
    }

    private function renderStats(array $feed)
    {
        $data = $this->getEngine()->hitDetail($feed['id_feed']);
        $name = $this->esc($feed['name']);
        $html = $this->backButton();
        if (!$data['last']) {
            return $html . $this->panel('icon-bar-chart', $this->l('Lecturas de') . ' ' . $name, '<div class="alert alert-info">' . $this->l('Nadie ha leído todavía este archivo.') . '</div>');
        }

        $days = [];
        foreach ($data['days'] as $day) {
            $days[] = [date('d/m/Y', strtotime($day['day'])), (int) $day['reads_ok'], (int) $day['unchanged'], date('H:i', strtotime($day['first'])), date('H:i', strtotime($day['last']))];
        }
        $counts = array_fill(0, 24, 0);
        foreach ($data['hours'] as $hour) {
            $counts[(int) $hour['h']] = (int) $hour['n'];
        }
        $hourHeaders = [];
        foreach (array_keys($counts) as $hour) {
            $hourHeaders[] = sprintf('%02d', $hour);
        }
        $html .= $this->panel('icon-bar-chart', $this->l('Lecturas de') . ' ' . $name,
            ($data['every'] ? '<p>' . sprintf($this->l('En sus últimas lecturas lo lee cada %s de media.'), '<strong>' . ($data['every'] < 120 ? $data['every'] . ' min' : round($data['every'] / 60) . ' h') . '</strong>') . '</p>' : '')
            . ($days ? '<h4>' . $this->l('Últimos 14 días') . '</h4>' . $this->table([$this->l('Día'), $this->l('Lecturas'), $this->l('Sin cambios'), $this->l('Primera'), $this->l('Última')], $days)
                . '<p class="help-block">' . $this->l('«Sin cambios»: el importador preguntó y su copia seguía al día, así que no volvió a descargarla.') . '</p>' : '')
            . '<h4>' . $this->l('Lecturas por hora del día (últimos 7 días)') . '</h4>' . $this->table($hourHeaders, [$counts]));

        $readers = [];
        foreach ($data['readers'] as $reader) {
            $readers[] = [$this->esc($reader['ip']), $this->esc($reader['user_agent'] ?: '-'), (int) $reader['n'], $this->when($reader['first']), $this->when($reader['last'])];
        }
        $html .= $this->panel('icon-desktop', $this->l('Desde dónde lo lee (últimos 30 días)'), $this->table(['IP', $this->l('Programa'), $this->l('Peticiones'), $this->l('Primera'), $this->l('Última')], $readers));

        $results = [
            200 => $this->l('Descargado'),
            304 => $this->l('Sin cambios'),
            403 => $this->l('Rechazado: cliente apagado'),
            503 => $this->l('Sin archivo disponible'),
        ];
        $last = [];
        foreach ($data['last'] as $hit) {
            $status = (int) $hit['status'];
            $last[] = [
                date('d/m/Y H:i:s', strtotime($hit['date_add'])),
                isset($results[$status]) ? $results[$status] . ($hit['method'] === 'HEAD' ? ' (' . $this->l('solo cabeceras') . ')' : '') : $status,
                $this->esc($hit['ip']),
                $this->esc($hit['user_agent'] ?: '-'),
            ];
        }

        return $html . $this->panel('icon-list', $this->l('Últimas 30 peticiones'), $this->table([$this->l('Fecha'), $this->l('Resultado'), 'IP', $this->l('Programa')], $last));
    }

    private function renderHistory()
    {
        $logs = Db::getInstance()->executeS('SELECT l.*, f.name AS feed_name FROM `' . _DB_PREFIX_ . 'exportsevi_log` l
            LEFT JOIN `' . _DB_PREFIX_ . 'exportsevi_feed` f ON f.id_feed = l.id_feed
            ORDER BY l.id_export DESC LIMIT 20', true, false);
        if (!$logs) {
            return $this->panel('icon-list', $this->l('Historial'), '<div class="alert alert-info">' . $this->l('Todavía no hay exportaciones.') . '</div>');
        }
        $types = ['manual' => $this->l('Manual'), 'cron' => $this->l('Cron'), 'lectura' => $this->l('Al leerlo')];
        $rows = [];
        foreach ($logs as $log) {
            $ok = $log['status'] === 'success';
            $rows[] = [
                $this->when($log['export_date']),
                (int) $log['id_feed'] ? $this->esc($log['feed_name'] ?: $this->l('Cliente borrado')) : $this->l('CSV general'),
                (int) $log['products_count'],
                isset($types[$log['export_type']]) ? $types[$log['export_type']] : $this->esc($log['export_type']),
                '<span class="label label-' . ($ok ? 'success' : 'danger') . '">' . ($ok ? $this->l('Correcta') : $this->l('Fallida')) . '</span>',
                $this->esc($log['message']),
            ];
        }

        return $this->panel('icon-list', $this->l('Historial (últimas 20)'),
            $this->table([$this->l('Fecha'), $this->l('Archivo'), $this->l('Líneas'), $this->l('Tipo'), $this->l('Estado'), $this->l('Detalle')], $rows),
            $this->button('delete_logs', '1', 'icon-trash', $this->l('Borrar el historial'), $this->l('¿Borrar todo el historial de exportaciones?')));
    }

    /** Explorador de carpetas: se pide al pulsar el botón, no al abrir la configuración */
    private function listPSDirectories($path, $level = 0, $max_level = 3)
    {
        $html = '';
        if ($level > $max_level) return $html;

        // Nunca fuera de la tienda
        $real_root = realpath(_PS_ROOT_DIR_);
        $real_path = realpath($path);

        if (!$real_path || strpos($real_path . '/', $real_root . '/') !== 0) {
            return $html;
        }

        $path = rtrim($path, '/') . '/';
        $folder_name = $level === 0 ? $this->l('Carpeta de la tienda') : basename(rtrim($path, '/'));
        $writable = is_writable($path);
        $writable_class = $writable ? 'folder-writable' : 'folder-not-writable';
        $writable_icon = $writable ? '✓' : '✗';

        // Subcarpetas
        $dirs = [];
        if (is_readable($path)) {
            if ($handle = opendir($path)) {
                while (($file = readdir($handle)) !== false) {
                    if ($file != '.' && $file != '..' && is_dir($path . $file) &&
                        !in_array($file, ['.git', '.svn', 'node_modules', '.idea', '__pycache__'])) {
                        $dirs[] = $file;
                    }
                }
                closedir($handle);
            }
        }

        // Primero las más usadas
        $priority_dirs = ['modules', 'upload', 'download', 'img', 'var', 'cache', 'log', 'exports', 'files'];
        $sorted_dirs = [];
        foreach ($priority_dirs as $priority) {
            if (in_array($priority, $dirs)) {
                $sorted_dirs[] = $priority;
                $dirs = array_diff($dirs, [$priority]);
            }
        }
        sort($dirs);
        $dirs = array_merge($sorted_dirs, $dirs);

        $has_subdirs = count($dirs) > 0;

        $html .= '<div class="folder-line">';

        if ($has_subdirs) {
            $html .= '<span class="folder-toggle">+</span>';
        } else {
            $html .= '<span style="display:inline-block;width:20px;"></span>';
        }

        $html .= '<span class="folder-name ' . $writable_class . '" data-path="' . $this->esc($path) . '">';
        $html .= '<i class="icon-folder"></i> ' . htmlspecialchars($folder_name) . ' ' . $writable_icon;
        $html .= '</span>';

        if ($has_subdirs) {
            $html .= '<div class="folder-children">';
            foreach ($dirs as $dir) {
                $html .= $this->listPSDirectories($path . $dir, $level + 1, $max_level);
            }
            $html .= '</div>';
        }

        $html .= '</div>';

        return $html;
    }

    private function renderAssets()
    {
        $urls = json_encode(['preview' => $this->moduleUrl(['preview_export' => 1]), 'folders' => $this->moduleUrl(['list_folders' => 1])], JSON_HEX_TAG | JSON_HEX_AMP);

        return '<style>
        #exportsevi-folders .folder-toggle, #exportsevi-folders .folder-name { cursor: pointer; }
        #exportsevi-folders .folder-toggle { display: inline-block; width: 20px; text-align: center; font-weight: bold; }
        #exportsevi-folders .folder-children { margin-left: 20px; display: none; }
        #exportsevi-folders .folder-children.open { display: block; }
        #exportsevi-folders .folder-not-writable { color: #c05c67; }
        </style>
        <script>
        (function () {
            var urls = ' . $urls . ';
            var preview = document.getElementById("exportsevi-preview");
            var previewBtn = document.getElementById("exportsevi-preview-btn");
            if (previewBtn) {
                previewBtn.addEventListener("click", function () {
                    previewBtn.disabled = true;
                    fetch(urls.preview, {credentials: "same-origin"})
                        .then(function (r) { return r.json(); })
                        .then(function (data) {
                            if (!data.success) {
                                preview.innerHTML = "<div class=\"alert alert-danger\">" + data.message + "</div>";
                                return;
                            }
                            preview.innerHTML = "<p>Primeras " + data.rows.length + " líneas de " + data.total + "</p><div class=\"table-responsive\"><table class=\"table\"><thead><tr><th>"
                                + data.headers.join("</th><th>") + "</th></tr></thead><tbody>"
                                + data.rows.map(function (row) { return "<tr><td>" + row.join("</td><td>") + "</td></tr>"; }).join("") + "</tbody></table></div>";
                        })
                        .catch(function (e) {
                            preview.innerHTML = "<div class=\"alert alert-danger\">No se pudo cargar la vista previa: la tienda no ha contestado con datos válidos.</div>";
                        })
                        .then(function () { previewBtn.disabled = false; });
                });
            }

            var folders = document.getElementById("exportsevi-folders");
            var foldersBtn = document.getElementById("exportsevi-folders-btn");
            if (!folders || !foldersBtn) {
                return;
            }
            var toggle = function (button) {
                var children = button.parentNode.querySelector(".folder-children");
                if (children) {
                    button.textContent = children.classList.toggle("open") ? "-" : "+";
                }
            };
            foldersBtn.addEventListener("click", function () {
                if (folders.style.display !== "none") {
                    folders.style.display = "none";
                    return;
                }
                folders.style.display = "block";
                if (folders.innerHTML !== "") {
                    return;
                }
                folders.textContent = "Cargando...";
                fetch(urls.folders, {credentials: "same-origin"})
                    .then(function (r) { return r.text(); })
                    .then(function (html) {
                        folders.innerHTML = html;
                        var first = folders.querySelector(".folder-toggle");
                        if (first) {
                            toggle(first);
                        }
                    })
                    .catch(function () { folders.textContent = "No se pudieron cargar las carpetas."; });
            });
            folders.addEventListener("click", function (event) {
                var button = event.target.closest(".folder-toggle");
                var name = event.target.closest(".folder-name");
                if (button) {
                    toggle(button);
                } else if (name) {
                    document.getElementsByName("EXPORTSEVI_FOLDER")[0].value = name.getAttribute("data-path");
                    folders.style.display = "none";
                }
            });
        })();
        </script>';
    }
}
