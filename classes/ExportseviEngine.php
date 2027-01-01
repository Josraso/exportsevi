<?php
/**
 * Motor de ExportSevi: lectura del catálogo, escritura de los CSV, archivos por cliente,
 * estadísticas de lectura y avisos por correo.
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class ExportseviEngine
{
    /** Versión de las tablas y ajustes: si no coincide con la guardada, se reparan solos (subida por FTP) */
    const SCHEMA = '1.1.0';

    /** Cada cuántos segundos se mira si el stock ha dejado de actualizarse */
    const ALERT_EVERY = 300;

    /** Segundos de margen para las llamadas del cron que se adelantan */
    const EARLY = 60;

    /** Segundos de más antes de avisar, para no adelantarse a una llamada del cron que está a punto de entrar */
    const ALERT_GRACE = 600;

    /** @var ExportSevi */
    private $module;

    /** @var resource|null */
    private $lock;

    public function __construct($module)
    {
        $this->module = $module;
    }

    /* ------------------------------------------------------------------ */
    /* Tablas, ajustes y carpeta privada                                   */
    /* ------------------------------------------------------------------ */

    /** Crea lo que falte tras subir los archivos sin reinstalar. Barato si ya está al día. */
    public function ensureReady()
    {
        if ((string) Configuration::get('EXPORTSEVI_SCHEMA') === self::SCHEMA) {
            return true;
        }
        if (!$this->installTables()) {
            return false;
        }
        // Antes solo existía «un correo en cada exportación»: pasa a «solo si falla»
        if ((string) Configuration::get('EXPORTSEVI_EMAIL_NOTIFY') === '1') {
            Configuration::updateValue('EXPORTSEVI_EMAIL_NOTIFY', 2);
        }
        $this->module->setDefaults();
        Configuration::updateValue('EXPORTSEVI_SCHEMA', self::SCHEMA);

        return true;
    }

    public function installTables()
    {
        $db = Db::getInstance();
        $tail = ' ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4';
        $queries = [
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'exportsevi_log` (
                `id_export` int(11) NOT NULL AUTO_INCREMENT,
                `export_date` datetime NOT NULL,
                `products_count` int(11) NOT NULL,
                `file_path` varchar(255) NOT NULL,
                `status` enum("success","error") NOT NULL,
                `message` text,
                `export_type` varchar(16) NOT NULL DEFAULT "manual",
                `id_feed` int(11) NOT NULL DEFAULT 0,
                PRIMARY KEY (`id_export`),
                KEY `export_date` (`export_date`)
            )' . $tail,
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'exportsevi_feed` (
                `id_feed` int(11) NOT NULL AUTO_INCREMENT,
                `name` varchar(100) NOT NULL,
                `token` varchar(64) NOT NULL,
                `file_key` varchar(64) NOT NULL,
                `active` tinyint(1) NOT NULL DEFAULT 1,
                `settings` text NOT NULL,
                `frequency` int(11) NOT NULL DEFAULT 60,
                `hour` tinyint(2) NOT NULL DEFAULT 6,
                `dirty` tinyint(1) NOT NULL DEFAULT 1,
                `created` int(11) NOT NULL DEFAULT 0,
                `last_ok` int(11) NOT NULL DEFAULT 0,
                `last_try` int(11) NOT NULL DEFAULT 0,
                `last_count` int(11) NOT NULL DEFAULT 0,
                `last_error` text,
                PRIMARY KEY (`id_feed`),
                UNIQUE KEY `token` (`token`)
            )' . $tail,
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'exportsevi_hit` (
                `id_hit` int(11) NOT NULL AUTO_INCREMENT,
                `id_feed` int(11) NOT NULL,
                `date_add` datetime NOT NULL,
                `ip` varchar(45) NOT NULL DEFAULT "",
                `user_agent` varchar(190) NOT NULL DEFAULT "",
                `method` varchar(8) NOT NULL DEFAULT "GET",
                `status` int(11) NOT NULL,
                PRIMARY KEY (`id_hit`),
                KEY `feed_date` (`id_feed`, `date_add`)
            )' . $tail,
        ];
        foreach ($queries as $sql) {
            if (!$db->execute($sql)) {
                return false;
            }
        }
        // Historial creado por una versión anterior
        if (!$db->executeS('SHOW COLUMNS FROM `' . _DB_PREFIX_ . 'exportsevi_log` LIKE "id_feed"', true, false)) {
            return $db->execute('ALTER TABLE `' . _DB_PREFIX_ . 'exportsevi_log`
                ADD `id_feed` int(11) NOT NULL DEFAULT 0,
                MODIFY `export_type` varchar(16) NOT NULL DEFAULT "manual"');
        }

        return true;
    }

    public function uninstall()
    {
        foreach (glob($this->dataDir(false) . '*-*.csv*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (['log', 'feed', 'hit'] as $table) {
            Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'exportsevi_' . $table . '`');
        }
    }

    /**
     * Carpeta de los archivos por cliente: dentro de download/, que PrestaShop ya cierra a la web. Además el nombre
     * de cada archivo lleva una clave al azar, por si el servidor sirve los archivos sin mirar el .htaccess (nginx).
     */
    private function dataDir($create = true)
    {
        $dir = _PS_DOWNLOAD_DIR_ . 'exportsevi/';
        if ($create && !is_dir($dir)) {
            if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new Exception('No se puede crear la carpeta ' . $dir . ' (permisos).');
            }
            @copy(dirname(__FILE__) . '/index.php', $dir . 'index.php');
            @file_put_contents($dir . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n");
        }

        return $dir;
    }

    /* ------------------------------------------------------------------ */
    /* Ajustes de una exportación                                          */
    /* ------------------------------------------------------------------ */

    /** Columnas opcionales: clave => cabecera en el CSV. Se añaden a la derecha de las cuatro de siempre. */
    public static function extraColumns()
    {
        return [
            'price_te' => 'Precio sin IVA',
            'price_ti' => 'Precio con IVA',
            'sale_te' => 'Oferta sin IVA',
            'sale_ti' => 'Oferta con IVA',
            'ean13' => 'EAN13',
        ];
    }

    public static function defaultSettings()
    {
        return [
            'PRODUCT_STATUS' => 'active',
            'FILTER_CATEGORY' => '',
            'FILTER_MANUFACTURER' => '',
            'FILTER_PRICE_MIN' => '',
            'FILTER_PRICE_MAX' => '',
            'CSV_DELIMITER' => ';',
            'CSV_ENCODING' => 'UTF-8',
            'DECIMAL' => '.',
            'COLUMNS' => '',
        ];
    }

    /** Ajustes del CSV general */
    public function generalSettings()
    {
        $settings = self::defaultSettings();
        foreach ($settings as $key => $default) {
            $value = Configuration::get('EXPORTSEVI_' . $key);
            if ($value !== false && $value !== null && $value !== '') {
                $settings[$key] = $value;
            }
        }

        return $settings;
    }

    public static function feedSettings(array $feed)
    {
        $saved = json_decode((string) $feed['settings'], true);

        return array_merge(self::defaultSettings(), is_array($saved) ? $saved : []);
    }

    private function columnsOf(array $settings)
    {
        $wanted = explode(',', (string) $settings['COLUMNS']);

        return array_values(array_intersect(array_keys(self::extraColumns()), $wanted));
    }

    public function headers(array $settings)
    {
        $labels = self::extraColumns();
        $headers = ['Referencias Completas', 'Referencias Filtradas', 'Nombre', 'Stock'];
        foreach ($this->columnsOf($settings) as $column) {
            $headers[] = $labels[$column];
        }

        return $headers;
    }

    /* ------------------------------------------------------------------ */
    /* Lectura del catálogo                                                */
    /* ------------------------------------------------------------------ */

    /** Consulta que, si falla, da error: un fallo no puede parecer «no hay más productos» */
    private function select($sql)
    {
        $rows = Db::getInstance()->executeS($sql, true, false);
        if (!is_array($rows)) {
            throw new Exception('Error de base de datos al leer el catálogo: ' . Db::getInstance()->getMsgError());
        }

        return $rows;
    }

    private function idShop()
    {
        return (int) Context::getContext()->shop->id;
    }

    /** FROM + asociación con la tienda actual: fuera los restos de otras tiendas */
    private function productFromSql()
    {
        return _DB_PREFIX_ . 'product p
            INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps ON (ps.id_product = p.id_product AND ps.id_shop = ' . $this->idShop() . ')';
    }

    private function filtersSql(array $settings)
    {
        $sql = '';
        if ($settings['PRODUCT_STATUS'] === 'active') {
            $sql = ' AND ps.active = 1';
        } elseif ($settings['PRODUCT_STATUS'] === 'inactive') {
            $sql = ' AND ps.active = 0';
        }
        $categories = array_filter(array_map('intval', explode(',', (string) $settings['FILTER_CATEGORY'])));
        if ($categories) {
            $sql .= ' AND EXISTS (SELECT 1 FROM ' . _DB_PREFIX_ . 'category_product cp
                WHERE cp.id_product = p.id_product AND cp.id_category IN (' . implode(',', $categories) . '))';
        }
        $manufacturers = array_filter(array_map('intval', explode(',', (string) $settings['FILTER_MANUFACTURER'])));
        if ($manufacturers) {
            $sql .= ' AND p.id_manufacturer IN (' . implode(',', $manufacturers) . ')';
        }
        $min = (float) str_replace(',', '.', (string) $settings['FILTER_PRICE_MIN']);
        $max = (float) str_replace(',', '.', (string) $settings['FILTER_PRICE_MAX']);
        if ($min > 0) {
            $sql .= ' AND ps.price >= ' . number_format($min, 6, '.', '');
        }
        if ($max > 0) {
            $sql .= ' AND ps.price <= ' . number_format($max, 6, '.', '');
        }

        return $sql;
    }

    private function noCombinationSql()
    {
        return ' AND NOT EXISTS (SELECT 1 FROM ' . _DB_PREFIX_ . 'product_attribute pa0
            INNER JOIN ' . _DB_PREFIX_ . 'product_attribute_shop pas0 ON (pas0.id_product_attribute = pa0.id_product_attribute AND pas0.id_shop = ' . $this->idShop() . ')
            WHERE pa0.id_product = p.id_product)';
    }

    /** Líneas que tendrá el CSV (para la vista previa) */
    public function countRows(array $settings)
    {
        $where = $this->filtersSql($settings);
        $simple = $this->select('SELECT COUNT(*) AS n FROM ' . $this->productFromSql() . ' WHERE 1=1' . $where . $this->noCombinationSql());
        $combinations = $this->select('SELECT COUNT(*) AS n FROM ' . _DB_PREFIX_ . 'product_attribute pa
            INNER JOIN ' . _DB_PREFIX_ . 'product_attribute_shop pas ON (pas.id_product_attribute = pa.id_product_attribute AND pas.id_shop = ' . $this->idShop() . ')
            INNER JOIN ' . _DB_PREFIX_ . 'product p ON p.id_product = pa.id_product
            INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps ON (ps.id_product = p.id_product AND ps.id_shop = ' . $this->idShop() . ')
            WHERE 1=1' . $where);

        return (int) $simple[0]['n'] + (int) $combinations[0]['n'];
    }

    /**
     * Líneas del CSV: primero los productos sin combinaciones y luego cada combinación (el producto padre no tiene
     * línea propia, para no contar el stock dos veces). Se lee por lotes, avanzando por identificador.
     *
     * @param int $limit 0 = todas
     *
     * @return Generator filas en el mismo orden que headers()
     */
    public function rows(array $settings, $limit = 0)
    {
        $id_lang = (int) Configuration::get('PS_LANG_DEFAULT');
        $id_shop = $this->idShop();
        $batch = max(100, min(5000, (int) Configuration::get('EXPORTSEVI_BATCH_SIZE') ?: 500));
        $where = $this->filtersSql($settings);
        $stockShop = StockAvailable::addSqlShopRestriction(null, null, 'sa');
        $columns = $this->columnsOf($settings);
        $sent = 0;

        // Listas de atributos largas sin cortar
        Db::getInstance()->execute('SET SESSION group_concat_max_len = 10000');

        $last = 0;
        do {
            $rows = $this->select('SELECT p.id_product, p.reference AS product_reference, p.ean13, pl.name AS product_name, sa.quantity AS stock
                FROM ' . $this->productFromSql() . '
                LEFT JOIN ' . _DB_PREFIX_ . 'product_lang pl ON (p.id_product = pl.id_product AND pl.id_lang = ' . $id_lang . ' AND pl.id_shop = ' . $id_shop . ')
                LEFT JOIN ' . _DB_PREFIX_ . 'stock_available sa ON (p.id_product = sa.id_product AND sa.id_product_attribute = 0' . $stockShop . ')
                WHERE p.id_product > ' . (int) $last . $where . $this->noCombinationSql() . '
                ORDER BY p.id_product
                LIMIT ' . (int) $batch);
            foreach ($rows as $row) {
                $last = (int) $row['id_product'];
                yield array_merge([
                    (string) $row['product_reference'],
                    (string) $row['product_reference'],
                    (string) $row['product_name'],
                    (string) (int) $row['stock'],
                ], $this->extraCells($columns, $settings, $last, 0, $row['ean13']));
                if ($limit && ++$sent >= $limit) {
                    return;
                }
            }
            $this->freePriceCache($columns);
        } while (count($rows) === $batch);

        $lastProduct = 0;
        $lastCombination = 0;
        do {
            $rows = $this->select('SELECT pa.id_product, pa.id_product_attribute, pa.ean13, p.reference AS product_reference, pl.name AS product_name,
                    pa.reference AS combination_reference, sa.quantity AS stock,
                    GROUP_CONCAT(CONCAT(agl.name, ": ", al.name) ORDER BY a.id_attribute_group, a.position SEPARATOR " - ") AS attributes
                FROM ' . _DB_PREFIX_ . 'product_attribute pa
                INNER JOIN ' . _DB_PREFIX_ . 'product_attribute_shop pas ON (pas.id_product_attribute = pa.id_product_attribute AND pas.id_shop = ' . $id_shop . ')
                INNER JOIN ' . _DB_PREFIX_ . 'product p ON p.id_product = pa.id_product
                INNER JOIN ' . _DB_PREFIX_ . 'product_shop ps ON (ps.id_product = p.id_product AND ps.id_shop = ' . $id_shop . ')
                LEFT JOIN ' . _DB_PREFIX_ . 'product_lang pl ON (p.id_product = pl.id_product AND pl.id_lang = ' . $id_lang . ' AND pl.id_shop = ' . $id_shop . ')
                LEFT JOIN ' . _DB_PREFIX_ . 'stock_available sa ON (pa.id_product = sa.id_product AND pa.id_product_attribute = sa.id_product_attribute' . $stockShop . ')
                LEFT JOIN ' . _DB_PREFIX_ . 'product_attribute_combination pac ON pa.id_product_attribute = pac.id_product_attribute
                LEFT JOIN ' . _DB_PREFIX_ . 'attribute a ON pac.id_attribute = a.id_attribute
                LEFT JOIN ' . _DB_PREFIX_ . 'attribute_lang al ON (a.id_attribute = al.id_attribute AND al.id_lang = ' . $id_lang . ')
                LEFT JOIN ' . _DB_PREFIX_ . 'attribute_group_lang agl ON (a.id_attribute_group = agl.id_attribute_group AND agl.id_lang = ' . $id_lang . ')
                WHERE (pa.id_product > ' . (int) $lastProduct . ' OR (pa.id_product = ' . (int) $lastProduct . ' AND pa.id_product_attribute > ' . (int) $lastCombination . '))' . $where . '
                GROUP BY pa.id_product_attribute
                ORDER BY pa.id_product, pa.id_product_attribute
                LIMIT ' . (int) $batch);
            foreach ($rows as $row) {
                $lastProduct = (int) $row['id_product'];
                $lastCombination = (int) $row['id_product_attribute'];
                $name = (string) $row['product_name'];
                if (!empty($row['attributes'])) {
                    $name .= ' - ' . $row['attributes'];
                }
                // SOLO las combinaciones: referencia del padre en la columna 1 y la de la combinación en la 2
                yield array_merge([
                    (string) $row['product_reference'],
                    (string) $row['combination_reference'],
                    $name,
                    (string) (int) $row['stock'],
                ], $this->extraCells($columns, $settings, $lastProduct, $lastCombination, $row['ean13']));
                if ($limit && ++$sent >= $limit) {
                    return;
                }
            }
            $this->freePriceCache($columns);
        } while (count($rows) === $batch);
    }

    private function extraCells(array $columns, array $settings, $id_product, $id_product_attribute, $ean13)
    {
        $cells = [];
        $prices = [];
        foreach ($columns as $column) {
            if ($column === 'ean13') {
                $cells[] = (string) $ean13;
                continue;
            }
            $tax = substr($column, -3) === '_ti';
            $key = $tax ? 'ti' : 'te';
            if (!isset($prices[$key])) {
                $prices[$key] = $this->price($id_product, $id_product_attribute, $tax, false);
            }
            $value = $prices[$key];
            if (strpos($column, 'sale_') === 0) {
                $sale = $this->price($id_product, $id_product_attribute, $tax, true);
                // Sin oferta, la celda va vacía
                $value = $sale < $value - 0.000001 ? $sale : null;
            }
            $cells[] = $value === null ? '' : number_format($value, $tax ? 2 : 6, $settings['DECIMAL'] === ',' ? ',' : '.', '');
        }

        return $cells;
    }

    /**
     * Precio que ve en la tienda un visitante sin identificar, en el país y la moneda de la tienda. Se usa
     * priceCalculation() porque getPriceStatic() necesita un carrito, y en el cron no lo hay.
     */
    private function price($id_product, $id_product_attribute, $tax, $reduction)
    {
        $specific = null;

        return (float) Product::priceCalculation(
            $this->idShop(),
            (int) $id_product,
            (int) $id_product_attribute,
            (int) Configuration::get('PS_COUNTRY_DEFAULT'),
            0,
            '0',
            (int) Configuration::get('PS_CURRENCY_DEFAULT'),
            (int) Configuration::get('PS_UNIDENTIFIED_GROUP'),
            1,
            $tax && !Tax::excludeTaxeOption(),
            6,
            false,
            $reduction,
            true,
            $specific,
            true
        );
    }

    private function freePriceCache(array $columns)
    {
        if (array_diff($columns, ['ean13'])) {
            Product::flushPriceCache();
        }
    }

    /* ------------------------------------------------------------------ */
    /* Escritura del CSV                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * Escribe el CSV aparte y, si todo ha ido bien, sustituye al anterior de golpe. Con cualquier fallo (o sin
     * productos) da error y el archivo anterior se queda como estaba.
     *
     * @return array [líneas, referencias repetidas]
     */
    private function writeCsv($filepath, array $settings)
    {
        foreach (glob($filepath . '.tmp-*') ?: [] as $old) {
            // restos de una exportación que se cortó
            if ((int) @filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
        $delimiter = $settings['CSV_DELIMITER'];
        $encoding = $settings['CSV_ENCODING'];
        $tmppath = $filepath . '.tmp-' . getmypid();
        $file = @fopen($tmppath, 'w');
        if (!$file) {
            throw new Exception('No se puede crear el archivo ' . $tmppath . ': el usuario del servidor web no puede escribir en ' . dirname($filepath) . '.');
        }

        @set_time_limit(0);
        $count = 0;
        $refs = [];
        try {
            if ($encoding === 'UTF-8') {
                // Para que Excel reconozca los acentos
                fwrite($file, "\xEF\xBB\xBF");
            }
            $this->putLine($file, $this->headers($settings), $delimiter, $encoding, $filepath);
            foreach ($this->rows($settings) as $row) {
                $ref = trim($row[1]);
                if ($ref !== '') {
                    $refs[$ref][] = $row[2];
                }
                $this->putLine($file, $row, $delimiter, $encoding, $filepath);
                ++$count;
            }
            if (!$count) {
                throw new Exception('No ha salido ningún producto con estos filtros. No se ha cambiado el archivo anterior.');
            }
            $closed = fclose($file);
            $file = null;
            if (!$closed) {
                throw new Exception('No se pudo terminar de escribir ' . $filepath . ' (¿disco lleno?).');
            }
            $this->replaceFile($tmppath, $filepath);
        } catch (Exception $e) {
            $this->discard($file, $tmppath);
            throw $e;
        } catch (Throwable $e) {
            $this->discard($file, $tmppath);
            throw $e;
        }

        $dupes = [];
        foreach ($refs as $ref => $names) {
            if (count($names) > 1) {
                $dupes[$ref] = $names;
            }
        }

        return [$count, $dupes];
    }

    private function discard($file, $tmppath)
    {
        if (is_resource($file)) {
            fclose($file);
        }
        if (is_file($tmppath)) {
            @unlink($tmppath);
        }
    }

    private function putLine($file, array $row, $delimiter, $encoding, $filepath)
    {
        if ($encoding !== 'UTF-8') {
            foreach ($row as $i => $cell) {
                $row[$i] = mb_convert_encoding($cell, $encoding, 'UTF-8');
            }
        }
        // El último parámetro es el valor de siempre; PHP 8.4 obliga a ponerlo
        if (fputcsv($file, $row, $delimiter, '"', '\\') === false) {
            throw new Exception('No se puede escribir en ' . $filepath . ' (¿disco lleno?).');
        }
    }

    /**
     * rename() sustituye de golpe y vale aunque el archivo anterior sea de otro usuario; si no se puede, se copia
     * encima. Si tampoco, error con el motivo.
     */
    private function replaceFile($tmppath, $filepath)
    {
        clearstatcache();
        if (@rename($tmppath, $filepath)) {
            @chmod($filepath, 0644);

            return;
        }
        if (@copy($tmppath, $filepath)) {
            @unlink($tmppath);

            return;
        }
        $owner = '';
        if (is_file($filepath) && function_exists('posix_getpwuid') && ($pw = @posix_getpwuid(fileowner($filepath)))) {
            $owner = ' (el archivo actual es del usuario «' . $pw['name'] . '»)';
        }

        throw new Exception('No se puede sustituir ' . $filepath . $owner . ': sigue el archivo anterior con el stock viejo. Bórralo o corrige sus permisos.');
    }

    /* ------------------------------------------------------------------ */
    /* Exportaciones: general, por cliente y cron                          */
    /* ------------------------------------------------------------------ */

    /** Solo una exportación a la vez. Si el proceso muere, el sistema suelta el bloqueo solo. */
    private function lock($wait = 0)
    {
        try {
            $path = $this->dataDir() . 'export.lock';
        } catch (Exception $e) {
            return true; // sin carpeta privada el CSV general debe seguir saliendo
        }
        $handle = @fopen($path, 'c');
        if (!$handle) {
            return true;
        }
        $until = time() + $wait;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (time() >= $until) {
                fclose($handle);

                return false;
            }
            usleep(300000);
        }
        $this->lock = $handle;

        return true;
    }

    private function unlock()
    {
        if (is_resource($this->lock)) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
        }
        $this->lock = null;
    }

    /** ¿Toca ya? Las horas van ancladas al reloj (cada hora = en punto), para que no se vayan desplazando. */
    public static function isDue($frequency, $hour, $lastOk, $lastTry, $now)
    {
        $frequency = (int) $frequency;
        if ($frequency <= 0) {
            return true;
        }
        // Una llamada que entra hasta un minuto antes de la hora vale como la de esa hora
        $now += self::EARLY;
        $lastOk += self::EARLY;
        $lastTry += self::EARLY;
        if ($frequency >= 1440) {
            $slot = strtotime(date('Y-m-d', $now) . sprintf(' %02d:00:00', (int) $hour));
            if ($slot > $now) {
                $slot = strtotime('-1 day', $slot);
            }
        } else {
            $midnight = strtotime(date('Y-m-d', $now) . ' 00:00:00');
            $slot = $midnight + (int) floor(($now - $midnight) / ($frequency * 60)) * $frequency * 60;
        }
        if ($lastOk >= $slot) {
            return false;
        }

        // Si la última falló, se reintenta a los 10 minutos (o antes, si la frecuencia es menor)
        return $lastTry <= $lastOk || $now - $lastTry >= min(600, $frequency * 60) - 30;
    }

    public static function unsafeFilename($filename)
    {
        return !preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]*$/', $filename)
            || preg_match('/\.(php\d*|phtml|pht|phar|phps|shtml|cgi|pl|py|sh|ini|inc)(\.|$)/i', $filename);
    }

    /** Ruta del CSV general, o cadena vacía si no está configurado o el nombre no es seguro */
    public function generalPath()
    {
        $folder = (string) Configuration::get('EXPORTSEVI_FOLDER');
        $filename = (string) Configuration::get('EXPORTSEVI_FILENAME');

        return $folder === '' || $filename === '' || self::unsafeFilename($filename) ? '' : rtrim($folder, '/') . '/' . $filename;
    }

    public function exportGeneral($type)
    {
        if (!$this->lock($type === 'cron' ? 0 : 10)) {
            return ['success' => false, 'message' => 'Ya hay otra exportación en marcha. Espera a que termine y vuelve a probar.'];
        }
        $result = $this->runGeneral($type);
        $this->unlock();

        return $result;
    }

    private function runGeneral($type)
    {
        $this->purge();
        $filepath = $this->generalPath();
        $settings = $this->generalSettings();

        return $this->run(0, 'CSV general', $type, $filepath, $settings);
    }

    public function exportFeed(array $feed, $type)
    {
        if (!$this->lock(10)) {
            return ['success' => false, 'message' => 'Ya hay otra exportación en marcha. Espera a que termine y vuelve a probar.'];
        }
        $result = $this->runFeed($feed, $type);
        $this->unlock();

        return $result;
    }

    private function runFeed(array $feed, $type)
    {
        return $this->run((int) $feed['id_feed'], $feed['name'], $type, $this->feedPath($feed), self::feedSettings($feed));
    }

    private function run($id_feed, $name, $type, $filepath, array $settings)
    {
        $start = microtime(true);
        $now = time();
        $count = 0;
        $dupes = [];
        $error = '';
        try {
            if ($filepath === '') {
                throw new Exception('Falta la carpeta o el nombre del archivo, o el nombre no está permitido. Revísalo en la configuración.');
            }
            $dir = $id_feed ? $this->dataDir() : dirname($filepath);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                throw new Exception('No se puede crear la carpeta ' . $dir . ': no existe y el usuario del servidor web no puede crearla.');
            }
            list($count, $dupes) = $this->writeCsv($filepath, $settings);
        } catch (Exception $e) {
            $error = $e->getMessage() ?: get_class($e);
        } catch (Throwable $e) {
            $error = $e->getMessage() ?: get_class($e);
        }
        $seconds = round(microtime(true) - $start, 2);
        $ok = $error === '';
        $message = $ok
            ? $count . ' líneas exportadas en ' . $seconds . ' s'
                . ($dupes ? ' - ' . count($dupes) . ' referencias repetidas: ' . implode(', ', array_slice(array_keys($dupes), 0, 10)) . (count($dupes) > 10 ? '...' : '') : '')
            : $error;

        if ($id_feed) {
            Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'exportsevi_feed` SET `last_try` = ' . $now
                . ($ok ? ', `last_ok` = ' . $now . ', `dirty` = 0, `last_count` = ' . (int) $count . ', `last_error` = ""' : ', `last_error` = "' . pSQL($message) . '"')
                . ' WHERE `id_feed` = ' . $id_feed);
        } else {
            Configuration::updateValue('EXPORTSEVI_LAST_TRY', $now);
            if ($ok) {
                Configuration::updateValue('EXPORTSEVI_LAST_OK', $now);
                Configuration::updateValue('EXPORTSEVI_LAST_DUPES', json_encode(array_slice($dupes, 0, 100, true)));
            }
        }
        $this->log($id_feed, $count, $id_feed ? basename($filepath) : $filepath, $ok, $message, $type);
        $this->notifyResult($id_feed, $name, $ok, $message);

        return ['success' => $ok, 'message' => $message, 'count' => $count];
    }

    private function log($id_feed, $count, $filepath, $ok, $message, $type)
    {
        Db::getInstance()->execute('INSERT INTO `' . _DB_PREFIX_ . 'exportsevi_log`
            (export_date, products_count, file_path, status, message, export_type, id_feed)
            VALUES ("' . date('Y-m-d H:i:s') . '", ' . (int) $count . ', "' . pSQL(Tools::substr($filepath, 0, 255)) . '", "' . ($ok ? 'success' : 'error') . '",
            "' . pSQL($message) . '", "' . pSQL($type) . '", ' . (int) $id_feed . ')');
    }

    /** Borra del historial y de las lecturas lo que pase de los días configurados (0 = no borrar) */
    private function purge()
    {
        $days = (int) Configuration::get('EXPORTSEVI_LOG_AUTO_DELETE');
        if ($days > 0) {
            $limit = date('Y-m-d H:i:s', time() - $days * 86400);
            Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'exportsevi_log` WHERE export_date < "' . $limit . '"');
            Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'exportsevi_hit` WHERE date_add < "' . $limit . '"');
        }
    }

    /** Una llamada del cron: genera el CSV general y los de los clientes a los que les toque */
    public function runCron()
    {
        if (!$this->ensureReady()) {
            return ['success' => false, 'message' => 'No se pudieron crear las tablas del módulo: ' . Db::getInstance()->getMsgError()];
        }
        if (!$this->lock()) {
            return ['success' => true, 'message' => 'Ya hay otra exportación en marcha: esta vez no se hace nada.'];
        }
        $done = [];
        $ok = true;
        $now = time();
        $this->purge();
        if ((int) Configuration::get('EXPORTSEVI_GENERAL')
            && self::isDue(Configuration::get('EXPORTSEVI_FREQUENCY'), Configuration::get('EXPORTSEVI_HOUR'), (int) Configuration::get('EXPORTSEVI_LAST_OK'), (int) Configuration::get('EXPORTSEVI_LAST_TRY'), $now)) {
            $result = $this->runGeneral('cron');
            $ok = $result['success'];
            $done[] = $result['message'];
        }
        foreach ($this->feeds() as $feed) {
            if ($feed['active'] && $this->feedDue($feed, $now)) {
                $result = $this->runFeed($feed, 'cron');
                $ok = $result['success'] && $ok;
                $done[] = $feed['name'] . ': ' . $result['message'];
            }
        }
        $this->unlock();
        $this->checkAlert();

        return ['success' => $ok, 'message' => $done ? implode(' | ', $done) : 'Todavía no toca generar ningún archivo.'];
    }

    /* ------------------------------------------------------------------ */
    /* Archivos por cliente                                                */
    /* ------------------------------------------------------------------ */

    public function feeds()
    {
        return Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'exportsevi_feed` ORDER BY `name`, `id_feed`', true, false) ?: [];
    }

    public function feed($id_feed)
    {
        $rows = Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'exportsevi_feed` WHERE `id_feed` = ' . (int) $id_feed, true, false);

        return $rows ? $rows[0] : null;
    }

    private function feedByToken($token)
    {
        if (!preg_match('/^[A-Za-z0-9]{20,64}$/', $token)) {
            return null;
        }
        $rows = Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'exportsevi_feed` WHERE `token` = "' . pSQL($token) . '"', true, false);

        return $rows && hash_equals($rows[0]['token'], $token) ? $rows[0] : null;
    }

    private function feedDue(array $feed, $now)
    {
        return self::isDue($feed['frequency'], $feed['hour'], $feed['dirty'] ? 0 : (int) $feed['last_ok'], (int) $feed['last_try'] > (int) $feed['last_ok'] ? (int) $feed['last_try'] : 0, $now);
    }

    public function saveFeed($id_feed, $name, $active, $frequency, $hour, array $settings)
    {
        $set = '`name` = "' . pSQL($name) . '", `active` = ' . (int) $active . ', `frequency` = ' . (int) $frequency . ', `hour` = ' . (int) $hour
            . ', `settings` = "' . pSQL(json_encode($settings)) . '", `dirty` = 1';
        if ($id_feed) {
            return Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'exportsevi_feed` SET ' . $set . ' WHERE `id_feed` = ' . (int) $id_feed) ? (int) $id_feed : 0;
        }
        $ok = Db::getInstance()->execute('INSERT INTO `' . _DB_PREFIX_ . 'exportsevi_feed` SET ' . $set . ', `created` = ' . time()
            . ', `token` = "' . pSQL(Tools::passwdGen(40)) . '", `file_key` = "' . pSQL(Tools::passwdGen(32)) . '"');

        return $ok ? (int) Db::getInstance()->Insert_ID() : 0;
    }

    public function renewToken($id_feed)
    {
        return Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'exportsevi_feed` SET `token` = "' . pSQL(Tools::passwdGen(40)) . '" WHERE `id_feed` = ' . (int) $id_feed);
    }

    public function deleteFeed(array $feed)
    {
        $path = $this->feedPath($feed);
        if (is_file($path)) {
            @unlink($path);
        }
        Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'exportsevi_hit` WHERE `id_feed` = ' . (int) $feed['id_feed']);

        return Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'exportsevi_feed` WHERE `id_feed` = ' . (int) $feed['id_feed']);
    }

    public function feedPath(array $feed)
    {
        return $this->dataDir(false) . (int) $feed['id_feed'] . '-' . $feed['file_key'] . '.csv';
    }

    public static function feedFilename(array $feed)
    {
        $name = trim(preg_replace('/[^a-z0-9]+/', '-', Tools::strtolower(Tools::replaceAccentedChars($feed['name']))), '-');

        return 'stock-' . ($name !== '' ? $name : (int) $feed['id_feed']) . '.csv';
    }

    /** Dirección de un controlador del módulo, sin depender de las URL amigables */
    public function url($controller, array $params)
    {
        return Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . 'index.php?'
            . http_build_query(array_merge(['fc' => 'module', 'module' => 'exportsevi', 'controller' => $controller], $params), '', '&');
    }

    /** Enlace privado del cliente. Acaba en .csv porque algunos importadores miran la extensión. */
    public function feedUrl(array $feed)
    {
        return $this->url('csv', ['k' => $feed['token'], 'file' => self::feedFilename($feed)]);
    }

    /** Entrega el CSV de un cliente, lo genera antes si le toca y apunta la lectura */
    public function serve($token)
    {
        $feed = $this->ensureReady() ? $this->feedByToken((string) $token) : null;
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: private, no-cache');
        if (!$feed) {
            return $this->refuse(404, 'Enlace no válido.');
        }
        if (!$feed['active']) {
            $this->hit($feed, 403);

            return $this->refuse(403, 'Este enlace está desactivado.');
        }
        $path = $this->feedPath($feed);
        if (!is_file($path) || $this->feedDue($feed, time())) {
            ignore_user_abort(true);
            // Si otra exportación está en marcha se entrega el archivo que haya; si aún no hay ninguno, se espera
            if ($this->lock(is_file($path) ? 0 : 20)) {
                $feed = $this->feed($feed['id_feed']);
                if ($feed && ($this->feedDue($feed, time()))) {
                    $this->runFeed($feed, 'lectura');
                }
                $this->unlock();
            }
            clearstatcache();
        }
        $content = $feed && is_file($path) ? @file_get_contents($path) : false;
        if ($content === false) {
            if ($feed) {
                $this->hit($feed, 503);
            }
            header('Retry-After: 300');

            return $this->refuse(503, 'El archivo todavía no está disponible. Vuelve a intentarlo en unos minutos.');
        }

        $settings = self::feedSettings($feed);
        $etag = '"' . md5($content) . '"';
        header('ETag: ' . $etag);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', filemtime($path)) . ' GMT');
        $known = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim(preg_replace('#^W/#', '', trim($_SERVER['HTTP_IF_NONE_MATCH']))) : '';
        if ($known === $etag) {
            $this->hit($feed, 304);
            http_response_code(304);

            return;
        }
        $this->hit($feed, 200);
        @ini_set('zlib.output_compression', 'Off');
        header('Content-Type: text/csv; charset=' . $settings['CSV_ENCODING']);
        header('Content-Disposition: attachment; filename="' . self::feedFilename($feed) . '"');
        header('Content-Length: ' . strlen($content));
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            echo $content;
        }
    }

    private function refuse($code, $message)
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
    }

    /* ------------------------------------------------------------------ */
    /* Estadísticas de lectura                                             */
    /* ------------------------------------------------------------------ */

    private function hit(array $feed, $status)
    {
        $agent = isset($_SERVER['HTTP_USER_AGENT']) ? preg_replace('/[^\x20-\x7E]/', '', $_SERVER['HTTP_USER_AGENT']) : '';
        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        Db::getInstance()->execute('INSERT INTO `' . _DB_PREFIX_ . 'exportsevi_hit` (`id_feed`, `date_add`, `ip`, `user_agent`, `method`, `status`)
            VALUES (' . (int) $feed['id_feed'] . ', "' . date('Y-m-d H:i:s') . '", "' . pSQL(substr((string) Tools::getRemoteAddr(), 0, 45)) . '",
            "' . pSQL(substr($agent, 0, 190)) . '", "' . pSQL(substr($method, 0, 8)) . '", ' . (int) $status . ')');
    }

    /** Resumen de lecturas por cliente: id_feed => [today, week, month, last] (solo lecturas correctas) */
    public function hitSummary()
    {
        $rows = Db::getInstance()->executeS('SELECT `id_feed`, SUM(`date_add` >= "' . date('Y-m-d 00:00:00') . '") AS today,
                SUM(`date_add` >= "' . date('Y-m-d H:i:s', time() - 7 * 86400) . '") AS week, COUNT(*) AS month, MAX(`date_add`) AS last
            FROM `' . _DB_PREFIX_ . 'exportsevi_hit`
            WHERE `status` IN (200, 304) AND `method` <> "HEAD" AND `date_add` >= "' . date('Y-m-d H:i:s', time() - 30 * 86400) . '" GROUP BY `id_feed`', true, false) ?: [];
        $summary = [];
        foreach ($rows as $row) {
            $summary[(int) $row['id_feed']] = $row;
        }

        return $summary;
    }

    public function hitDetail($id_feed)
    {
        $db = Db::getInstance();
        $from = ' FROM `' . _DB_PREFIX_ . 'exportsevi_hit` WHERE `id_feed` = ' . (int) $id_feed;
        $ok = ' AND `status` IN (200, 304) AND `method` <> "HEAD"';
        $last = $db->executeS('SELECT *' . $from . ' ORDER BY `id_hit` DESC LIMIT 30', true, false) ?: [];
        $times = [];
        foreach ($last as $row) {
            if ($row['method'] !== 'HEAD' && in_array((int) $row['status'], [200, 304], true)) {
                $times[] = strtotime($row['date_add']);
            }
        }

        return [
            'days' => $db->executeS('SELECT DATE(`date_add`) AS day, COUNT(*) AS reads_ok, SUM(`status` = 304) AS unchanged, MIN(`date_add`) AS first, MAX(`date_add`) AS last' . $from . $ok
                . ' AND `date_add` >= "' . date('Y-m-d 00:00:00', strtotime('-13 days')) . '" GROUP BY DATE(`date_add`) ORDER BY day DESC', true, false) ?: [],
            'hours' => $db->executeS('SELECT HOUR(`date_add`) AS h, COUNT(*) AS n' . $from . $ok
                . ' AND `date_add` >= "' . date('Y-m-d H:i:s', time() - 7 * 86400) . '" GROUP BY HOUR(`date_add`)', true, false) ?: [],
            'readers' => $db->executeS('SELECT `ip`, `user_agent`, COUNT(*) AS n, MIN(`date_add`) AS first, MAX(`date_add`) AS last' . $from
                . ' AND `date_add` >= "' . date('Y-m-d H:i:s', time() - 30 * 86400) . '" GROUP BY `ip`, `user_agent` ORDER BY last DESC LIMIT 20', true, false) ?: [],
            'last' => $last,
            // media de minutos entre las últimas lecturas
            'every' => count($times) > 1 ? max(1, (int) round(($times[0] - end($times)) / (count($times) - 1) / 60)) : 0,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Correos: resultado de las exportaciones y stock sin actualizar       */
    /* ------------------------------------------------------------------ */

    private function jsonConfig($key)
    {
        $value = json_decode((string) Configuration::get($key), true);

        return is_array($value) ? $value : [];
    }

    /** Modo 1: un correo en cada exportación. Modo 2: solo al empezar a fallar y al recuperarse. */
    private function notifyResult($id_feed, $name, $ok, $message)
    {
        $mode = (int) Configuration::get('EXPORTSEVI_EMAIL_NOTIFY');
        $state = $this->jsonConfig('EXPORTSEVI_FAIL_STATE');
        $key = 'f' . (int) $id_feed;
        $failing = isset($state[$key]);
        if ($failing === $ok) {
            if ($ok) {
                unset($state[$key]);
            } else {
                $state[$key] = 1;
            }
            Configuration::updateValue('EXPORTSEVI_FAIL_STATE', json_encode($state));
        }
        if ($mode === 1 || ($mode === 2 && $failing === $ok)) {
            $title = $ok ? ($failing ? 'La exportación vuelve a funcionar' : 'Exportación correcta') : 'Ha fallado la exportación';
            $this->mail($title . ': ' . $name, $message);
        }
    }

    /** Llamada frecuente y barata (tienda, administración y cron): solo mira cada ALERT_EVERY segundos */
    public function maybeAlert()
    {
        if ((int) Configuration::get('EXPORTSEVI_ALERT_HOURS') <= 0
            || (int) Configuration::get('EXPORTSEVI_ALERT_TS') > time() - self::ALERT_EVERY) {
            return;
        }
        try {
            $this->checkAlert();
        } catch (Exception $e) {
            // Un aviso no puede tumbar la tienda
        } catch (Throwable $e) {
        }
    }

    private function checkAlert()
    {
        $hours = (int) Configuration::get('EXPORTSEVI_ALERT_HOURS');
        if ($hours <= 0) {
            return;
        }
        $now = time();
        Configuration::updateValue('EXPORTSEVI_ALERT_TS', $now);
        $since = (int) Configuration::get('EXPORTSEVI_ALERT_SINCE');
        $items = [];
        if ((int) Configuration::get('EXPORTSEVI_GENERAL')) {
            $items['f0'] = ['CSV general', (int) Configuration::get('EXPORTSEVI_LAST_OK'), (int) Configuration::get('EXPORTSEVI_FREQUENCY'), $since, ''];
        }
        foreach ($this->feeds() as $feed) {
            if ($feed['active']) {
                $items['f' . (int) $feed['id_feed']] = [$feed['name'], (int) $feed['last_ok'], (int) $feed['frequency'], max($since, (int) $feed['created']), (string) $feed['last_error']];
            }
        }
        $before = $this->jsonConfig('EXPORTSEVI_ALERT_STATE');
        $state = [];
        $late = [];
        $back = [];
        $names = [];
        $backNames = [];
        foreach ($items as $key => $item) {
            list($name, $lastOk, $frequency, $start, $error) = $item;
            if ($now - max($lastOk, $start) > $hours * 3600 + $frequency * 60 + self::ALERT_GRACE) {
                $state[$key] = 1;
                if (!isset($before[$key])) {
                    $names[] = $name;
                    $late[] = $name . "\n" . 'Debía generarse ' . self::frequencyText($frequency) . '. '
                        . ($lastOk ? 'La última vez fue el ' . date('d/m/Y H:i', $lastOk) . ', hace ' . self::durationText($now - $lastOk) . '.' : 'Todavía no se ha generado nunca.')
                        . ($error !== '' ? "\n" . 'Motivo del último fallo: ' . $error : '');
                }
            } elseif (isset($before[$key])) {
                $backNames[] = $name;
                $back[] = $name . ': generado el ' . date('d/m/Y H:i', $lastOk);
            }
        }
        if ($state != $before) {
            Configuration::updateValue('EXPORTSEVI_ALERT_STATE', json_encode($state));
        }
        if ($late) {
            $this->mail('Stock sin actualizar: ' . implode(', ', $names), 'Estos archivos CSV llevan más tiempo del previsto sin generarse, así que pueden tener el stock atrasado:'
                . "\n\n" . implode("\n\n", $late)
                . "\n\nQué hacer:"
                . "\n1. Comprueba que la tarea programada sigue activa y llama al módulo cada 5 minutos."
                . "\n2. Entra en Export Sevi > Configurar y genera el archivo a mano. Si falla, verás el motivo."
                . "\n\nRecibirás otro correo cuando se vuelva a generar.");
        }
        if ($back) {
            $this->mail('Stock al día otra vez: ' . implode(', ', $backNames), "Estos archivos CSV se han vuelto a generar. No tienes que hacer nada.\n\n" . implode("\n", $back));
        }
    }

    private static function frequencyText($minutes)
    {
        if ($minutes <= 0) {
            return 'en cada llamada de la tarea programada';
        }
        if ($minutes >= 1440) {
            return 'una vez al día';
        }
        if ($minutes === 60) {
            return 'cada hora';
        }

        return 'cada ' . ($minutes < 60 ? $minutes . ' minutos' : (int) ($minutes / 60) . ' horas');
    }

    private static function durationText($seconds)
    {
        $minutes = (int) floor($seconds / 60);
        if ($minutes >= 2880) {
            return (int) floor($minutes / 1440) . ' días';
        }
        $hours = (int) floor($minutes / 60);

        return trim(($hours ? $hours . ' h ' : '') . ($minutes % 60 || !$hours ? $minutes % 60 . ' min' : ''));
    }

    private function mail($subject, $message)
    {
        $to = (string) Configuration::get('EXPORTSEVI_EMAIL_ADDRESS');
        if (!Validate::isEmail($to) || $to === '') {
            return false;
        }
        // Solo hay plantillas en es y en: si el idioma de la tienda es otro, la de inglés la busca PrestaShop
        $id_lang = (int) Configuration::get('PS_LANG_DEFAULT');
        if (!in_array(Language::getIsoById($id_lang), ['es', 'en'], true)) {
            $id_lang = (int) Language::getIdByIso('es') ?: ((int) Language::getIdByIso('en') ?: $id_lang);
        }
        $html = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
        $sent = false;
        try {
            $sent = Mail::Send($id_lang, 'exportsevi', $subject, [
                '{title}' => htmlspecialchars($subject, ENT_QUOTES, 'UTF-8'),
                '{message}' => $html,
                '{title_txt}' => $subject,
                '{message_txt}' => $message,
                '{when}' => date('d/m/Y H:i'),
            ], $to, null, null, null, null, null, _PS_MODULE_DIR_ . 'exportsevi/mails/');
        } catch (Exception $e) {
            error_log('[ExportSevi] Correo: ' . $e->getMessage());
        } catch (Throwable $e) {
            error_log('[ExportSevi] Correo: ' . $e->getMessage());
        }

        return (bool) $sent;
    }
}
