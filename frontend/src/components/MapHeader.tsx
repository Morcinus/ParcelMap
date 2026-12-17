import { Button } from '@mantine/core';

type Props = {
  onShowOverview?: () => void;
};

export function MapHeader({ onShowOverview }: Props) {
  return (
    <header className="app-header">
      <div className="brand">
        <span className="brand-symbol" aria-hidden="true"><i /><i /><i /></span>
        <div>
          <h1>ParcelMap</h1>
          <p>Katastrální mapa · okres Jičín</p>
        </div>
      </div>
      {onShowOverview && (
        <Button variant="default" size="compact-sm" onClick={onShowOverview}>
          Přehled území
        </Button>
      )}
    </header>
  );
}
