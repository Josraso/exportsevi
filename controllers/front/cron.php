<?php
/**
 * Dirección del cron: index.php?fc=module&module=exportsevi&controller=cron&token=...
 * Sustituye a export.php en PrestaShop 9, que no deja abrir archivos .php dentro de modules/.
 *
 * @author josra
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class ExportseviCronModuleFrontController extends ModuleFrontController
{
    /** Responde antes de que cargue la tienda: funciona también en modo mantenimiento */
    public function init()
    {
        $this->module->respondCron();
    }
}
