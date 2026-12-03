# Control de salidas temporales — sistema completo

`docker-compose.yml` levanta en un solo servidor la API
(`temporaly_leaves_backend`) y el panel web (`temporaly_leaves_frontend`).
PostgreSQL y Redis son servidores externos: no corren en Docker.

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

## Primer despliegue

Requisitos: Docker con Compose v2, y las carpetas de los dos repositorios dentro
de esta. Todos los comandos se ejecutan desde aquí.

```bash
docker network create --subnet 172.30.0.0/24 control-salidas   # una sola vez
cp .env.example .env                                           # completar
docker compose build
docker compose run --rm app php artisan migrate --force        # crea las tablas
docker compose run --rm app php artisan db:seed --force        # roles y administrador
docker compose up -d
```

Comprobar:

```bash
docker compose ps -a                      # db-check: Exited (0); el resto: healthy
curl -k https://localhost/api/health      # {"status":"OK"}
```

Si antes desplegabas cada repositorio por separado, baja esos contenedores una
vez (ocupan los mismos puertos):

```bash
docker compose -p control-salidas-web down
docker compose -p control-salidas-api down
```

## Actualizar

```bash
docker compose build
docker compose run --rm app php artisan migrate --force
docker compose up -d
```

## A tener en cuenta

- Los certificados siguen en la carpeta `docker/certs/` de cada repositorio. Si
  faltan, se genera uno autofirmado.
- Los `docker/.env` de cada repositorio no se usan aquí: manda el `.env` de esta
  carpeta.
- El orden se aplica al ejecutar `docker compose up`. Si el servidor se
  reinicia, Docker levanta los contenedores sin ese orden: `app` espera por su
  cuenta a PostgreSQL y Redis, y la web responde 502 en `/api` hasta que la API
  está lista.
- El detalle de cada parte está en el README de su repositorio.
