import { useEffect, useRef, useState, type RefObject } from 'react';
import { AttributionControl, Map, NavigationControl, setWorkerUrl, type LayerSpecification, type StyleSpecification } from 'maplibre-gl';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url';
import { snapshotPath, type Snapshot } from './api';

setWorkerUrl(workerUrl);

const source = 'cadastral-data';
const parcels = 'parcels';
const detailZoom = 14;
const basemap = 'https://tiles.openfreemap.org/styles/positron';

const cadastralLayers: LayerSpecification[] = [
  {
    id: 'coverage-fill', type: 'fill', source, 'source-layer': 'coverage', maxzoom: detailZoom,
    paint: { 'fill-color': '#65aa89', 'fill-opacity': 0.19 },
  },
  {
    id: 'coverage-outline', type: 'line', source, 'source-layer': 'coverage', maxzoom: detailZoom,
    paint: { 'line-color': '#226c50', 'line-width': 1.7 },
  },
  {
    id: 'parcel-fill', type: 'fill', source, 'source-layer': parcels, minzoom: detailZoom,
    paint: {
      'fill-color': ['case', ['boolean', ['feature-state', 'selected'], false], '#f4c664', '#4b9471'],
      'fill-opacity': ['case', ['boolean', ['feature-state', 'selected'], false], 0.72, 0.13],
    },
  },
  {
    id: 'parcel-outline', type: 'line', source, 'source-layer': parcels, minzoom: detailZoom,
    paint: {
      'line-color': ['case', ['boolean', ['feature-state', 'selected'], false], '#815516', '#38745c'],
      'line-width': ['case', ['boolean', ['feature-state', 'selected'], false], 2.5, 0.65],
    },
  },
];

export function fitOverview(map: Map, snapshot: Snapshot, duration = 0) {
  map.fitBounds(snapshot.bounds, { padding: 48, maxZoom: 13, duration });
}

async function loadStyle(snapshot: Snapshot, signal: AbortSignal): Promise<StyleSpecification> {
  let style: StyleSpecification = {
    version: 8,
    sources: {},
    layers: [{ id: 'background', type: 'background', paint: { 'background-color': '#e8eee6' } }],
  };
  try {
    const response = await fetch(basemap, { signal: AbortSignal.any([signal, AbortSignal.timeout(2200)]) });
    if (response.ok) {
      const remote = (await response.json()) as StyleSpecification;
      if (remote.version === 8 && remote.sources && Array.isArray(remote.layers)) {
        style = remote;
      }
    }
  } catch {
    // The local background still lets the parcel layer load without the basemap.
  }

  return {
    ...style,
    sources: {
      ...style.sources,
      [source]: {
        type: 'vector',
        tiles: [`${window.location.origin}${snapshotPath(snapshot)}/tiles/{z}/{x}/{y}.pbf`],
        bounds: snapshot.bounds,
        minzoom: 9,
        maxzoom: 18,
        promoteId: { [parcels]: 'parcel_id' },
        attribution: '<a href="https://cuzk.gov.cz/" target="_blank" rel="noopener noreferrer">ČÚZK</a>',
      },
    },
    layers: [...style.layers, ...cadastralLayers],
  };
}

type Props = {
  snapshot: Snapshot;
  mapRef: RefObject<Map | null>;
  selectedId: string | null;
  onSelect: (id: string | null) => void;
  onParcelZoom: (visible: boolean) => void;
};

export function ParcelMap({ snapshot, mapRef, selectedId, onSelect, onParcelZoom }: Props) {
  const containerRef = useRef<HTMLDivElement>(null);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    const abort = new AbortController();
    let map: Map | undefined;

    void loadStyle(snapshot, abort.signal).then((style) => {
      if (abort.signal.aborted || !containerRef.current) return;
      try {
        map = new Map({
          container: containerRef.current,
          style,
          attributionControl: false,
          renderWorldCopies: false,
          maxZoom: 21,
          dragRotate: false,
          pitchWithRotate: false,
          locale: {
            'NavigationControl.ZoomIn': 'Přiblížit',
            'NavigationControl.ZoomOut': 'Oddálit',
            'Map.Title': 'Katastrální mapa',
            'AttributionControl.ToggleAttribution': 'Zdroje mapy',
          },
        });
      } catch {
        setFailed(true);
        setLoading(false);
        return;
      }

      const instance = map;
      mapRef.current = instance;
      instance.addControl(new NavigationControl({ showCompass: false }), 'top-right');
      instance.addControl(new AttributionControl({ compact: true }), 'bottom-right');
      fitOverview(instance, snapshot);

      const updateZoom = () => onParcelZoom(instance.getZoom() >= detailZoom);
      instance.on('zoom', updateZoom);
      updateZoom();
      instance.on('movestart', () => setLoading(true));
      instance.on('idle', () => setLoading(false));
      instance.on('click', (event) => {
        if (instance.getZoom() < detailZoom || !instance.getLayer('parcel-fill')) return;
        const [feature] = instance.queryRenderedFeatures(event.point, { layers: ['parcel-fill'] });
        const id: unknown = feature?.properties.parcel_id;
        onSelect(typeof id === 'string' ? id : null);
      });
      instance.on('mouseenter', 'parcel-fill', () => { instance.getCanvas().style.cursor = 'pointer'; });
      instance.on('mouseleave', 'parcel-fill', () => { instance.getCanvas().style.cursor = ''; });
    });

    return () => {
      abort.abort();
      map?.remove();
      if (mapRef.current === map) mapRef.current = null;
    };
  }, [snapshot, mapRef, onSelect, onParcelZoom]);

  useEffect(() => {
    const map = mapRef.current;
    if (!map || !selectedId || !map.getSource(source)) return;
    const feature = { source, sourceLayer: parcels, id: selectedId };
    map.setFeatureState(feature, { selected: true });
    return () => {
      if (map.getSource(source)) map.removeFeatureState(feature, 'selected');
    };
  }, [selectedId, mapRef]);

  return (
    <section className="map-panel" aria-label="Mapa parcel" aria-busy={loading}>
      <div className="map-canvas" ref={containerRef} />
      {failed && <p className="map-message" role="alert">Mapu nelze zobrazit. Zkontrolujte podporu WebGL v prohlížeči.</p>}
    </section>
  );
}
