# ParcelMap

## Import data

Start Docker, then run

```sh
docker compose run --build --rm importer
```

## View coverage

```sh
docker compose run --rm importer cat /data/current.json
```

## Run tests

```sh
docker compose run --build --rm importer composer test
```
