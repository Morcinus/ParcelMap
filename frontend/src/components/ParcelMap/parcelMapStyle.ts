import type { LayerSpecification, StyleSpecification } from 'maplibre-gl';
import { snapshotPath, type Snapshot } from '../../api/parcelApi';

export const cadastralSourceId = 'cadastral-data';
export const parcelSourceLayer = 'parcels';
export const parcelFillLayerId = 'parcel-fill';
export const parcelMinZoom = 14;

const basemapUrl = 'https://tiles.openfreemap.org/styles/positron';

const cadastralLayers: LayerSpecification[] = [
  {
    id: 'coverage-fill', type: 'fill', source: cadastralSourceId, 'source-layer': 'coverage', maxzoom: parcelMinZoom,
    paint: { 'fill-color': '#65aa89', 'fill-opacity': 0.19 },
  },
  {
    id: 'coverage-outline', type: 'line', source: cadastralSourceId, 'source-layer': 'coverage', maxzoom: parcelMinZoom,
    paint: { 'line-color': '#226c50', 'line-width': 1.7 },
  },
  {
    id: parcelFillLayerId, type: 'fill', source: cadastralSourceId, 'source-layer': parcelSourceLayer, minzoom: parcelMinZoom,
    paint: {
      'fill-color': ['case', ['boolean', ['feature-state', 'selected'], false], '#f4c664', '#4b9471'],
      'fill-opacity': ['case', ['boolean', ['feature-state', 'selected'], false], 0.72, 0.13],
    },
  },
  {
    id: 'parcel-outline', type: 'line', source: cadastralSourceId, 'source-layer': parcelSourceLayer, minzoom: parcelMinZoom,
    paint: {
      'line-color': ['case', ['boolean', ['feature-state', 'selected'], false], '#815516', '#38745c'],
      'line-width': ['case', ['boolean', ['feature-state', 'selected'], false], 2.5, 0.65],
    },
  },
];

export async function loadParcelMapStyle(snapshot: Snapshot, signal: AbortSignal): Promise<StyleSpecification> {
  let style: StyleSpecification = {
    version: 8,
    sources: {},
    layers: [{ id: 'background', type: 'background', paint: { 'background-color': '#e8eee6' } }],
  };
  try {
    const response = await fetch(basemapUrl, { signal: AbortSignal.any([signal, AbortSignal.timeout(2200)]) });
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
      [cadastralSourceId]: {
        type: 'vector',
        tiles: [`${window.location.origin}${snapshotPath(snapshot)}/tiles/{z}/{x}/{y}.pbf`],
        bounds: snapshot.bounds,
        minzoom: 9,
        maxzoom: 18,
        promoteId: { [parcelSourceLayer]: 'parcel_id' },
        attribution: '<a href="https://cuzk.gov.cz/" target="_blank" rel="noopener noreferrer">ČÚZK</a>',
      },
    },
    layers: [...style.layers, ...cadastralLayers],
  };
}
