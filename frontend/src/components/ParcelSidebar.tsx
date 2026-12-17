import { CloseButton } from '@mantine/core';
import type { ReactNode } from 'react';
import type { Snapshot } from '../api/parcelApi';

const numberFormatter = new Intl.NumberFormat('cs-CZ');

type Props = {
  areas: Snapshot['areas'];
  children: ReactNode;
  onCloseDetails?: () => void;
};

export function ParcelSidebar({ areas, children, onCloseDetails }: Props) {
  const parcelCount = areas.reduce((total, area) => total + area.parcel_count, 0);

  return (
    <aside className="sidebar">
      <section className="sidebar-section" aria-labelledby="parcel-heading">
        <div className="section-heading">
          <h2 id="parcel-heading">Detail parcely</h2>
          {onCloseDetails && <CloseButton onClick={onCloseDetails} aria-label="Zavřít detail parcely" />}
        </div>
        {children}
      </section>
      <section className="sidebar-section coverage" aria-labelledby="coverage-heading">
        <div className="section-heading">
          <h2 id="coverage-heading">Pokrytí</h2>
          <span className="coverage-total">{numberFormatter.format(parcelCount)} parcel</span>
        </div>
        <ul>
          {areas.map((area) => (
            <li key={area.code}><span>{area.name}</span><span>{numberFormatter.format(area.parcel_count)}</span></li>
          ))}
        </ul>
      </section>
    </aside>
  );
}
