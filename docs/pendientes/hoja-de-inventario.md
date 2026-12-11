# Hoja de inventario (tipo Excel) — PENDIENTE, diseño aprobado

> Aprobada por Mauricio el 6-dic-2026 ("sí me gusta"), con la indicación de
> guardarla y construirla después de revisar los casos especiales de productos.
> Diseño: lienzo «Hoja de inventario» (claude.ai, artefacto de diseño).

## Dónde y para qué

En **Existencias**, botón «Hoja de inventario»: una hoja tipo Excel para cargar
o contar el inventario de todos los productos de una sola vez (la carga inicial
del súper y los conteos).

## Columnas

| Columna | Qué es |
|---|---|
| # | Número de renglón |
| Producto | Nombre; debajo, el sabor y sus presentaciones («UNIDAD · también PAQUETE de 3») |
| Código | El de la unidad (o del sabor) |
| Hay | Lo que dice el sistema hoy, en la unidad de existencia |
| **Contado** | Lo que hay en el estante (se escribe) |
| **Costo con ISV** | Gravado: con ISV. Exento: solo el costo (se escribe) |
| **ISV** | 15 % · 18 % · Exento (se elige; vale para todas las presentaciones del producto) |
| **Margen %** | Se escribe; si se escribe el precio, el margen se recalcula al revés |
| **Precio de venta** | Sale solo: costo con ISV × (1 + margen), **cerrado al lempira** (ver abajo) |
| Cambio | «+24 entra», «−4 ajuste» o «—» |

Arriba: buscador (también con lector), categoría y filtros «Todos / Sin
existencia / Con cambios». Abajo: barra con el resumen (cambios, cuánto entra y
cuánto vale al costo, ajustes hacia abajo) y los atajos: **Enter baja, Tab a la
derecha, Esc deshace la casilla**. Lo cambiado se pinta en ámbar.

## Decisiones (6-dic-2026)

1. **Costo con ISV.** "Los costos que coloque siempre los colocarán con ISV si es
   gravado; si es exento, solo el costo." Se GUARDA sin ISV (÷ 1.15 o ÷ 1.18)
   para que márgenes, kardex y reportes cuadren; en la hoja siempre se ve con ISV.
   Para no mezclar costos con y sin ISV en el promedio, la misma regla va en
   **Entradas** y en el costo del **formulario del producto**: **ya está hecho**
   (10-dic-2026, lección 103). La hoja usa `CostoConIsv::paraGuardar` y
   `paraMostrar`.
2. **Precio = costo con ISV × (1 + margen).** Ejemplo: costo L 115 (15 %),
   margen 20 % → L 138.00.
3. **Contado = lo que hay** (no se suma). Si sube, la diferencia entra como
   «Carga de inventario» (una entrada con número, al costo escrito); si baja,
   ajuste con motivo «Conteo en hoja». Todo por el kardex (§8.4).
4. **Un renglón por producto o por sabor** (la unidad que lleva la existencia).
   Las cajas, fardos y paquetes conservan su precio; se cambian en el producto.
5. **Precios cerrados al lempira más cercano**: .50 o más, hacia arriba; .49 o
   menos, hacia abajo (L 138.50 → L 139; L 138.49 → L 138). **Ya está hecho**
   (lección 101): la hoja solo tiene que llamar a
   `PrecioSugeridoService::precioPara()`, que cierra como lo pide el negocio.

## Para construirla

- Página Livewire propia (no Resource), con paginación o carga por partes: el
  súper tiene cientos de productos.
- Permisos: los mismos que Existencias + `Ver:Costo`.
- Guardar todo o nada en una transacción (§15: carga parcial es peor que ninguna).
- Tests: golden de costo con ISV → sin ISV → precio al lempira; contado mayor y
  menor; exento; producto con sabores (un renglón por sabor); permiso de costo.
