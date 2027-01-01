<?php
/**
 * CSV privado de un cliente: index.php?fc=module&module=exportsevi&controller=csv&k=...
 *
 * @author josra
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class ExportseviCsvModuleFrontController extends ModuleFrontController
{
    /** Responde antes de que cargue la tienda: funciona también en modo mantenimiento */
    public function init()
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        $this->module->getEngine()->serve((string) Tools::getValue('k'));
        exit;
    }
}
