import { Alert, Button, Loader } from '@mantine/core';
import type { Parcel } from '../api/parcelApi';

const numberFormatter = new Intl.NumberFormat('cs-CZ');

export type ParcelDetailsState =
  | { kind: 'empty' }
  | { kind: 'loading' }
  | { kind: 'failed' }
  | { kind: 'parcel'; parcel: Parcel };

type Props = {
  details: ParcelDetailsState;
  isParcelZoom: boolean;
  onRetry: () => void;
};

export function ParcelDetails({ details, isParcelZoom, onRetry }: Props) {
  switch (details.kind) {
    case 'empty':
      return (
        <div className="empty-detail">
          <strong>Vyberte parcelu</strong>
          <p>{isParcelZoom ? 'Klikněte na parcelu v mapě.' : 'Přibližte mapu pro výběr parcely.'}</p>
        </div>
      );
    case 'loading':
      return <div className="loading-inline" role="status"><Loader size="xs" /> Načítám údaje o parcele…</div>;
    case 'failed':
      return (
        <Alert color="red" title="Údaje se nepodařilo načíst">
          <Button size="xs" variant="subtle" color="red" onClick={onRetry}>Zkusit znovu</Button>
        </Alert>
      );
    case 'parcel': {
      const { parcel } = details;
      return (
        <dl className="parcel-details" aria-label="Údaje o parcele">
          <div className="parcel-number">
            <dt>Parcelní číslo</dt>
            <dd>{parcel.parcel_number}</dd>
          </div>
          <div>
            <dt>Katastrální území</dt>
            <dd>{parcel.cadastral_area_name} <small>{parcel.cadastral_area_code}</small></dd>
          </div>
          <div>
            <dt>Výměra</dt>
            <dd>{parcel.area_m2 === null ? 'Neuvedena' : `${numberFormatter.format(parcel.area_m2)} m²`}</dd>
          </div>
        </dl>
      );
    }
  }
}
