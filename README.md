# ParcelMap

## Import data

Start Docker, then run

```sh
docker compose run --build --rm importer
```

## Refresh data

```sh
docker compose run --build --rm importer php scripts/import.php --refresh
```

## Start the map

```sh
docker compose up --build
```

Open [localhost:8080](http://localhost:8080).

## View coverage

```sh
docker compose run --rm importer cat /data/current.json
```

## Run tests

```sh
docker compose run --build --rm importer composer test
```

## Run browser tests

```sh
docker compose -p parcelmap-test -f compose.yaml -f compose.test.yaml run --build --rm importer php tests/prepare-map-fixture.php
docker compose -p parcelmap-test -f compose.yaml -f compose.test.yaml run --build --rm browser-tests
docker compose -p parcelmap-test -f compose.yaml -f compose.test.yaml down --volumes
```
