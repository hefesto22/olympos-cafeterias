# DOMINIO — RESPUESTAS DE NEGOCIO · Olympo POS

**Referencia:** §8.7 de `docs/INSTRUCCIONES-DESARROLLO.md` (10 preguntas abiertas) y Apéndice C (pendientes).
**Regla:** ninguna pregunta se responde "sobre la marcha" dentro de una sesión de código. Se responde aquí primero, con fecha.

---

## Estado

| Estado | Preguntas |
|---|---|
| ✅ Respondidas | #2 (precios) · #5 (costeo, resuelto por D4) · #7 (conteo) |
| 🔴 Bloqueantes sin responder | C1 (control de existencia en preparados) → bloque 5 · #9 (impresora) → bloque 6 |
| 🟡 Pendientes no bloqueantes aún | #1, #3, #4, #6, #8, #10, C2, C3, C4 |

---

## GIRO DE RUMBO — 15 de agosto de 2026

**La primera instalación real es una CAFETERÍA.** Reemplaza a la tienda multi-rubro (perfumería / lencería / marroquinería / maquillaje) que se había definido como D1 el 4-ago-2026.

Esto **no cambia la tesis del producto** (§1.1): sigue prohibida cualquier columna de rubro en `productos`, y la cafetería se instala sembrando `PerfilCafeteriaSeeder`. Lo que sí cambia es el orden de trabajo y **agrega una capacidad universal nueva al motor: los modificadores**.

### D1 ~~— La primera instalación es una tienda multi-rubro~~ · **SUPERADA el 15-ago-2026**

Los cuatro perfiles de rubro (perfumería, lencería, marroquinería, maquillaje) siguen siendo el objetivo comercial del producto y se siembran **después**, como prueba de universalidad. Ya no son el bloque 2. La exigencia de que los perfiles sean **componibles** (sembrar uno, varios o todos sin pisarse) se mantiene intacta y ahora aplica a `PerfilCafeteriaSeeder` como primer perfil.

### D2 — Bloque 0 se ejecuta como actualización en sitio

Sin cambios. No se levanta un esqueleto nuevo de Laravel 13: se suben las versiones sobre el repo actual y se limpia lo que la plantilla trae y este producto no usa (`BelongsToEmpresa`, `TemplateRename`).

**Corrección de versiones del 15-ago-2026** — verificada en Packagist, ver §6.1 y §6.3:

| Paquete | Decía el doc | Real | Por qué cambió |
|---|---|---|---|
| `spatie/laravel-permission` | `^7.4` | **`^8.3`** | La 7.4.2 **no declara `illuminate ^13`**. La primera línea con soporte de Laravel 13 es la 8.0. Con `^7.4` el update es imposible |
| `bezhansalleh/filament-shield` | `^4.2` | **`^4.3`** | Shield 4.3.1 declara `filament: ^4.0\|^5.0` y `permission: ^6.0\|^7.0\|^8.0`. **La trampa de §6.3 dejó de existir** |
| `pestphp/pest` | `^4.0` | **`^5.0`** | `pest-plugin-laravel` v5.0.1 exige `laravel/framework ^13.23` y `pest ^5.0.1`. La línea 4.x quedó atada a Laravel 12 |

### D3 — El rubro cafetería: qué se construye y qué no (15-ago-2026)

Confirmado por Mauricio:

1. **Existencia simple por ítem de menú.** No hay recetas ni descuento de insumos en v1. Cada ítem del menú (latte, capuchino, sándwich, agua embotellada) es una variante con su propia existencia, exactamente como cualquier producto de retail. **No se construye módulo de recetas / BOM.** Ver C1 y C2: esta decisión tiene dos consecuencias que hay que cerrar antes del bloque 5.
2. **Modificadores con precio propio: SÍ, en v1.** Shot extra, leche de almendra, jarabe, sin azúcar, para llevar. Se construye como **capacidad universal del motor**, no como tabla de cafetería: cuelga de `tipos_producto` igual que los atributos, y la perfumería la usará mañana para "envoltura de regalo". Ver D5.
3. **Multi-dispositivo desde v1:** el panel se opera desde **teléfono, tablet y PC**. Ver D6.
4. **El menú digital es la vitrina pública** y se arma solo con lo que se registra en el menú/inventario. Ver D7.

### D4 — El costeo deja de bloquear el bloque 5

La pregunta #5 (¿prorrateo de flete y aduana sobre el costo?) nació de un negocio que importa mercadería. **Una cafetería compra local en lempiras ya nacionalizados.** El motor de costeo recibe un costo unitario final y el promedio ponderado de §8.3 #7 aplica sin capa de prorrateo.

*Bloqueaba el bloque 5. Desbloqueado — para este cliente.* Cuando entre el primer cliente importador, el prorrateo vuelve a la mesa como tarea propia.

### D5 — Modificadores: forma aprobada del modelo

Se modela espejando el patrón que `atributos` ya usa sobre `tipos_producto` (§8.2), para que sea configuración y no código:

```
tipos_producto ──< atributos ──< atributo_valores        (ya existe en el diseño)
       │
       └──>< grupos_modificador ──< modificadores        (NUEVO, universal)

venta_lineas ──< venta_linea_modificadores               (NUEVO, snapshot congelado)
```

Reglas duras, todas heredadas de §8.3 y §8.4:

- `modificadores.precio_extra NUMERIC(14,2)` **incluye ISV**, igual que `variantes.precio_venta`. El desglose se calcula hacia atrás sobre el total de la línea con modificadores incluidos, nunca por separado.
- La `tasa_isv` del modificador es la de la **variante de la línea**. Un modificador no tiene tasa propia.
- `venta_linea_modificadores` guarda **snapshot inmutable**: `nombre`, `precio_extra`. Si mañana sube el precio del shot extra, el reporte de la semana pasada no cambia.
- `grupos_modificador` lleva `min_selecciones` y `max_selecciones`. `min = 1` hace el grupo obligatorio (ejemplo: "Tamaño de vaso" si no se modeló como atributo de variante).
- Un modificador **no descuenta existencia en v1** (consecuencia directa de D3.1).
- La relación grupo ↔ tipo_producto es **muchos a muchos**: el grupo "Tipo de leche" sirve a "Bebida caliente" y a "Bebida fría" sin duplicar los datos.

**Frontera contra la explosión combinatoria (§8.2):** lo que cambia el precio base y se cuenta en inventario es **atributo que genera variante** (tamaño 8/12/16 oz). Lo que suma un cargo encima y no se cuenta es **modificador** (leche de almendra, shot extra). Esa es la regla de decisión al modelar cualquier ítem nuevo del menú.

### D6 — Multi-dispositivo: teléfono, tablet y PC

El sistema se opera desde los tres. Consecuencias, no negociables:

- **La pantalla de venta se diseña primero para tablet en vertical**, después escala a PC. No al revés. Es el dispositivo real del mostrador.
- Objetivo de toque: **mínimo 44×44 px** en todo control de la pantalla de venta. Una cajera con fila enfrente no acierta un botón de 24 px.
- **Nada de la pantalla de venta puede depender de teclado físico ni de hover.** El atajo de teclado se agrega como acelerador para PC, jamás como única vía.
- El escaneo por cámara del teléfono/tablet (`BarcodeInput`, §6.2) **exige HTTPS**: en local se usa `herd secure`. Ya está previsto en el `.env` (`APP_URL=https://punto-de-venta-olympos.test`).
- En una cafetería el escáner es secundario: la mayoría del menú se toca en pantalla, no se escanea. El escaneo aplica al retail empacado (agua, snack, bolsa de café en grano).

### D7 — El menú digital se publica solo

El catálogo web público (§8.6) **es el menú de la cafetería**. Diferencia con lo que dice §8.6:

- En retail, `publicar_en_catalogo` tiene default `false` y la dueña publica uno por uno. **En una cafetería el default se invierte: todo lo que entra al menú es público.**
- Se resuelve con configuración por tienda, **no con código bifurcado**: `tiendas.catalogo_publicar_por_defecto` (bool). La cafetería lo enciende; la perfumería lo deja apagado. La columna `publicar_en_catalogo` de `productos` se mantiene tal cual y solo cambia su valor inicial.
- Siguen intactas las reglas de §9.G: **cero costo, cero existencia, cero dato privado** en la ruta pública. El menú muestra nombre, descripción, imagen, precio de lista y modificadores disponibles con su cargo — nada más.
- El menú necesita **imagen por producto**, y las imágenes las multiplica la vitrina. El pendiente de Apéndice C sobre retención y tamaños de imagen **pasa a bloqueante del módulo de menú**.

---

## Preguntas nuevas del rubro cafetería

### C1. Los preparados, ¿controlan existencia o no?
🔴 **PENDIENTE — BLOQUEA EL BLOQUE 5.**
D3.1 dice "existencia simple para todo el menú". El problema concreto: nadie va a registrar una entrada de inventario de 40 lattes cada mañana. Con existencia en 0 y el CHECK de §8.3 #6, **la cajera no puede vender un latte**.

Salidas posibles, hay que elegir una:

- **(a) Bandera `controla_existencia` por variante.** El latte no la controla (se vende siempre, no genera movimiento de kardex); el agua embotellada y la bolsa de café sí. Es la más limpia y sigue siendo universal.
- **(b) `permitir_existencia_negativa` por tienda** (el toggle que ya contempla §8.3 #6). Funciona, pero deja el kardex del menú en números negativos crecientes y sin significado.
- **(c) Producción diaria:** cada mañana se registra una entrada por ítem. Fiel al kardex, pero es trabajo manual diario que la cafetería no va a hacer.

**Recomendación: (a).** Nace universal y no ensucia el kardex.

### C2. ¿De dónde sale el costo de un preparado?
🔴 **PENDIENTE — BLOQUEA EL REPORTE DE MÁRGENES.**
Sin recetas (D3.1) y sin compras de lattes, el promedio ponderado de un preparado es **cero**, y `venta_lineas.costo_unitario` se congela en cero. Resultado: margen del 100% en todo el menú. El reporte queda decorativo.

Salida propuesta: campo `costo_estandar NUMERIC(14,4)` en la variante, cargado a mano por la dueña ("un latte me cuesta L 12"), que el Service usa como `costo_unitario` cuando la variante no controla existencia. Es una estimación honesta y explícita, no un cero silencioso. **Confirmar.**

### C3. ¿Hay comanda de preparación?
🟡 **PENDIENTE.** ¿El barista necesita ver o imprimir qué preparar después de cobrar, o se cobra y se entrega en el mostrador ahí mismo?
Si la respuesta es sí, la venta gana estados `en_preparacion → listo → entregado` y el módulo se activa por tienda, igual que el CAI. Si es no, cero código nuevo. **Se asume NO para v1 hasta que se responda.**

### C4. Propina
🟡 **PENDIENTE.** ¿Se cobra propina en el ticket? Si sí, es **línea propia** de la venta (nunca escondida en el total, misma regla que el redondeo de §8.3 #9), **no lleva ISV** y hay que decidir si es monto libre o porcentaje sugerido.

### C5. ISV del menú
🟡 **PENDIENTE.** El 15% general aplica al menú. **Si la cafetería vende bebidas alcohólicas, esos ítems van al 18%.** El campo `tasa_isv` por variante ya lo resuelve; solo hay que saber si aplica para sembrar el perfil correcto. ¿Vende alcohol?

---

## Las 10 preguntas originales (§8.7)

### 1. ¿La primera tienda tiene CAI vigente o arranca solo con ticket interno?
🟡 **PENDIENTE.** Mauricio pidió facturación con CAI para la cafetería, lo que **adelanta el bloque 9**. Falta saber si el CAI ya está emitido por el SAR y con qué rango, o si arranca con ticket interno mientras sale.

### 2. ¿Los precios cambian por sucursal o son iguales en todas?
✅ **RESPONDIDA (4-ago-2026): precios GLOBALES.**
Un precio de lista por variante, igual en toda la instalación, con ISV incluido (§8.3). El precio vive en la **variante**, no en una tabla `precio_tienda`. Si en el futuro una sucursal necesita precio propio, se agrega tabla de override con *fallback* — **nunca** se mueve el precio base a la tienda.
*Bloqueaba el bloque 3. Desbloqueado.*

### 3. ¿Qué tope de descuento puede aplicar una cajera sin autorización?
🟡 **PENDIENTE.** Necesario antes de cerrar la pantalla de venta (bloque 6).

### 4. Devoluciones: ¿cambio por otro producto, nota de crédito o efectivo? ¿Cuántos días de plazo?
🟡 **PENDIENTE.** Bloquea el bloque 7. En cafetería el caso real es distinto al de retail: la devolución es una **anulación inmediata** ("me equivoqué de bebida"), no un cambio a los tres días.

### 5. ¿La mercadería entra con costo ya nacionalizado o hay que prorratear flete/aduana?
✅ **RESPONDIDA (15-ago-2026) por D4: costo ya nacionalizado, sin prorrateo.** Compra local en lempiras.
*Bloqueaba el bloque 5. Desbloqueado.*

### 6. ¿Se manejan proveedores formales con orden de compra, o solo se registra la entrada?
🟡 **PENDIENTE.** Define el alcance del módulo de compras dentro del bloque 5.

### 7. ¿El conteo físico se hace por sucursal completa o por categoría?
✅ **RESPONDIDA de hecho (15-ago-2026):** con C1(a), el conteo solo aplica a lo que controla existencia — el retail empacado. Es un universo chico: **sucursal completa**.

### 8. ¿Cuántas cajas simultáneas por sucursal?
🟡 **PENDIENTE.** Con D6 (teléfono + tablet + PC a la vez) esta pregunta **subió de prioridad**: si dos dispositivos cobran al mismo tiempo, la sesión de caja se ata al **puesto**, no a la tienda.

### 9. Modelo, ancho (58 u 80 mm) y conexión de la impresora térmica real.
🔴 **PENDIENTE — BLOQUEA EL BLOQUE 6.** Hay que conseguir el equipo físico de la cafetería.

### 10. Marca y modelo del lector — sufijo, prefijo y velocidad de disparo (§9.F5).
🟡 **BAJÓ A NO BLOQUEANTE.** En cafetería el menú se toca en pantalla; el lector solo sirve para el retail empacado. El bloque 6 puede cerrarse sin lector físico y el escaneo se valida después.

---

## Pendientes de Apéndice C todavía abiertos

- **Retención y tamaños de imágenes de producto** — sube a **bloqueante del módulo de menú digital** (ver D7).
- Auditoría del VPS → `docs/vps-state.md` → cerrar ADR-0004.

---

*Última actualización: 15 de agosto de 2026*
