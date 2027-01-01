# ExportSevi

Módulo de PrestaShop (1.6 a 9) que exporta referencias y stock a CSV, con columnas de precio opcionales.

- **CSV general:** el archivo de siempre, en la carpeta pública que se elija.
- **Archivos por cliente:** cada uno con sus filtros, columnas, frecuencia y enlace privado, y con estadísticas de lectura.
- **Tarea programada:** la dirección, con su token, sale en la configuración del módulo. Basta con llamarla cada 5 minutos.

| Columna | Contenido |
|---|---|
| Referencias Completas | Referencia del producto (la del padre, si tiene combinaciones) |
| Referencias Filtradas | Referencia del producto o de la combinación |
| Nombre | Nombre, con los atributos de la combinación |
| Stock | Unidades |

Las columnas opcionales (precio sin IVA, con IVA, oferta sin IVA, oferta con IVA y EAN13) se añaden a la derecha.
Un producto con combinaciones saca solo sus combinaciones, nunca el padre. Los cambios de cada versión están en `CHANGELOG.md`.
