<?php
/**
 * ExportSevi: dirección antigua del cron, /modules/exportsevi/export.php?token=...
 * Se mantiene para las tareas programadas que ya la usan. En PrestaShop 9 hay que usar la que sale en la
 * configuración del módulo, porque esa versión no deja abrir archivos .php dentro de modules/.
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
$config = dirname(__FILE__) . '/../../config/config.inc.php';
if (!file_exists($config)) {
    http_response_code(500);
    header('Content-Type: application/json');
    die(json_encode(['status' => 'error', 'message' => 'No se encuentra la configuración de PrestaShop']));
}
require_once $config;

// Desactivado (por ejemplo, por no tener licencia) no exporta
$module = Module::isInstalled('exportsevi') && Module::isEnabled('exportsevi') ? Module::getInstanceByName('exportsevi') : false;
if (!$module || !$module->active) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    die(json_encode(['status' => 'error', 'message' => 'El módulo no está instalado o está desactivado'], JSON_UNESCAPED_UNICODE));
}
$module->respondCron();
