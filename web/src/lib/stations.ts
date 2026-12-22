// This account's stations (backend stations.php): each QSO belongs to one; the default one stands for the site.
export interface Station { id: number; callsign: string; name: string; gridsquare: string; dxcc: number | null; cq_zone: number | null; itu_zone: number | null; requests: boolean; active: boolean; is_default: boolean }
/** "BA1TEST · Home" (call sign, then the name when it differs). */
export const stationLabel = (s: Pick<Station, 'callsign' | 'name'>) => (s.name && s.name !== s.callsign ? `${s.callsign} · ${s.name}` : s.callsign)
