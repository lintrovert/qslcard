// What a shipping record mails (backend/lib/shipment-records.php): a QSO card, an Eyeball card (no QSO) or an item.
// Visitors ask for the first two; items are added by the owner only and never count as received cards.
export type Kind = 'qso' | 'eyeball' | 'item'
export const kindNames: Record<Kind, string> = { qso: 'QSO 卡', eyeball: 'Eyeball 卡', item: '物品' }
export const kindTags: Record<Kind, string> = { qso: '', eyeball: 'EB', item: 'ITEM' }
export const kindOf = (record: { kind?: string | null; card_kind?: string | null; plan?: { origin?: string } | null } | null | undefined): Kind => {
  const kind = record?.kind || record?.card_kind
  return kind === 'eyeball' || kind === 'item' || kind === 'qso' ? kind : record?.plan?.origin === 'eyeball' ? 'eyeball' : 'qso'
}
