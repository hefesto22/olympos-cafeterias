# DOMINIO — RESPUESTAS DE NEGOCIO · Olympo POS

**Referencia:** §8.7 de `docs/INSTRUCCIONES-DESARROLLO.md` (10 preguntas abiertas) y Apéndice C (pendientes).
**Regla:** ninguna pregunta se responde "sobre la marcha" dentro de una sesión de código. Se responde aquí primero, con fecha.

---

## Estado

| Estado | Preguntas |
|---|---|
| ✅ Respondidas | #2 · #3 · #5 · #7 · #8 · #9 · **C1, C2, C4 y C5** (todas el 15-ago-2026) |
| 🔴 Bloqueantes sin responder | ninguno |
| 🟡 Pendientes no bloqueantes aún | #1 (CAI vigente), #4 (devoluciones → bloque 7), #6 (compras), #10 (lector), C3 (comanda) |

**Los bloques 1 (catálogo) y 6 (venta y caja) están DESBLOQUEADOS.**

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

- ⚠️ **CORREGIDO el 15-ago-2026 por la respuesta a §8.7 #8.** Decía *"la pantalla
  de venta se diseña primero para tablet en vertical"*. **Es falso para este
  cliente: se cobra únicamente desde la computadora.** La pantalla de venta se
  diseña para PC, donde el teclado sí existe y los atajos pueden ser la vía
  principal, no un acelerador opcional.
- El teléfono y la tablet siguen importando, pero para **consultar y cargar**:
  revisar el menú, subir fotos, editar precios. No para cobrar.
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

## SEGUNDO RUBRO — ABARROTERÍA (13 de octubre de 2026)

Mauricio: *"agrega que funcione para abarroterías y facturación también, o sea
que se pueda elegir para qué negocio es el sistema; lo de cafetería ya está en
su mayoría, así que dejémoslo ahí"*. La cafetería no cambia.

### A1 — El tipo de negocio se elige por instalación, sin enum de rubro
**Desde el panel: Sistema → Tipo de negocio** (solo super_admin). Mauricio:
*"el admin debería poder cambiarlo desde el panel si quisiera y no desde
terminal"*. Lo elegido se guarda en `configuracion_sistema` y manda sobre
`POS_NEGOCIO` del `.env`, que queda como valor de arranque mientras nadie elija.
`php artisan pos:instalar abarroteria` hace lo mismo desde la terminal: los dos
pasan por `CambiarNegocioService`. Cambiar siembra el perfil del rubro y, si se
deja el interruptor encendido, aplica a las tiendas sus valores de arranque. No
borra productos ni ventas. Solo super_admin porque cambia la forma de cobrar de
TODAS las sucursales; la página no lleva permiso de Shield a propósito. **No es un enum de rubro (§1.1)**: `config/pos.php` declara, por
negocio, qué perfil se siembra, con qué valores arranca la tienda, qué módulos
se ven (`inventario`, `gastos`, `modificadores`) y cómo se llama el catálogo
(«menú» / «catálogo»). El código pregunta por capacidades —
`Negocio::actual()->usa('inventario')`, `$tienda->modo_venta`— y nunca por el
nombre del rubro. Agregar una perfumería = su seeder + una entrada en ese
arreglo.

Por instalación y no por sucursal: el catálogo es global (`productos` no tiene
`tienda_id`, §8.7 #2).

### A2 — Factura con CAI o recibo, venta por venta
✅ Mauricio: *"factura con CAI o solo recibo"*. Nueva columna
`tiendas.factura_a_pedido`. Con el CAI encendido y la columna en `true`, la
cajera elige en el cobro; arranca en **recibo** y elegir «Con RTN» pasa a
factura. Con la columna en `false` (la cafetería) todo sigue saliendo como
factura. ⚠️ Emitir recibo teniendo CAI depende del régimen fiscal del negocio:
lo confirma la dueña con su contador antes de encenderlo.

La factura ahora desglosa **importe exonerado, exento, gravado 15 %, gravado
18 % e ISV por tasa**. Antes imprimía base + ISV, y lo exento (canasta básica)
se colaba en la base imponible.

### A3 — Inventario: "solo entradas"
✅ Mauricio: *"solo entradas, el precio de venta se le asigna a cada producto,
gastos y así"*. Se construye:
- **Entradas de mercadería** sin orden de compra ni catálogo de proveedores
  (proveedor y factura como texto). No se editan: se anulan con motivo.
- **Existencia por tienda** materializada + **kardex append-only** (un trigger
  de la base rechaza UPDATE y DELETE).
- **Costo promedio ponderado** recalculado en cada entrada; la venta congela
  el costo que se llevó el kardex. Golden §9.C9.2 verde al centavo.
- **Ajuste a lo contado** con motivo obligatorio.
- **El precio de venta NO lo toca la entrada**: lo pone la dueña en cada
  producto.

**El costo promedio vive en `existencias` (por tienda), no en `variantes.costo`.**
Corrige a C2 para los productos con inventario: con dos sucursales que compran a
distinto precio, un solo costo global costea mal a las dos. `variantes.costo`
sigue siendo el costo digitado de lo que no lleva inventario, y el costo de
arranque de lo que sí lleva hasta que entra la primera compra.

Cargar la entrada escaneando (14-oct-2026): arriba de la tabla hay un buscador
que manda el lector, como en la caja. Cada escaneo agrega la línea o le suma
uno; `10*` antes fija la cantidad; por nombre, cada palabra en cualquier orden.
El costo se llena con el de la última compra de esa presentación (sin contar
anuladas). Cada línea dice cuánto hay, a cuánto se vende, cuánto entra al
estante con palabras («entran 100 libras · L 17.00 por libra») y avisa en rojo
si el costo ya no deja margen contra el precio sin ISV. El mismo producto no
puede ir en dos líneas.

Precio y costo juntos (13-oct-2026): Mauricio primero pidió quitar el costo
promedio y después lo reconsideró — *"el costo es importante, dejémoslo"*.
Existencias muestra **precio de venta, costo y margen**; el margen se calcula
sobre el precio SIN ISV (el 15 % es del SAR) y no se muestra mientras no haya
entrado mercadería (un 100 % falso es peor que nada). El costo se muestra con
los decimales que dicen algo: `L 12.50`, pero `L 726.1842`.

### A4 — Venta sin existencia: "deja vender y avisa"
✅ La venta pasa, la existencia queda negativa y **marcada para revisar**. La
base solo admite existencia negativa si lleva la marca
(`CHECK (cantidad >= 0 OR revisar)`). La marca se apaga cuando alguien cuenta
(ajuste). Es el valor de arranque de la abarrotería; la cafetería sigue
bloqueando.

### A5 — Granel por libra, sin balanza
✅ *"Sí, digitando la cantidad"*. `unidades.permite_fraccion`: la libra y el kilo
aceptan decimales; la unidad, el paquete y el fardo no. En caja: `1.5*` antes
del producto, o escribir la cantidad en la línea. La balanza conectada sigue
siendo alcance nuevo (§1.3).

### A6 — Presentaciones que comparten existencia
✅ *"Sí, comparten existencia"*. `variantes.variante_base_id` + `factor_base`: el
fardo de 24 es su propia variante (código, precio y SKU propios) que descuenta
24 de la Coca suelta. Comprar 10 fardos suma 240. Un solo nivel: la base no
tiene base. Se configura en la matriz del producto («Descuenta de» y «× cuántas»).

### A7 — Gastos: solo registro
✅ *"Nada, solo registro"*. Los gastos (luz, alquiler, fletes) **no salen del
efectivo de la caja ni tocan el arqueo**. Se anotan con categoría, se anulan con
motivo, y el reporte muestra **lo que quedó = margen bruto − gastos**. La
mercadería no es un gasto: entra por Entradas.

### A8 — Lo que una abarrotería va a pedir y sigue fuera de v1 (§1.3)
Fiado / venta a crédito · precio de mayoreo · vencimientos y lotes · balanza
conectada o etiquetas de balanza con peso embebido · generación de códigos
internos e impresión de etiquetas desde el panel (bloque 4).

---

## Preguntas nuevas del rubro cafetería

### C1. Los preparados, ¿controlan existencia o no?
✅ **RESPONDIDA (15-ago-2026): NO se controla existencia en v1.**

Palabras de Mauricio: *"no tendrá entradas, solo es para saber qué es lo que se vende; no tendrá cantidades en existencia."*

Traducción técnica, no negociable:

- **El menú es un catálogo de qué se vende, no un libro de existencias.** Registrar un producto sirve para poder cobrarlo, reportarlo y publicarlo en el menú web — no para llevar su stock.
- **`variantes.controla_existencia BOOLEAN NOT NULL DEFAULT false`.** En la cafetería queda en `false` para todo. La columna existe desde la primera migración porque el motor es universal: la perfumería la va a encender, y agregarla después obliga a tocar ventas históricas.
- **Con `controla_existencia = false` el Service NO genera movimiento de kardex, NO valida el CHECK de §8.3 #6 y NO deja existencia negativa** — simplemente no toca inventario.
- **Consecuencia de alcance:** `existencias`, `movimientos_inventario`, compras, ajustes, conteos y traslados **no se construyen en el bloque 1**. Se difieren al bloque 5, y para entonces la bandera ya decide quién entra al kardex. No se escribe una sola tabla de inventario que este cliente no vaya a usar.

### C2. ¿De dónde sale el costo de un preparado?
✅ **RESPONDIDA (15-ago-2026): el costo se digita en la variante.**

Palabras de Mauricio: *"no lo compliques tanto, será un latte y si tiene variantes se crearán con sus respectivos costos."*

- **`variantes.costo NUMERIC(14,4)`** — se captura a mano junto al precio, en la misma pantalla. Un latte de 12 oz tiene su precio y su costo; el de 16 oz tiene los suyos.
- El Service **congela ese costo** en `venta_lineas.costo_unitario` al cobrar (§8.4). El reporte de márgenes funciona desde la primera venta.
- **Reconciliación con §8.3 #7 (promedio ponderado):** es **la misma columna**, llenada de dos maneras según la bandera de C1. Con `controla_existencia = false` la digita el usuario y nadie la recalcula; cuando se encienda la bandera y entren compras, el motor de costeo recalcula esa misma columna como `valor_inventario / existencia`. Una sola columna, sin migración de datos el día que un cliente sí controle inventario.

### C5. ISV del menú
✅ **RESPONDIDA (15-ago-2026): hoy todo al 15%, pero el sistema nace listo para dos tasas.**

No vende alcohol todavía, pero lo va a hacer. Por lo tanto:

- **`variantes.tasa_isv NUMERIC(5,4) NOT NULL`**, con default tomado de `config/honduras.php` (15%). No es un enum ni una columna de rubro.
- El `PerfilCafeteriaSeeder` siembra todo al 15%, **pero deja creada la categoría de bebidas alcohólicas desactivada y con tasa 18%**, para que agregar la cerveza sea cargar un producto y no tocar código.
- **Test obligatorio desde el bloque 1:** una venta con dos tasas distintas en la misma factura, verificando que el desglose hacia atrás de §8.3 #2 cuadre al centavo contra el total. Es el caso que se rompe en silencio.

### C3. ¿Hay comanda de preparación?
🟡 **PENDIENTE.** ¿El barista necesita ver o imprimir qué preparar después de cobrar, o se cobra y se entrega en el mostrador ahí mismo?
Si la respuesta es sí, la venta gana estados `en_preparacion → listo → entregado` y el módulo se activa por tienda, igual que el CAI. Si es no, cero código nuevo. **Se asume NO para v1 hasta que se responda.**

### C4. Propina
✅ **RESPONDIDA (15-ago-2026): NO se cobra propina.** La venta cierra con
producto, ISV y total. Cero código nuevo.

---

## Las 10 preguntas originales (§8.7)

### 1. ¿La primera tienda tiene CAI vigente o arranca solo con ticket interno?
🟡 **PENDIENTE.** Mauricio pidió facturación con CAI para la cafetería, lo que **adelanta el bloque 9**. Falta saber si el CAI ya está emitido por el SAR y con qué rango, o si arranca con ticket interno mientras sale.

### 2. ¿Los precios cambian por sucursal o son iguales en todas?
✅ **RESPONDIDA (4-ago-2026): precios GLOBALES.**
Un precio de lista por variante, igual en toda la instalación, con ISV incluido (§8.3). El precio vive en la **variante**, no en una tabla `precio_tienda`. Si en el futuro una sucursal necesita precio propio, se agrega tabla de override con *fallback* — **nunca** se mueve el precio base a la tienda.
*Bloqueaba el bloque 3. Desbloqueado.*

### 3. ¿Qué tope de descuento puede aplicar una cajera sin autorización?
✅ **RESPONDIDA (15-ago-2026): NINGUNO. Tope 0%.**

Cualquier descuento, del monto que sea, exige que alguien con el permiso
`Autorizar:Descuento` lo apruebe en pantalla.

- Elimina la fuga más común de un POS: la cajera regalando producto a conocidos.
- El tope sigue siendo **configurable por rol** (`tope_descuento` en el rol, no
  una constante): subirlo al 10% mañana es cambiar un dato, no tocar código.
- La autorización queda registrada: quién autorizó, cuánto y cuándo (§13).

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
🔄 **CAMBIÓ (5-dic-2026): varias cajas, cada una con su corte.** Mauricio: *"cada caja tiene su propio corte… un usuario cajero puede abrir caja y él es responsable de cerrarla y cuadrarla"*. Hoy la abarrotería tiene una sola («Caja 1»); cuando crezca se agregan en Configuración → Cajas. Un turno es de una caja y de una persona; nadie cobra en el turno de otra. Lo cierra quien lo abrió o el administrador; cada cajera ve solo sus ventas. Al cerrar ve con cuánto abrió y cuánto debe haber (el cierre dejó de ser a ciegas por decisión de Mauricio). Lo de abajo es la decisión original del 15-ago, que esto reemplaza.

✅ **RESPONDIDA (15-ago-2026): UNA sola caja, y es la de la computadora.**

Mauricio: *"una caja que es la de la computadora"*.

- **La sesión de caja se ata a la TIENDA, no a un puesto.** No hay tabla de
  puestos, no se elige puesto al abrir turno, y el corte es por sucursal.
- **Una sola sesión abierta a la vez por tienda.** Restricción en la base:
  índice único parcial sobre `(tienda_id) WHERE estado = 'abierta'`. Si alguien
  intenta abrir una segunda, la base lo impide — no una validación en PHP.
- **Cobrar es exclusivo de la PC.** Ver la corrección de D6 abajo.

### 9. Modelo, ancho (58 u 80 mm) y conexión de la impresora térmica real.
✅ **RESPONDIDA (15-ago-2026): AMBAS. El ancho es configuración de la tienda, no del código.**

Mauricio: *"opción para ambas"*.

Es la respuesta correcta para un producto que se instala muchas veces (§1.1): la
primera cafetería tendrá una de 80 mm y la perfumería de la esquina una de 58, y
ninguna de las dos debería obligar a tocar código.

Consecuencias técnicas:

- **`tiendas.ancho_ticket`** (`58` | `80`, default `80`), con CHECK en la base.
  **La columna se crea en el bloque 6, junto al ticket que la lee** — agregarla
  hoy sería una columna que nadie consulta, que es justo la deuda que §L4 manda
  reportar.
- La plantilla del ticket se diseña **a 58 mm y escala a 80**, no al revés: lo que
  entra en el angosto entra en el ancho, nunca al contrario. En 58 mm caben unos
  32 caracteres por línea en fuente monoespaciada; en 80 mm, unos 48.
- **Un test por cada ancho** verificando que ninguna línea del ticket se corta:
  el nombre largo de un producto es donde esto se rompe.
- **La conexión sigue sin definirse** (USB, red o Bluetooth) y eso todavía importa,
  pero **ya no bloquea**: el bloque 6 se construye generando el ticket como PDF vía
  Browsershot (§15), y el transporte hacia el equipo físico se resuelve cuando
  haya equipo. Se puede probar el corte de líneas sin tener la impresora enfrente.

*Bloqueaba el bloque 6. Desbloqueado parcialmente: se puede construir la venta,
la caja y el ticket. Falta el equipo real solo para la prueba de impresión.*

### 10. Marca y modelo del lector — sufijo, prefijo y velocidad de disparo (§9.F5).
🟡 **BAJÓ A NO BLOQUEANTE.** En cafetería el menú se toca en pantalla; el lector solo sirve para el retail empacado. El bloque 6 puede cerrarse sin lector físico y el escaneo se valida después.

---

## Pendientes de Apéndice C todavía abiertos

- **Retención y tamaños de imágenes de producto** — sube a **bloqueante del módulo de menú digital** (ver D7).
- Auditoría del VPS → `docs/vps-state.md` → cerrar ADR-0004.

---

## Supermercado / abarrotería (cotización COT-2026-11-005 · 3-dic-2026)

Primera instalación: abarrotería en Cololaca, sábado 5-dic-2026.

- **Dónde corre:** en la PC de la caja (Windows), sin Docker. PostgreSQL, Apache y la cola como servicios de Windows; el kit vive en `instalacion/windows/` y se arma con `instalacion/empaquetar.sh`. Celulares por la red local (`http://IP`). Ver §9.H #41–#43 y #46.
- **Arquitectura decidida: "tienda principal, VPS recibe".** La tienda vende sin internet; el VPS recibe los respaldos (y después la sincronización). Hasta que llegue la sincronización, el respaldo diario sube por `scp` si hay internet.
- **Precio sugerido:** ganancia **sobre el costo** (markup: «le gano el 20 % a lo que me costó»), **por producto, y cada presentación puede llevar la suya** (5-dic-2026: la arroba al 18 %, el quintal al 15 %). Ya no hay ganancia por categoría. El costo de la arroba y el quintal sale de la libra × lo que traen.
- **Código de barras:** uno por producto (5-dic-2026). La libra, la arroba y el quintal lo comparten; al escanearlo la caja pregunta cuál, con la libra marcada. **Se sugiere y se aplica con un clic**, nunca solo: el precio del estante no cambia a espaldas de la dueña. Redondeo hacia arriba a L 0.50. Cada cambio queda en la bitácora `precios`.
- **Existencia mínima** por variante base; alertas en Existencias y en el escritorio (agotados y por agotarse).
- **Proveedores** como catálogo; la entrada guarda además el nombre congelado (§8.4).
- **Reportes:** descuentos dados, anuladas (quién cobró, quién anuló, por qué), por cajera y lo más vendido por ganancia.
- **Vencimientos (4-dic-2026):** el lote guarda **cantidad y fecha**, sin costo propio. El costo de lo vendido sigue siendo el promedio ponderado (§8.3 #7). Solo los productos marcados "Controla vencimiento" llevan lotes. FEFO automático al vender, con lo ya vencido al final. Aviso 30 días antes, y baja de vencidos o dañados como ajuste con motivo. Anular o devolver repone el mismo lote.
- **Devoluciones parciales (4-dic-2026):**
  - El dinero sale en **efectivo de la caja abierta** y el arqueo lo descuenta.
  - En cada línea se elige si el producto **vuelve al estante** (entra al costo con que salió) o si es **dañado** (no entra).
  - Si la venta fue con factura, sale **nota de crédito** con un CAI de uso `nota_credito`. Si no hay uno vigente, sale constancia interna y se avisa. Con recibo, siempre constancia.
  - Una venta con devoluciones ya no se anula.
  - El ISV del mes resta el de las devoluciones.
- **Copia en la nube (4-dic-2026):** por **replicación lógica** de PostgreSQL, a través de un túnel SSH que abre la tienda.
  - En el VPS corre **en Docker propio** (PG 18 en :5450, app en :8450, más un vhost nuevo en Nginx). No toca Hozana ni Altoque.
  - La copia es de **solo consulta**: la cajera no entra, y la base solo le da SELECT a la app.
  - Se rehace con cada actualización (`instalacion/nube/espejo.sh`).
- **La caja se cierra sola a las 11:59 p. m. (4-dic-2026)** y queda **"Pendiente de revisión"**, por si la cajera olvidó cerrarla.
  - Se congelan los totales del turno. El efectivo **no** se da por contado.
  - El que lo revisa (la cajera de ese turno o quien tenga `Revisar:CajaSesion`, la dueña) entra a Cortes de caja → **Contar y cerrar**, digita lo que hay en el cajón y el sistema calcula la diferencia.
  - Al día siguiente se puede abrir la caja nueva sin esperar la revisión; la pantalla de venta y el escritorio avisan que hay un turno por contar.
- **Lector de código en la caja:** si la pantalla de venta está abierta, lo que se escanea se agrega aunque el cursor no esté en el buscador.
- **Pendiente:**
  - Las imágenes no viajan a la copia.
  - Con HTTPS en la copia, la cámara podría escanear desde el celular (§9.F7), pero la copia es de solo consulta.

---

*Última actualización: 4 de diciembre de 2026*
