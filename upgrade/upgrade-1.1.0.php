<?php
/**
 * exportsevi 1.1.0: archivos por cliente, estadísticas de lectura, columnas de precio y avisos.
 *
 * @author josra
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_0($module)
{
    return $module->getEngine()->ensureReady() && $module->registerOwnHooks() && $module->getUpdater()->registerHooks();
}
