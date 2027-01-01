# Changelog — ExportSevi

## 1.1.1 — 2027-01-01
- Si la tarea programada llama unos segundos antes de la hora, el archivo se genera igual. Antes podía saltarse esa vez y esperar a la siguiente llamada.
- El correo de stock sin actualizar dice qué archivos son, cada cuánto debían generarse, cuánto tiempo llevan sin hacerlo, el motivo si se conoce y qué hay que hacer. Además espera 10 minutos más antes de avisar.

## 1.1.0 — 2027-01-01
Nuevo:
- Un archivo por cliente, con sus filtros, sus columnas, su formato y su frecuencia (de cada 5 minutos a una vez al día). Solo se llega a él con un enlace privado, que se puede cambiar o apagar y que vale para cualquier importador que lea una URL.
- Lecturas de cada cliente: cuándo lo lee, cuántas veces al día, a qué horas, desde qué IP y con qué programa.
- Columnas opcionales: precio sin IVA, con IVA, oferta sin IVA, oferta con IVA y EAN13. Solo salen si se marcan. Sin marcarlas, el CSV es igual que antes.
- Aviso por correo si el stock deja de actualizarse, aunque la tarea programada se haya parado, y otro cuando se recupera. Viene apagado.
- El CSV general puede tener su propia frecuencia, y se puede apagar cuando todos los clientes usen su enlace privado.

Arreglado:
- Si falla la base de datos o no sale ningún producto, se conserva el CSV anterior y se da error con el motivo. Antes se quedaba vacío o a medias y decía que había ido bien.
- Dirección nueva para la tarea programada, que funciona en PrestaShop 9 y con la tienda en mantenimiento. La antigua sigue valiendo en las versiones anteriores.
- Las direcciones del cron y del CSV salen con https si la tienda lo usa.
- El nombre del archivo solo admite .csv o .txt, y la descarga solo entrega el CSV del módulo.
- Los productos y combinaciones que quedaron de otra tienda (antigua multitienda) ya no salen en el CSV.
- Los nombres salen siempre en el idioma principal de la tienda, también al exportar a mano.
- Dos exportaciones a la vez ya no se pisan, y se limpian los restos de una que se cortó.
- El correo de resultado llega solo cuando una exportación falla y cuando se recupera, y usa el correo configurado en la tienda. Quien lo tenía en cada exportación pasa a este modo y puede volver al anterior.
- Poner 0 días en el historial se respeta. La configuración abre más rápido y está entera en español.

## 1.0.6 — 2026-11-25
- El CSV se escribe aparte y, al terminar, sustituye de golpe al anterior: quien lo descarga nunca recibe un archivo a medias, y se sustituye aunque el archivo viejo sea de otro usuario del servidor (por ejemplo, si un día se generó a mano o por consola). Si aun así no se puede sustituir, la exportación da error con el motivo y no se queda el archivo viejo como si nada.
- Aviso de referencias repetidas: si la misma referencia sale en dos líneas del CSV (dos productos con la misma referencia), el módulo lo avisa en su configuración con la lista de referencias y productos, y lo apunta en el historial. Quien lee el CSV solo puede quedarse con una de las dos líneas, así que el stock del otro producto no se actualizaba.

## 1.0.5 — 2026-11-12
- El cartel de licencia con el botón sale desde la primera vez.

## 1.0.4 — 2026-11-12
- La licencia la decide el panel del servidor de actualizaciones.

## 1.0.3 — 2026-11-11
- Actualizador nuevo (mudanza del servidor y preparado para licencias, desactivadas).

## 1.0.2 — 2026-11-11
- Conectado al servidor de actualizaciones de josra.

## 1.0.1 — 2026-11-07
- Guardar y «Exportar ahora» daban Not Found en PrestaShop 8/9; limpieza.
