import { initialDraft } from "./draft.ts";
import type { Draft, Modality, Race, RaceSelection } from "../types/domain";
import { raceOptions } from "./catalogRules.ts";
export function isAvailable(race: Race, now = Date.now()) {
  return (
    race.status === "open" &&
    (!race.opensAt || Date.parse(race.opensAt) <= now) &&
    (!race.closesAt || Date.parse(race.closesAt) > now)
  );
}
export function availabilityLabel(race: Race, now = Date.now()) {
  return isAvailable(race, now)
    ? "Solicitações abertas"
    : race.status === "unavailable" ||
        (race.opensAt && Date.parse(race.opensAt) > now)
      ? "Indisponível"
      : "Solicitações encerradas";
}
const localRaceDay = new Intl.DateTimeFormat("sv-SE", {
  timeZone: "America/Sao_Paulo",
  year: "numeric",
  month: "2-digit",
  day: "2-digit",
});

export function isPubliclyListed(
  race: Pick<Race, "raceDate">,
  now = new Date(),
) {
  return !race.raceDate || race.raceDate >= localRaceDay.format(now);
}

export function makeSelection(race: Race, preferred?: Modality): RaceSelection {
  const mode =
    race.modalities.find((m) => m.id === preferred) || race.modalities[0];
  const options = raceOptions(race, mode.id);
  return {
    raceId: race.id,
    modality:
      race.modalities.find((m) => m.id === preferred)?.id ||
      race.modalities[0].id,
    distance: "",
    kitType: "",
    kit: mode.shirtEnabled === false ? "numero" : "camiseta",
    size: "",
    membership: "",
    registration: "",
    pickup:
      options.pickupLocations.length === 1 ? options.pickupLocations[0] : "",
    documents: {},
  };
}
export function toggleSelection(
  draft: Draft,
  race: Race,
  modality?: Modality,
): Draft {
  if (draft.order) return draft;
  if (draft.selectedRaceIds.includes(race.id)) {
    const raceModalities = { ...draft.raceModalities };
    delete raceModalities[race.id];
    return {
      ...draft,
      raceModalities,
      acceptedConditions: Object.fromEntries(
        Object.entries(draft.acceptedConditions).filter(
          ([id]) => id !== race.id,
        ),
      ),
      selectedRaceIds: draft.selectedRaceIds.filter((id) => id !== race.id),
      participants: draft.participants.map((p) => ({
        ...p,
        items: p.items.filter((i) => i.raceId !== race.id),
      })),
    };
  }
  if (
    !isAvailable(race) ||
    (modality && !race.modalities.some((mode) => mode.id === modality))
  )
    return draft;
  const selected =
    modality ??
    (race.modalities.length === 1 ? race.modalities[0].id : undefined);
  return {
    ...draft,
    selectedRaceIds: [...draft.selectedRaceIds, race.id],
    raceModalities: selected
      ? { ...draft.raceModalities, [race.id]: selected }
      : draft.raceModalities,
  };
}
export function changeSelection(
  item: RaceSelection,
  patch: Partial<RaceSelection>,
  race: Race,
): RaceSelection {
  if (patch.modality && patch.modality !== item.modality)
    return {
      ...makeSelection(race, patch.modality),
      distance: raceOptions(race, patch.modality).distances.includes(
        item.distance,
      )
        ? item.distance
        : "",
      pickup: raceOptions(race, patch.modality).pickupLocations.includes(
        item.pickup,
      )
        ? item.pickup
        : "",
    };
  return { ...item, ...patch };
}

export function selectForNewOrder(
  draft: Draft,
  race: Race,
  modality?: Modality,
): Draft {
  if (draft.order) {
    const fresh = initialDraft();
    const next = toggleSelection(fresh, race, modality);
    return next === fresh ? draft : next;
  }
  return toggleSelection(draft, race, modality);
}

// Entry shortcuts affect future assignments only. A completed order starts clean.
export function preferModality(draft: Draft, modality: Modality): Draft {
  return {
    ...(draft.order ? initialDraft() : draft),
    preferredModality: modality,
  };
}
