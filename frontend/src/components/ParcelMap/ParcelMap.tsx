import { useEffect, useRef, useState, type RefObject } from 'react';
import { AttributionControl, Map, NavigationControl, setWorkerUrl } from 'maplibre-gl';
import workerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?worker&url';
import type { Snapshot } from '../../api/parcelApi';
import { cadastralSourceId, loadParcelMapStyle, parcelFillLayerId, parcelMinZoom, parcelSourceLayer } from './parcelMapStyle';

setWorkerUrl(workerUrl);

export function fitOverview(map: Map, snapshot: Snapshot, duration = 0) {
  map.fitBounds(snapshot.bounds, { padding: 48, maxZoom: 13, duration });
}

type Props = {
  snapshot: Snapshot;
  mapRef: RefObject<Map | null>;
  selectedParcelId: string | null;
  onSelectParcel: (parcelId: string | null) => void;
  onParcelZoom: (visible: boolean) => void;
};

export function ParcelMap({ snapshot, mapRef, selectedParcelId, onSelectParcel, onParcelZoom }: Props) {
  const containerRef = useRef<HTMLDivElement>(null);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    const abort = new AbortController();
    let map: Map | undefined;

    void loadParcelMapStyle(snapshot, abort.signal).then((style) => {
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

      const updateZoom = () => onParcelZoom(instance.getZoom() >= parcelMinZoom);
      instance.on('zoom', updateZoom);
      updateZoom();
      instance.on('movestart', () => setLoading(true));
      instance.on('idle', () => setLoading(false));
      instance.on('click', (event) => {
        if (instance.getZoom() < parcelMinZoom || !instance.getLayer(parcelFillLayerId)) return;
        const [feature] = instance.queryRenderedFeatures(event.point, { layers: [parcelFillLayerId] });
        const parcelId: unknown = feature?.properties.parcel_id;
        onSelectParcel(typeof parcelId === 'string' ? parcelId : null);
      });
      instance.on('mouseenter', parcelFillLayerId, () => { instance.getCanvas().style.cursor = 'pointer'; });
      instance.on('mouseleave', parcelFillLayerId, () => { instance.getCanvas().style.cursor = ''; });
    });

    return () => {
      abort.abort();
      map?.remove();
      if (mapRef.current === map) mapRef.current = null;
    };
  }, [snapshot, mapRef, onSelectParcel, onParcelZoom]);

  useEffect(() => {
    const map = mapRef.current;
    if (!map || !selectedParcelId || !map.getSource(cadastralSourceId)) return;
    const feature = { source: cadastralSourceId, sourceLayer: parcelSourceLayer, id: selectedParcelId };
    map.setFeatureState(feature, { selected: true });
    return () => {
      if (map.getSource(cadastralSourceId)) map.removeFeatureState(feature, 'selected');
    };
  }, [selectedParcelId, mapRef]);

  return (
    <section className="map-panel" aria-label="Mapa parcel" aria-busy={loading}>
      <div className="map-canvas" ref={containerRef} />
      {failed && <p className="map-message" role="alert">Mapu nelze zobrazit. Zkontrolujte podporu WebGL v prohlížeči.</p>}
    </section>
  );
}
