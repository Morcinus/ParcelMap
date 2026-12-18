export type Snapshot = {
  snapshot_id: string;
  bounds: [number, number, number, number];
  areas: {
    code: string;
    name: string;
    parcel_count: number;
  }[];
};

export type Parcel = {
  parcel_id: string;
  parcel_number: string;
  cadastral_area_code: string;
  cadastral_area_name: string;
  area_m2: number | null;
  land_type?: string | null;
  land_use?: string | null;
};

export function snapshotPath(snapshot: Snapshot) {
  return `/api/snapshots/${encodeURIComponent(snapshot.snapshot_id)}`;
}

export async function fetchJson<T>(path: string, signal: AbortSignal): Promise<T> {
  const response = await fetch(path, { signal });
  if (!response.ok) {
    throw new Error(String(response.status));
  }
  return response.json() as Promise<T>;
}
