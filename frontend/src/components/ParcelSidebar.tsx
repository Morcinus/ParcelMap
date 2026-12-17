import { CloseButton } from '@mantine/core';
import type { ReactNode } from 'react';

type Props = {
  children: ReactNode;
  onCloseDetails: () => void;
};

export function ParcelSidebar({ children, onCloseDetails }: Props) {
  return (
    <aside className="sidebar" aria-labelledby="parcel-heading">
      <div className="section-heading">
        <h2 id="parcel-heading">Detail parcely</h2>
        <CloseButton onClick={onCloseDetails} aria-label="Zavřít detail parcely" />
      </div>
      {children}
    </aside>
  );
}
