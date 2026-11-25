# Changelog — ExportSevi

## 1.0.6 — 2026-11-25
- El CSV se escribe aparte y, al terminar, sustituye de golpe al anterior: quien lo descarga nunca recibe un archivo a medias, y se sustituye aunque el archivo viejo sea de otro usuario del servidor (por ejemplo, si un día se generó a mano o por consola). Si aun así no se puede sustituir, la exportación da error con el motivo y no se queda el archivo viejo como si nada.
- Aviso de referencias repetidas: si la misma referencia sale en dos líneas del CSV (dos productos con la misma referencia), el módulo lo avisa en su configuración con la lista de referencias y productos, y lo apunta en el historial. Quien lee el CSV solo puede quedarse con una de las dos líneas, así que el stock del otro producto no se actualizaba.

## 1.0.5
- El cartel de licencia con el botón sale desde la primera vez.

## 1.0.4
- La licencia la decide el panel del servidor de actualizaciones.

## 1.0.3
- Actualizador nuevo (mudanza del servidor y preparado para licencias, desactivadas).

## 1.0.2
- Conectado al servidor de actualizaciones de josra.

## 1.0.1
- Guardar y «Exportar ahora» daban Not Found en PrestaShop 8/9; limpieza.
