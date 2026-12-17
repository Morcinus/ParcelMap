# ParcelMap

The data importer prepares parcel geometry and details for a map of the Jičín district. The initial coverage is Jičín, Holín, Kbelnice u Jičína, and Valdice.

## Import parcel data

Install Docker with Compose and start the Docker engine. PHP 8.4, Composer, GDAL, and SQLite run inside the Alpine-based importer image. The first image build downloads these dependencies.

```sh
docker compose run --build --rm importer
```

The first run downloads the official [ČÚZK INSPIRE cadastral parcel archives](https://services.cuzk.gov.cz/gml/inspire/cp/epsg-4258/). It keeps the ZIPs and generated data in the `parcel-data` Docker volume. Subsequent runs reuse the cached ZIPs and build a new snapshot from them.

To see the active snapshot ID, coverage, bounds, and per-area parcel counts, run

```sh
docker compose run --rm importer cat /data/current.json
```

## How the import works

The PHP command extracts the source GML and calls GDAL to build a temporary GeoPackage. The mapping explicitly selects the polygon geometry, since a parcel can also contain a reference point. Each parcel keeps its source ID, parcel number as text, and recorded area in square metres.

| Output in each snapshot | Contents |
| --- | --- |
| `parcels.mbtiles` | Mapbox Vector Tiles with a `coverage` layer at zooms 9–13 and a `parcels` layer at zooms 14–18. The latter includes `parcel_id` for selection. |
| `parcels.sqlite` | Parcel details keyed by `parcel_id`, including the cadastral area code and name. |
| `snapshot.json` | Coverage, source URLs, bounds, import time, and parcel counts. |

Both SQLite files are built and checked before the importer replaces `current.json`. If a build fails, the previous snapshot stays active. The web service will use this volume read-only. Source archives and generated snapshots stay out of Git.

## Import measurements

On Docker Desktop, one run with an empty data volume took **39 seconds**, including the four downloads and excluding the image build.

| Cadastral area | Imported parcels |
| --- | ---: |
| Jičín | 12,307 |
| Holín | 1,798 |
| Kbelnice u Jičína | 781 |
| Valdice | 1,021 |
| **Total** | **15,907** |

The MBTiles file held **2,945 tiles** and used **6.6 MiB**. The parcel database used **0.8 MiB**. The largest compressed tile was **198 KiB** at zoom 14. The next performance check is to measure how quickly those tiles appear while panning and zooming in Chrome and Firefox.

## Test the import

```sh
docker compose run --build --rm importer composer test
```

The tests use a small local GML fixture, GDAL, and real SQLite files. They check that a decoded vector tile contains the correct polygon and parcel ID, that the ID opens the matching details record, and that a failed build keeps the last snapshot. The failure test deliberately sends invalid GML through GDAL, so a GDAL error is expected during a passing run.
