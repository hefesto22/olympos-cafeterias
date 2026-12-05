# Olympo POS — copia de consulta en la nube (VPS)

**Decisión: la tienda es la principal y el VPS recibe.** La tienda vende con su propia base aunque se caiga el internet. El VPS recibe una **copia de solo consulta** por replicación de PostgreSQL. Cuando hay internet, cada venta llega en segundos. Desde el celular, fuera de la tienda, la dueña ve ventas, existencias, cortes y reportes. **En la copia no se vende ni se cambia nada:** para eso está la tienda.

```
PC de la tienda (Windows)                         VPS
┌──────────────────────────┐   túnel SSH   ┌──────────────────────────────────┐
│ PostgreSQL 18 :5432      │──────────────▶│ 127.0.0.1:15432 (llega la tienda)│
│  publicación olympo_nube │  (sale de la  │ Postgres 18 propio :5450 (Docker)│
│ servicio OlympoNube      │   tienda; no  │  suscripción olympo_nube         │
└──────────────────────────┘   abre puertos│ App PHP 8.5 :8450 (Docker)       │
                               en la tienda)│ Nginx del VPS → https://dominio │
                                            └──────────────────────────────────┘
```

Nada de esto toca Hozana, Altoque, ni su Postgres, Redis o Nginx: son contenedores propios en puertos propios, escuchando solo en 127.0.0.1. Lo único compartido es **un archivo nuevo de vhost** en el Nginx del VPS.

## 1. En el VPS: el usuario del túnel y de los respaldos

⚠️ Como root. Crea un usuario nuevo y no toca nada más. Pegá la llave pública de la tienda (`C:\olympo\respaldos\llave_vps.pub`, ver el LEEME de Windows) donde dice `LLAVE`:

```bash
useradd -m -s /bin/bash tienda-cololaca && mkdir -p /home/tienda-cololaca/respaldos /home/tienda-cololaca/.ssh && echo 'restrict,port-forwarding,permitlisten="127.0.0.1:15432" LLAVE' > /home/tienda-cololaca/.ssh/authorized_keys && chmod 700 /home/tienda-cololaca/.ssh && chmod 600 /home/tienda-cololaca/.ssh/authorized_keys && chown -R tienda-cololaca: /home/tienda-cololaca
```

`restrict` le quita todo (terminal, agente, reenvíos) y solo le devuelve el túnel hacia `127.0.0.1:15432`. Con esa llave no se puede abrir una consola en el VPS.

## 2. En la PC de la tienda

Con `C:\olympo\respaldos\vps.txt` completo (LEEME de Windows), PowerShell como administrador:

```powershell
powershell -ExecutionPolicy Bypass -File C:\olympo\kit\nube.ps1
```

Al final imprime `PUERTO_TUNEL` y `REPLICADOR_PASSWORD`. Van al paso 3.

## 3. En el VPS: la copia

Copiar la carpeta `olympo-nube` del kit al VPS (la arma `empaquetar.sh` en la Mac):

```bash
scp -r instalacion/dist/olympo-nube root@VPS:/opt/olympo-espejo-cololaca
```

En el VPS:

```bash
cd /opt/olympo-espejo-cololaca && cp espejo.conf.ejemplo espejo.conf && nano espejo.conf
```

Completar `DOMINIO`, `PUERTO_TUNEL` y `REPLICADOR_PASSWORD`. Después, con la PC de la tienda prendida:

```bash
cd /opt/olympo-espejo-cololaca && sudo bash espejo.sh
```

Construye la imagen (la primera vez tarda unos minutos), crea la base, copia todo lo de la tienda y deja la app en `127.0.0.1:8450`.

## 4. Dominio y HTTPS

Registro DNS `A` del dominio (p. ej. `cololaca.olympohn.com`) apuntando al VPS. Después, el vhost:

```bash
cat > /etc/nginx/sites-available/olympo-espejo-cololaca <<'EOF'
server {
    listen 80;
    server_name cololaca.olympohn.com;
    client_max_body_size 25m;
    location / {
        proxy_pass http://127.0.0.1:8450;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
EOF
ln -s /etc/nginx/sites-available/olympo-espejo-cololaca /etc/nginx/sites-enabled/ && nginx -t && systemctl reload nginx && certbot --nginx -d cololaca.olympohn.com
```

⚠️ `nginx -t` primero. Si falla, **no recargues**: un error en el Nginx compartido tumba también a los otros sistemas.

La dueña entra con **su mismo usuario y contraseña de la tienda**: los usuarios también llegan por la copia. La cajera no puede entrar a la copia.

## Actualizaciones automáticas (5-dic-2026)

Las tiendas bajan las versiones nuevas de `https://actualizaciones.olympohn.com` (registro DNS `A` al VPS). En la Mac, una vez por tienda:

```bash
cd ~/Herd/punto-de-venta-olympos && scp instalacion/nube/servidor-actualizaciones.sh root@VPS:/root/ && ssh -t root@VPS 'bash /root/servidor-actualizaciones.sh cololaca'
```

Crea `/var/www/olympo-actualizaciones`, la clave de esa tienda (la muestra una sola vez), el sitio en Nginx con usuario y clave, y el HTTPS si el DNS ya responde (si no, correrlo otra vez después: no cambia la clave). Si `nginx -t` falla con el sitio nuevo, lo quita y no recarga: los demás sitios del VPS no se tocan. Las versiones las sube `instalacion/publicar.sh` desde la Mac.

## Cuando se actualiza la tienda

1. Primero la tienda (`actualizar.ps1`, que ya publica las tablas nuevas).
2. Después el VPS, con el **mismo** zip: copiarlo como `olympo-pos.zip` y volver a correr `sudo bash espejo.sh`. **Rehace la copia desde cero**, de unos segundos a un par de minutos. Así nunca quedan dos esquemas distintos peleando, que es como se rompe una replicación.

Mientras la tienda tenga la versión nueva y el VPS la vieja, la copia se queda esperando sin perder nada. Retoma sola al correr `espejo.sh`.

## Revisar que llega

Arriba de la copia dice **"Última venta recibida: …"**. En el VPS:

```bash
cd /opt/olympo-espejo-cololaca && docker compose exec db psql -U postgres -p 5450 -d olympo_espejo -c "SELECT subname, received_lsn, latest_end_time FROM pg_stat_subscription"
```

En la tienda, el servicio `OlympoNube` aparece en `salud.ps1`.

## Si la tienda pasa días sin internet

Nada que hacer: la tienda vende igual y guarda los cambios hasta **2 GB** (meses de ventas de una abarrotería). Si se pasa de eso, deja de guardar para no llenar el disco. En ese caso, `sudo bash espejo.sh` rehace la copia.

## Lo que la copia NO tiene

- **Las imágenes** (logo, fotos de productos): viajan los datos, no los archivos. Se ve sin logo.
- **La pantalla de venta, anular, devolver, ajustar y editar:** se ven los datos, pero los botones no aparecen. Además, la base no deja escribir: el usuario de la app solo tiene SELECT.
