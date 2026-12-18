import type { Race, RaceSelection } from "../types/domain";
export type PaymentMethod = "pix" | "card";

export function itemBasePrice(
  item: RaceSelection,
  race: Race,
  method: PaymentMethod = "pix",
): number | null {
  const mode = race.modalities.find((entry) => entry.id === item.modality);
  if (!mode) return null;
  const prices = method === "card" ? race.cardPrices : race.prices;
  if (!prices) return method === "pix" ? race.priceCents : null;
  if (item.modality === "oficial") return prices.official;
  return item.kit === "camiseta"
    ? mode.shirtEnabled
      ? prices.shirt
      : null
    : mode.numberEnabled
      ? prices.number
      : null;
}
export function kitAdditional(item: RaceSelection, race: Race) {
  return item.modality === "oficial"
    ? (race.modalities.find((mode) => mode.id === "oficial")?.kitAdditions?.[
        item.kitType
      ] ?? 0)
    : 0;
}
export function itemPrice(
  item: RaceSelection,
  race: Race,
  method: PaymentMethod = "pix",
): number | null {
  const base = itemBasePrice(item, race, method);
  if (base === null) return null;
  const pixAdditional = kitAdditional(item, race);
  if (method === "pix") return base + pixAdditional;
  const cardAdditional =
    item.modality === "oficial"
      ? race.modalities.find((mode) => mode.id === "oficial")
          ?.cardKitAdditions?.[item.kitType]
      : 0;
  return cardAdditional == null && pixAdditional > 0
    ? null
    : base + (cardAdditional ?? 0);
}
export function totalPrice(
  items: RaceSelection[],
  catalog: Race[],
  method: PaymentMethod = "pix",
) {
  let known = 0,
    pending = 0;
  for (const item of items) {
    const race = catalog.find((r) => r.id === item.raceId);
    const amount = race ? itemPrice(item, race, method) : null;
    if (amount === null) pending++;
    else known += amount;
  }
  return { known, pending };
}
export function money(cents: number) {
  return new Intl.NumberFormat("pt-BR", {
    style: "currency",
    currency: "BRL",
  }).format(cents / 100);
}
export function modalityLabel(item: RaceSelection) {
  return item.modality === "oficial"
    ? "Kit Oficial"
    : item.kit === "numero"
      ? "APPAI · Somente número de peito"
      : `APPAI · Camiseta ${item.size || "a escolher"} com número de peito`;
}

export function selectionEstimate(races: Race[]) {
  return races.reduce(
    (total, race) => ({
      known: total.known + (race.priceCents ?? 0),
      pending: total.pending + (race.priceCents === null ? 1 : 0),
    }),
    { known: 0, pending: 0 },
  );
}
