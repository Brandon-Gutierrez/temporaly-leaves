# Control de salidas temporales — sistema completo

`docker-compose.yml` es el único compose del proyecto: levanta en un mismo
servidor la API (`temporaly_leaves_backend`) y el panel web
(`temporaly_leaves_frontend`). PostgreSQL y Redis son servidores externos: no
corren en Docker. No hay un modo de desarrollo en Docker.

```text
navegador ──► web (80/443) ── /api, /sanctum, /up ──┐  red interna de Docker, HTTP
                                                    ▼
app móvil ──── HTTPS 8443 ───────────────────────► nginx ──► app (php-fpm + crond) ──► PostgreSQL y Redis
```

El navegador ve una sola dirección, la de la web. La app móvil puede apuntar a
`https://<nombre>:8443` (ese puerto debe estar abierto en el cortafuegos) o a la
dirección de la web.

## Orden de arranque

| Paso | Servicio | Arranca cuando |
|---|---|---|
| 1 | `db-check` | Siempre primero. Conecta a PostgreSQL y Redis y termina |
| 2 | `app` | `db-check` terminó bien |
| 2 | `nginx` (API) | `app` está `healthy` |
| 3 | `web` | `nginx` está `healthy` |

Si PostgreSQL o Redis no responden en `DB_CHECK_TIMEOUT` segundos, `up` termina
con error y no levanta el backend ni el frontend. El motivo queda en
`docker compose logs db-check`.

## Requisitos

- Docker con Compose v2, y las carpetas de los dos repositorios dentro de esta.
- IP o nombre y puerto de PostgreSQL y de Redis, y que permitan conexiones desde
  la IP de este servidor (cortafuegos y `pg_hba.conf`).
- PostgreSQL: una base ya creada y un usuario que pueda crear tablas, funciones y
  *triggers* en el esquema `public` (por ejemplo, el dueño de la base). No
  necesita ser superusuario.
- Redis: contraseña o usuario si los exige, número de base y si usa TLS. La
  configuración actual es para **un solo servidor Redis**: Cluster o Sentinel
  requieren cambiar `config/database.php` del backend.
- Si alguno exige TLS: `DB_SSLMODE=require` o `REDIS_SCHEME=tls`. Verificar el
  certificado del servidor contra una CA propia no está configurado.
- Si sus IP están en rangos `172.x`, avisar: pueden chocar con las redes internas
  de Docker.

## Primer despliegue

Todos los comandos se ejecutan desde esta carpeta.

```bash
cp .env.example .env    # completar: PUBLIC_HOST, APP_KEY, DB_*, REDIS_*, SUPERADMIN_*, KEY_SOFTWARE y API_*
docker compose build
docker compose run --rm app php artisan migrate --force    # crea las tablas
docker compose run --rm app php artisan db:seed --force    # roles y administrador inicial
docker compose up -d
```

Comprobar:

```bash
docker compose ps -a                      # db-check: Exited (0); el resto: healthy
curl -k https://localhost/api/health      # {"status":"OK"}
```

**El arranque no ejecuta migraciones ni datos iniciales**: siempre se corren a
mano. `db:seed` crea la cuenta ADMIN con `SUPERADMIN_ITEM`, que inicia sesión con
sus credenciales de Comteco. Se puede repetir sin duplicar nada.

## Actualizar

Después de actualizar el código:

```bash
docker compose build
docker compose run --rm app php artisan migrate --force
docker compose up -d
```

## Venir de un despliegue anterior

Antes había un compose en cada repositorio (y, antes aún, uno solo llamado
`control-salidas`). Se hace **una vez**, cuando ya tengas los datos de PostgreSQL
y Redis de Comteco; el sistema queda fuera de servicio hasta terminar.

1. Pasa al `.env` de esta carpeta los valores de los antiguos `docker/.env`.
   Conserva `APP_KEY`. `TRUSTED_PROXY` es el que estaba en el de la web; si
   habías cambiado el rango de la red compartida, ponlo en `PROXY_SUBNET`.
2. Mueve el certificado de `docker/certs/` a `certs/`, en esta carpeta.
3. Baja los contenedores antiguos y borra la red que se creaba a mano (su rango
   choca con la nueva). Ejecútalo desde una carpeta sin compose, como tu carpeta
   personal:

   ```bash
   docker compose -p control-salidas-web down
   docker compose -p control-salidas-api down
   docker compose -p control-salidas down --remove-orphans
   docker network rm control-salidas
   ```

4. Haz el primer despliegue y, cuando funcione, borra los antiguos `docker/.env`
   y `docker/certs/` de cada repositorio: contienen secretos.

Sin `-v`, los volúmenes con los datos de la instalación de un solo compose quedan
en disco. Cuando **no necesites los datos antiguos**, se borran sin vuelta atrás
con `docker volume rm control-salidas_pgdata control-salidas_redisdata`.

## Tareas programadas (crontab)

El `crond` de Alpine, dentro de `app`, ejecuta `php artisan schedule:run` cada
minuto como `www-data`. La línea está en
[crontab](temporaly_leaves_backend/docker/crontab); el `Dockerfile` la copia a la
imagen, así que **cambiarla exige reconstruirla**. El horario de cada tarea se
define en [routes/console.php](temporaly_leaves_backend/routes/console.php): hoy,
la sincronización de motivos con Comteco a las 00:00 de lunes a viernes (hora de
Bolivia), con reintentos a las 00:15 y 00:30.

Cómo comprobar que se ejecuta:

1. Pasados 5 minutos del arranque, `docker compose ps` debe mostrar `app` como
   `healthy`. Si el planificador lleva más de 3 minutos sin terminar bien, pasa a
   `unhealthy` (Docker lo marca, no lo reinicia).
2. `docker compose exec app stat -c %y /tmp/scheduler.heartbeat`: la hora avanza
   cada minuto.
3. `docker compose exec app php artisan schedule:list`: próximas ejecuciones.
4. Después de las 00:00 de un día hábil, `docker compose logs app` muestra
   `Running ["artisan" reasons:sync --scheduled]` y el resultado.

Para ejecutar una tarea al momento:
`docker compose exec -u www-data app php artisan schedule:test`. **Sincroniza de
verdad con Comteco.** Usa siempre `-u www-data`: como root dejaría en
`storage/logs` un archivo que el cron no puede sobrescribir (se corrige
reiniciando `app`).

## HTTPS y certificado

La web y la API usan el mismo certificado, en la carpeta `certs/`:

| Archivo | Contenido |
|---|---|
| `fullchain.pem` | El certificado del servidor y, debajo, los certificados intermedios de la entidad emisora. Sin los intermedios, la app móvil puede rechazar la conexión aunque el navegador la acepte. |
| `privkey.pem` | La clave privada, sin contraseña. |

Si faltan, se genera uno **autofirmado** para poder probar (los navegadores y la
app móvil no confían en él). Para poner el real, reemplaza los dos archivos
(quizá con `sudo`) y ejecuta `docker compose restart nginx web`. Antes, comprueba
el nombre y el vencimiento, y que las dos últimas órdenes den el mismo resultado
(la clave corresponde al certificado):

```bash
openssl x509 -in certs/fullchain.pem -noout -subject -issuer -enddate
openssl x509 -in certs/fullchain.pem -noout -pubkey | openssl sha256
openssl pkey -in certs/privkey.pem -pubout | openssl sha256
```

El certificado de Comteco informado es el comodín `*.comteco.com.bo` (emisor
*SSL.com TLS Issuing RSA CA R1*), que **vence el 13/02/2027**.

- Un comodín cubre un solo nivel, como `salidas.comteco.com.bo`, y no una IP.
  Cuando Comteco asigne el nombre, ponlo en `PUBLIC_HOST` y entra por ese nombre,
  también desde la app móvil.
- Si Comteco pone **su propio proxy** delante, indica su IP en `TRUSTED_PROXY`.
  Si el proxy habla con este servidor por HTTPS, la configuración sirve como
  está. Si le habla por **HTTP (80)**, hay que cambiar
  `temporaly_leaves_frontend/docker/nginx/default.conf.template`: tal como está,
  produce un bucle de redirecciones.

## Reinicio del servidor

El orden de arranque se aplica al ejecutar `docker compose up`. Si el servidor se
reinicia, Docker levanta los contenedores sin ese orden: `app` espera por su
cuenta a PostgreSQL y Redis, y la web responde 502 en `/api` hasta que la API
está lista.
