# ParcelMap

Jednoduchá aplikace pro zobrazování mapy parcel v okrese Jičín.

V tomto dokumentu lze nalézt základní popis fungování aplikace. Má rozhodnutí při implementaci jsou popsána v dokumentu [NOTES.md](NOTES.md).

## Popis aplikace

Aplikace je rozdělena na frontendovou a backendovou část. Pro běh aplikace je využíván Docker. Mapa zahrnuje celý okres Jičín a je připravena na rozšíření o další části ČR.

### Backend část

Backend část je naprogramována v čistém PHP 8.4 bez využití frameworků. Aplikace spuštěním příkazu načte data z ČÚZK ze sady INSPIRE CPX jako ZIP archivy, které následně extrahuje. Data jsou zpracována nástrojem GDAL a uložena do dvou databází SQLite. Databáze `parcels.sqlite` ukládá informace o parcelách a databáze `parcels.mbtiles` obsahuje předem vygenerované vektorové mapové dlaždice ve formátu MBTiles. [Zdroj dat ČÚZK](https://services.cuzk.gov.cz/gml/inspire/cpx/epsg-4258/)

Příkaz pro import dat lze spustit také s přepínačem `--refresh`. Importer pomocí podmíněných HTTP požadavků ověří stav ZIP souborů na serveru ČÚZK a při odpovědi HTTP 304 použije dříve stažený soubor. Pokud se vstupní data nezměnila a existuje platný snapshot, import skončí s využitím aktuálního snapshotu.

V této verzi aplikace je třeba import provést ručně. V produkční aplikaci by se příkaz pro aktualizaci dat spouštěl například každý den v noci.

API aplikace poskytuje tři endpointy.

- `GET /api/snapshot` – vrací ID aktuálního snapshotu, datum importu, geografický rozsah mapy a seznam katastrálních území s počtem parcel.
- `GET /api/snapshots/{snapshotId}/tiles/{z}/{x}/{y}.pbf` – vrací vektorovou mapovou dlaždici pro daný snapshot, úroveň přiblížení a souřadnice dlaždice.
- `GET /api/snapshots/{snapshotId}/parcels/{parcelId}` – vrací informace o konkrétní parcele ve zvoleném snapshotu ve formátu JSON.

### Frontend část

Frontend aplikace je naprogramovaný v TypeScriptu s využitím knihoven React a MapLibre GL pro vykreslování mapy a parcel. Frontend také využívá UI knihovnu komponentů Mantine. Mapový podklad poskytuje OpenFreeMap. Při oddálení se zobrazují hranice katastrálních území a od úrovně přiblížení 14 se vykreslují jednotlivé parcely.

### Testování

Do aplikace jsem zahrnul několik jednoduchých testů, které ověřují základní funkčnost aplikace. Na frontendové části jsem využil Playwright a na backendové části PHPUnit.

## Spuštění

Pro spuštění aplikace je třeba mít nainstalovaný a spuštěný **Docker s Docker Compose**. Potřebné prostředí PHP 8.4, Composer, GDAL a Node.js 24 zajišťují Docker kontejnery. Následující příkazy se spouštějí v kořenovém adresáři projektu.

### Import dat z ČÚZK

První import celého okresu Jičín může podle výkonu počítače a rychlosti připojení trvat přibližně 10–15 minut.

```sh
docker compose run --build --rm importer
```

### Aktualizace importovaných dat z ČÚZK

```sh
docker compose run --build --rm importer php scripts/import.php --refresh
```

### Spuštění aplikace

```sh
docker compose up --build
```

Aplikace je dostupná na [localhost:8080](http://localhost:8080).

### Spuštění testů

Backendové testy (PHPUnit)

```sh
docker compose run --build --rm importer composer test
```

Frontendové testy (Playwright) používají samostatný Docker Compose projekt s ukázkovými daty.

```sh
docker compose -p parcelmap-test -f compose.yaml -f compose.test.yaml run --build --rm importer php tests/prepare-map-fixture.php
docker compose -p parcelmap-test -f compose.yaml -f compose.test.yaml run --build --rm browser-tests
docker compose -p parcelmap-test -f compose.yaml -f compose.test.yaml down --volumes
```
