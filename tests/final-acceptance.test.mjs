import { itemPrice, totalPrice } from "../src/state/pricing.ts";
import { makeSelection } from "../src/state/selectionRules.ts";
import { events } from "./fixtures/events.ts";
import assert from "node:assert/strict";
import { test } from "node:test";
import { makeParticipant } from "../src/state/draft.ts";
import { participantSource } from "../src/state/participantRules.ts";
import { validBirthDate } from "../src/state/identityRules.ts";
import {
  formatIdentity,
  normalizeIdentity,
} from "../src/state/identityMasks.ts";

test("datas de nascimento brasileiras preservam o dia e validam calendário, futuro e datas antigas", () => {
  assert.equal(normalizeIdentity("birthDate", "29/02/2024"), "2024-02-29");
  assert.equal(formatIdentity("birthDate", "2024-02-29"), "29/02/2024");
  for (const date of [
    "",
    "2023-02-29",
    "2024-04-31",
    "9999-01-01",
    "0000-01-01",
  ])
    assert.equal(validBirthDate(date), false, date);
  assert.equal(validBirthDate("2024-02-29"), true);
  assert.equal(validBirthDate("1899-12-31"), true);
});

test("a origem da seleção permanece estável e rascunhos antigos recuperam a opção adequada", () => {
  const empty = makeParticipant(1);
  assert.equal(participantSource(empty), "");
  assert.equal(
    participantSource({ ...empty, source: "new", directoryId: 9 }),
    "new",
  );
  assert.equal(
    participantSource({ ...empty, source: "self", directoryId: 9 }),
    "self",
  );
  assert.equal(participantSource({ ...empty, directoryId: 9 }), "saved");
  assert.equal(participantSource({ ...empty, source: "saved" }), "new");
  assert.equal(
    participantSource({
      ...empty,
      person: { ...empty.person, name: "DEMONSTRAÇÃO" },
    }),
    "new",
  );
});

test("totais Pix e cartão usam a modalidade e os adicionais de cada item", () => {
  const base = events.find((entry) =>
    entry.modalities.some((mode) => mode.id === "oficial"),
  );
  const race = {
    ...base,
    prices: { official: 10000, shirt: 6000, number: 4500 },
    cardPrices: { official: 11500, shirt: 7000, number: null },
    modalities: base.modalities.map((mode) =>
      mode.id === "oficial"
        ? {
            ...mode,
            kitAdditions: { DEMO: 1000 },
            cardKitAdditions: { DEMO: 1300 },
          }
        : mode,
    ),
  };
  const official = { ...makeSelection(race, "oficial"), kitType: "DEMO" };
  assert.equal(itemPrice(official, race), 11000);
  assert.equal(itemPrice(official, race, "card"), 12800);
  const pixOnly = { ...race, id: "pix-only", cardPrices: undefined };
  const combined = totalPrice(
    [official, { ...official, raceId: pixOnly.id }],
    [race, pixOnly],
    "card",
  );
  assert.deepEqual(combined, { known: 12800, pending: 1 });
});
