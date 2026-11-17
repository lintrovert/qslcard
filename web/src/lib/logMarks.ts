// Custom mark columns of the QSO log page (WavelogPage `marks` / `loadMarks` props).
// One cell: ✓ (true), × (false), ! ('note': worth a look), — (null: unknown); `title` explains it in the tooltip.
export interface MarkCell { value: boolean | 'note' | null; title: string }
// cached: true asks for what this site stored last (instant); false reads the live state (and refreshes that store)
export type LoadMarks = (ids: number[], cached: boolean) => Promise<Record<string, Record<string, MarkCell>>>
