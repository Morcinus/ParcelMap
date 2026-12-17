import { Alert, Button, CloseButton, Drawer, Loader } from '@mantine/core';
import { useMediaQuery } from '@mantine/hooks';
import type { Map } from 'maplibre-gl';
import { useCallback, useEffect, useRef, useState } from 'react';
import { fetchJson, snapshotPath, type Parcel, type Snapshot } from './api';
import { fitOverview, ParcelMap } from './ParcelMap';

const number = new Intl.NumberFormat('cs-CZ');

type Details =
  | { kind: 'empty' }
  | { kind: 'loading' }
  | { kind: 'failed' }
  | { kind: 'parcel'; parcel: Parcel };

function ParcelDetails({ details, parcelZoom, retry }: {
  details: Details;
  parcelZoom: boolean;
  retry: () => void;
}) {
  switch (details.kind) {
    case 'empty':
      return (
        <div className="empty-detail">
          <strong>Vyberte parcelu</strong>
          <p>{parcelZoom ? 'Klikněte na parcelu v mapě.' : 'Přibližte mapu pro výběr parcely.'}</p>
        </div>
      );
    case 'loading':
      return <div className="loading-inline" role="status"><Loader size="xs" /> Načítám údaje o parcele…</div>;
    case 'failed':
      return (
        <Alert color="red" title="Údaje se nepodařilo načíst">
          <Button size="xs" variant="subtle" color="red" onClick={retry}>Zkusit znovu</Button>
        </Alert>
      );
    case 'parcel':
      return (
        <dl className="parcel-details" aria-label="Údaje o parcele">
          <div className="parcel-number">
            <dt>Parcelní číslo</dt>
            <dd>{details.parcel.parcel_number}</dd>
          </div>
          <div>
            <dt>Katastrální území</dt>
            <dd>{details.parcel.cadastral_area_name} <small>{details.parcel.cadastral_area_code}</small></dd>
          </div>
          <div>
            <dt>Výměra</dt>
            <dd>{details.parcel.area_m2 === null ? 'Neuvedena' : `${number.format(details.parcel.area_m2)} m²`}</dd>
          </div>
        </dl>
      );
  }
}

export function App() {
  const [snapshot, setSnapshot] = useState<Snapshot | null>(null);
  const [snapshotError, setSnapshotError] = useState<number | null>(null);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [details, setDetails] = useState<Details>({ kind: 'empty' });
  const [parcelZoom, setParcelZoom] = useState(false);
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

  const select = useCallback((id: string | null) => {
    detailRequest.current?.abort();
    setSelectedId(id);
    if (!id || !snapshot) {
      setDetails({ kind: 'empty' });
      return;
    }

    const controller = new AbortController();
    detailRequest.current = controller;
    setDetails({ kind: 'loading' });
    void fetchJson<Parcel>(`${snapshotPath(snapshot)}/parcels/${encodeURIComponent(id)}`, controller.signal)
      .then((parcel) => {
        if (!controller.signal.aborted) setDetails({ kind: 'parcel', parcel });
      })
      .catch(() => {
        if (!controller.signal.aborted) setDetails({ kind: 'failed' });
      });
  }, [snapshot]);

  const parcelDetails = <ParcelDetails details={details} parcelZoom={parcelZoom} retry={() => select(selectedId)} />;

  return (
    <div className="app">
      <header className="app-header">
        <div className="brand">
          <span className="brand-symbol" aria-hidden="true"><i /><i /><i /></span>
          <div>
            <h1>ParcelMap</h1>
            <p>Katastrální mapa · okres Jičín</p>
          </div>
        </div>
        {snapshot && (
          <Button variant="default" size="compact-sm" onClick={() => {
            if (mapRef.current) fitOverview(mapRef.current, snapshot, 300);
          }}>
            Přehled území
          </Button>
        )}
      </header>
      <main className="workspace">
        {snapshot ? (
          <>
            <ParcelMap snapshot={snapshot} mapRef={mapRef} selectedId={selectedId} onSelect={select} onParcelZoom={setParcelZoom} />
            {compact ? (
              <>
                {!parcelZoom && <p className="mobile-hint">Přibližte mapu pro výběr parcely.</p>}
                <Drawer opened={selectedId !== null} onClose={() => select(null)} position="bottom" size="auto"
                  title="Detail parcely" closeButtonProps={{ 'aria-label': 'Zavřít detail parcely' }}>
                  {parcelDetails}
                </Drawer>
              </>
            ) : (
              <aside className="sidebar">
                <section className="sidebar-section" aria-labelledby="parcel-heading">
                  <div className="section-heading">
                    <h2 id="parcel-heading">Detail parcely</h2>
                    {selectedId && <CloseButton onClick={() => select(null)} aria-label="Zavřít detail parcely" />}
                  </div>
                  {parcelDetails}
                </section>
                <section className="sidebar-section coverage" aria-labelledby="coverage-heading">
                  <div className="section-heading">
                    <h2 id="coverage-heading">Pokrytí</h2>
                    <span className="coverage-total">{number.format(snapshot.areas.reduce((sum, area) => sum + area.parcel_count, 0))} parcel</span>
                  </div>
                  <ul>
                    {snapshot.areas.map((area) => (
                      <li key={area.code}><span>{area.name}</span><span>{number.format(area.parcel_count)}</span></li>
                    ))}
                  </ul>
                </section>
              </aside>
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
