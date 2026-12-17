import { Alert, Button, Drawer, Loader } from '@mantine/core';
import { useMediaQuery } from '@mantine/hooks';
import type { Map } from 'maplibre-gl';
import { useCallback, useEffect, useRef, useState } from 'react';
import { fetchJson, snapshotPath, type Parcel, type Snapshot } from './api/parcelApi';
import { MapHeader } from './components/MapHeader';
import { ParcelDetails, type ParcelDetailsState } from './components/ParcelDetails';
import { fitOverview, ParcelMap } from './components/ParcelMap/ParcelMap';
import { ParcelSidebar } from './components/ParcelSidebar';

export function App() {
  const [snapshot, setSnapshot] = useState<Snapshot | null>(null);
  const [snapshotError, setSnapshotError] = useState<number | null>(null);
  const [selectedParcelId, setSelectedParcelId] = useState<string | null>(null);
  const [details, setDetails] = useState<ParcelDetailsState>({ kind: 'empty' });
  const [isParcelZoom, setIsParcelZoom] = useState(false);
  const compact = useMediaQuery('(max-width: 720px)');
  const detailRequest = useRef<AbortController | null>(null);
  const mapRef = useRef<Map | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    void fetchJson<Snapshot>('/api/snapshot', controller.signal).then(setSnapshot).catch((error: unknown) => {
      if (!controller.signal.aborted) {
        setSnapshotError(error instanceof Error && error.message === '503' ? 503 : 500);
      }
    });
    return () => {
      controller.abort();
      detailRequest.current?.abort();
    };
  }, []);

  const selectParcel = useCallback((parcelId: string | null) => {
    detailRequest.current?.abort();
    setSelectedParcelId(parcelId);
    if (!parcelId || !snapshot) {
      setDetails({ kind: 'empty' });
      return;
    }

    const controller = new AbortController();
    detailRequest.current = controller;
    setDetails({ kind: 'loading' });
    void fetchJson<Parcel>(`${snapshotPath(snapshot)}/parcels/${encodeURIComponent(parcelId)}`, controller.signal)
      .then((parcel) => {
        if (!controller.signal.aborted) setDetails({ kind: 'parcel', parcel });
      })
      .catch(() => {
        if (!controller.signal.aborted) setDetails({ kind: 'failed' });
      });
  }, [snapshot]);

  function showOverview() {
    if (mapRef.current && snapshot) fitOverview(mapRef.current, snapshot, 300);
  }

  function closeDetails() {
    selectParcel(null);
  }

  const parcelDetails = (
    <ParcelDetails details={details} isParcelZoom={isParcelZoom} onRetry={() => selectParcel(selectedParcelId)} />
  );

  return (
    <div className="app">
      <MapHeader onShowOverview={snapshot ? showOverview : undefined} />
      <main className="workspace">
        {snapshot ? (
          <>
            <ParcelMap
              snapshot={snapshot}
              mapRef={mapRef}
              selectedParcelId={selectedParcelId}
              onSelectParcel={selectParcel}
              onParcelZoom={setIsParcelZoom}
            />
            {compact ? (
              <>
                {!isParcelZoom && <p className="mobile-hint">Přibližte mapu pro výběr parcely.</p>}
                <Drawer
                  opened={selectedParcelId !== null}
                  onClose={closeDetails}
                  position="bottom"
                  size="auto"
                  title="Detail parcely"
                  closeButtonProps={{ 'aria-label': 'Zavřít detail parcely' }}
                >
                  {parcelDetails}
                </Drawer>
              </>
            ) : (
              <ParcelSidebar areas={snapshot.areas} onCloseDetails={selectedParcelId ? closeDetails : undefined}>
                {parcelDetails}
              </ParcelSidebar>
            )}
          </>
        ) : (
          <div className="startup">
            {snapshotError ? (
              <Alert role="alert" color="yellow" title={snapshotError === 503 ? 'Data parcel zatím nejsou připravena' : 'Data mapy se nepodařilo načíst'}>
                {snapshotError === 503 && <code>docker compose run --build --rm importer</code>}
                <Button variant="light" onClick={() => window.location.reload()}>Načíst znovu</Button>
              </Alert>
            ) : (
              <div className="loading-inline" role="status"><Loader size="xs" /> Načítám mapu…</div>
            )}
          </div>
        )}
      </main>
    </div>
  );
}
