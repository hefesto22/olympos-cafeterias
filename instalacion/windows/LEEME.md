# Olympo POS — instalación en la PC de la tienda (Windows)

Sin Docker. Todo queda como **servicios de Windows**: arrancan solos al prender la PC y, si algo se cae, Windows y el vigilante lo levantan solos.

| Pieza | Dónde queda | Cómo corre |
|---|---|---|
| PostgreSQL 18 | `C:\Program Files\PostgreSQL\18` | servicio `postgresql-x64-18`, solo localhost |
| PHP 8.5 | `C:\olympo\php` | dentro de Apache |
| Apache 2.4 | `C:\olympo\apache` | servicio `OlympoApache`, puerto 80, solo red local |
| El sistema | `C:\olympo\app` | — |
| Cola de trabajos | `C:\olympo\herramientas\OlympoCola.exe` | servicio `OlympoCola` |
| Programador | tarea `Olympo - Programador` | cada minuto |
| Respaldo | tarea `Olympo - Respaldo` → `C:\olympo\respaldos` | 1:00 p. m. y 7:30 p. m. |
| Vigilante | tarea `Olympo - Vigilante` | cada 5 minutos levanta lo caído |
| Copia en la nube | servicio `OlympoNube` (opcional) | túnel al VPS, se levanta solo |
| Claves generadas | `C:\olympo\claves.txt` | solo administradores |

---

## 0. En la Mac, antes de ir

```bash
cd ~/Herd/punto-de-venta-olympos && bash instalacion/empaquetar.sh
```

Deja `instalacion/dist/olympo-kit/`. Esa carpeta **completa** va a la memoria USB: scripts, el zip del sistema y `descargas\` (PHP, Apache, PostgreSQL, Visual C++, WinSW y Chrome). En la tienda no hace falta internet para instalar.

**Probalo antes en una máquina virtual con Windows** (los mismos 3 pasos). Lo que solo se puede probar en Windows: que Apache cargue PHP, que la cola arranque como servicio y que Chrome imprima solo.

## 1. En la tienda, antes de los scripts

1. La PC con Windows 10 u 11 actualizado, conectada al router de la tienda.
2. **Reservá la IP de la PC en el router** (DHCP estático), o poné IP fija en Windows. Si la IP cambia, los celulares dejan de encontrar el sistema.
3. Instalá el **driver de la impresora térmica** y hacé una página de prueba desde Windows.
4. Copiá `olympo-kit` de la USB a `C:\olympo-kit`.

## 2. Los tres pasos

Abrí **PowerShell como administrador** (clic derecho en Inicio → *Terminal (administrador)*):

```powershell
cd C:\olympo-kit
Get-ChildItem -Recurse | Unblock-File
powershell -ExecutionPolicy Bypass -File .\1-preparar.ps1
```

Al terminar dice la IP. **Reiniciá la PC.** Después, otra vez PowerShell como administrador:

```powershell
cd C:\olympo-kit
powershell -ExecutionPolicy Bypass -File .\2-instalar-sistema.ps1
```

Pregunta el nombre de la tienda, RTN, teléfono, dirección, el **primer usuario** (el tuyo de administrador) y si querés **usuarios de prueba**. Al final dice las direcciones:

- En la caja: `http://localhost`
- En los celulares (conectados al Wi-Fi de la tienda): `http://LA-IP`

El paso 3 se corre **en la sesión de Windows que usa la cajera** (la impresora predeterminada y el arranque automático son de cada usuario):

```powershell
powershell -ExecutionPolicy Bypass -File C:\olympo-kit\3-caja.ps1
```

Pide elegir la impresora térmica de una lista. Deja el acceso **Olympo Caja** en el escritorio y en el arranque de Windows: Chrome en ventana propia que imprime el ticket directo, sin preguntar.

### Usuarios de prueba

Un administrador y dos cajeros, con la misma clave, para probar los roles antes de abrir:

| Correo | Rol |
|---|---|
| `administrador@prueba.test` | Administrador |
| `cajero1@prueba.test` | Cajera |
| `cajero2@prueba.test` | Cajera |

La clave sale en pantalla al final del paso 2 y queda en `C:\olympo\claves.txt` (`USUARIOS_PRUEBA`). Si dijiste que no, o en una PC ya instalada:

```powershell
powershell -ExecutionPolicy Bypass -File C:\olympo\kit\usuarios-prueba.ps1
```

Correrlo otra vez les pone una clave nueva. Para que los dos cajeros cobren al mismo tiempo, agregá **Caja 2** en Configuración → Cajas.

## 3. Antes de irte

- [ ] Panel → Usuarios: crear a la **dueña** (rol Dueña) y a la **cajera** (rol Cajera). Probar el login de la cajera: no tiene que ver costos.
- [ ] Cargar o importar los productos, con su ganancia por categoría.
- [ ] Venta de prueba con la cajera: escanear, cobrar, **el ticket sale solo**, el cajón abre. Anularla con la dueña.
- [ ] **Cajón:** la RPT004 lo abre por pulso al cortar el papel. Si no abre, el **DIP switch 6 en ON** (abre en cada corte). Apagá la impresora antes de mover los switches.
- [ ] Un perecedero (leche, embutido) con **Controla vencimiento**: registrar una entrada con fecha y revisar que aparece en **Vencimientos**.
- [ ] Devolución de prueba: Ventas → Ver → **Devolver productos**. Sale el comprobante y el corte de caja la descuenta.
- [ ] Si la tienda factura con CAI: registrar también el CAI de **notas de crédito** (CAI → "Para qué documento"). Sin él, las devoluciones de facturas salen como constancia interna.
- [ ] En un celular: `http://LA-IP` → iniciar sesión → *Agregar a pantalla de inicio*.
- [ ] Apagar y prender la PC: tiene que abrir sola en la pantalla de venta.
- [ ] `salud.ps1` dice **TODO BIEN**.
- [ ] Si creaste usuarios de prueba, **desactivarlos**: `powershell -ExecutionPolicy Bypass -File C:\olympo\kit\usuarios-prueba.ps1 -Desactivar`. No se borran (sus ventas de prueba apuntan a ellos): solo dejan de poder entrar.
- [ ] Copiar `C:\olympo\claves.txt` a tu gestor de contraseñas.

## Día a día

No hay que hacer nada: prender la PC y vender. Si la cajera no cerró la caja, a las 11:59 p. m. se cierra sola y queda **Pendiente de revisión** en Cortes de caja: al otro día se cuenta el efectivo con **Contar y cerrar**. Necesita la tarea `Olympo - Programador` corriendo; si la PC estaba apagada, se cierra al prenderla.

Si llaman diciendo que "no abre", PowerShell como administrador:

```powershell
powershell -ExecutionPolicy Bypass -File C:\olympo\kit\salud.ps1 -Reparar
```

Revisa servicios, que el sistema responda, disco, último respaldo e IP, y levanta lo que esté caído.

| Qué | Dónde mirar |
|---|---|
| Errores del sistema | `C:\olympo\app\storage\logs` |
| Errores de Apache | `C:\olympo\logs\apache-error.log` |
| Respaldos | `C:\olympo\logs\respaldos.log` |
| Lo que el vigilante reparó | `C:\olympo\logs\vigilante.log` |

## Respaldos

`respaldo.ps1` guarda la base completa (`.dump`) dos veces al día y las imágenes una vez al día, en `C:\olympo\respaldos`. Se quedan los últimos 30 de la base y 5 de imágenes. **Cada respaldo se verifica** (`pg_restore --list`) al hacerlo. Si la PC estaba apagada a la hora del respaldo, corre al prenderla.

### Subir al VPS

Usa el mismo usuario del VPS que la copia en la nube. Ese usuario se crea con el paso 1 de `instalacion/nube/LEEME.md`.

En la PC de la tienda, la llave (una sola vez):

```powershell
ssh-keygen -t ed25519 -N '""' -C tienda-cololaca -f C:\olympo\respaldos\llave_vps
icacls C:\olympo\respaldos\llave_vps /inheritance:r /grant:r "*S-1-5-18:F" "*S-1-5-32-544:F"
Get-Content C:\olympo\respaldos\llave_vps.pub
```

La línea que imprime es la `LLAVE` del paso 1 del VPS. Después, `C:\olympo\respaldos\vps.txt`:

```
HOST=la-ip-o-dominio-del-vps
PUERTO=22
USUARIO=tienda-cololaca
CARPETA=/home/tienda-cololaca/respaldos
PUERTO_TUNEL=15432
```

Probalo: `powershell -ExecutionPolicy Bypass -File C:\olympo\kit\respaldo.ps1`. Tiene que decir *Subido al VPS*. Sin internet no falla: queda local y se sube en el próximo.

### Copia en la nube (para ver desde el celular fuera de la tienda)

Con el `vps.txt` de arriba:

```powershell
powershell -ExecutionPolicy Bypass -File C:\olympo\kit\nube.ps1
```

Reinicia PostgreSQL unos segundos, deja publicada la base y crea el servicio `OlympoNube`: un túnel SSH hacia el VPS que se levanta solo cada vez que vuelve el internet. El resto se hace en el VPS: `instalacion/nube/LEEME.md`.

### Restaurar un respaldo

⚠️ Reemplaza TODO lo que hay en la base por lo del respaldo.

```powershell
New-Item C:\olympo\actualizando.txt -Force
Stop-Service OlympoCola, OlympoApache
$env:PGPASSWORD = (Select-String -Path C:\olympo\claves.txt -Pattern '^DB_PASSWORD=(.*)').Matches[0].Groups[1].Value
& 'C:\Program Files\PostgreSQL\18\bin\pg_restore.exe' -h 127.0.0.1 -U olympo -d olympo_pos --clean --if-exists C:\olympo\respaldos\ARCHIVO.dump
Start-Service OlympoApache, OlympoCola
Remove-Item C:\olympo\actualizando.txt
```

## Actualizaciones automáticas (5-dic-2026)

En la Mac, cada versión:

```bash
cd ~/Herd/punto-de-venta-olympos && bash instalacion/empaquetar.sh && bash instalacion/publicar.sh
```

`publicar.sh` firma el zip con la llave que solo está en la Mac (`~/.olympo`) y lo sube al VPS. La tarea **Olympo - Actualizador** de cada tienda revisa cada 30 minutos, baja la versión nueva sin detener nada, **verifica la firma y el SHA-256**, y la instala:

- de noche (9 p. m. a 6 a. m.) o en la primera hora después de prender la PC, y
- **nunca con un turno de caja abierto**.

Si algo falla, vuelve sola a la versión anterior (deshace las migraciones de esa versión) y no la reintenta hasta que se publique otra. Registro: `C:\olympo\logs\actualizador.log` y `actualizaciones.log`.

Configurarlo en una tienda (el paso 2 lo pregunta; si no, después):

```powershell
powershell -ExecutionPolicy Bypass -File C:\olympo\kit\actualizador.ps1 -Configurar
```

Pide usuario y clave de la tienda (los da `servidor-actualizaciones.sh` en el VPS, ver `instalacion/nube/LEEME.md`). También apaga el inicio rápido de Windows: con él, "Apagar" no apaga de verdad y la PC no sabe que se acaba de prender.

Instalar ya lo publicado, sin esperar la noche (solo si no hay turno abierto):

```powershell
powershell -ExecutionPolicy Bypass -File C:\olympo\kit\actualizador.ps1 -Ahora
```

Una PC instalada con un kit anterior a las actualizaciones automáticas se pone al día **una vez a mano** con `actualizar.ps1` (abajo) y después `-Configurar`.

## Actualizar a mano

En la Mac, `bash instalacion/empaquetar.sh`. A la PC solo hace falta copiar los scripts y el `olympo-pos-*.zip` nuevo (no `descargas\`) a `C:\olympo-kit`, reemplazando. **Con la tienda cerrada**:

```powershell
powershell -ExecutionPolicy Bypass -File C:\olympo-kit\actualizar.ps1
```

Toma el zip más nuevo de esa carpeta, actualiza los scripts de `C:\olympo\kit`, respalda primero, prepara la versión nueva aparte, detiene el sistema ~2 minutos, cambia de carpeta y corre las migraciones. La versión anterior queda en `C:\olympo\app-anterior`.

Si algo falla después de detener el sistema, `actualizar.ps1` vuelve solo a la versión anterior: deshace las migraciones de la versión nueva, cambia de carpeta y arranca.

### Volver atrás a mano

Solo si la vuelta automática no pudo, la versión nueva falla **y no corrió ninguna migración nueva** (si corrió, primero hay que restaurar el respaldo de antes):

```powershell
New-Item C:\olympo\actualizando.txt -Force
Stop-Service OlympoCola, OlympoApache
Rename-Item C:\olympo\app C:\olympo\app-fallida
Rename-Item C:\olympo\app-anterior C:\olympo\app
Start-Service OlympoApache, OlympoCola
Remove-Item C:\olympo\actualizando.txt
```

## Lo que en la tienda NO hay (a propósito)

- **Redis y Horizon:** la cache, las sesiones y la cola van a la base. La pantalla `/horizon` no funciona aquí.
- **HTTPS:** la red es local. Por eso **la cámara del celular no escanea códigos** (el navegador exige HTTPS, §9.F7). En la caja se escanea con el lector USB; en el celular se busca por nombre. Llega con la sincronización al VPS.
- **Detener a mano un servicio:** el vigilante lo vuelve a levantar en 5 minutos. Para que no lo haga, crear `C:\olympo\actualizando.txt` y borrarlo al terminar.
