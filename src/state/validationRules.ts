import { participantSource } from "./participantRules.ts";
import { validCpf, validEmail, validPhone } from "./identityRules.ts";
import type { Draft, Participant, Race } from "../types/domain";
import {
  personReady,
  responsibleReady,
  requiredDocuments,
  fieldsReady,
  additionalPickupIssue,
} from "./requestRules.ts";
import { conditionVersion } from "./conditionRules.ts";
import { isAvailable } from "./selectionRules.ts";
import { raceOptions } from "./catalogRules.ts";
export type FlowIssue = {
  target: string;
  message: string;
  participantId?: string;
};
export function controlId(
  field: string,
  participantId?: string,
  raceId?: string,
  detail?: string,
) {
  return [field, participantId, raceId, detail].filter(Boolean).join("--");
}
export function missingDocuments(p: Participant, catalog: Race[]) {
  const personal = new Set<string>();
  let count = 0;
  for (const item of p.items) {
    const race = catalog.find((r) => r.id === item.raceId);
    if (!race) continue;
    for (const doc of requiredDocuments(item, race)) {
      if (doc.scope === "personal") {
        if (!p.documents[doc.id] && !item.documents[doc.id])
          personal.add(doc.id);
      } else if (!item.documents[doc.id]) count++;
    }
  }
  return count + personal.size;
}
export function firstIssue(
  stage: string,
  draft: Draft,
  catalog: Race[],
): FlowIssue | null {
  const issue = (
    field: string,
    message: string,
    p?: Participant,
    raceId?: string,
    detail?: string,
  ): FlowIssue => ({
    target: controlId(field, p?.id, raceId, detail),
    message,
    participantId: p?.id,
  });
  if (
    stage === "responsavel" &&
    (!draft.responsible.name.trim() ||
      draft.responsible.name.trim().length < 3 ||
      draft.responsible.name.length > 80)
  )
    return issue(
      "responsible-name",
      "Informe o nome da pessoa responsável (3 a 80 caracteres).",
    );
  if (stage === "responsavel" && !responsibleReady(draft.responsible)) {
    const emailInvalid = !validEmail(draft.responsible.email);
    return issue(
      emailInvalid ? "responsible-email" : "responsible-phone",
      emailInvalid ? "Informe um e-mail válido." : "Informe telefone com DDD.",
    );
  }
  if (stage === "participantes")
    for (const [index, p] of draft.participants.entries()) {
      if (!participantSource(p))
        return issue(
          "participant-source",
          "Selecione um cadastro para continuar.",
          p,
        );
      if (!personReady(p.person)) {
        const nameInvalid =
          p.person.name.trim().length < 3 || p.person.name.length > 80;
        const field = nameInvalid
          ? "name"
          : !validCpf(p.person.cpf)
            ? "cpf"
            : !validPhone(p.person.phone)
              ? "phone"
              : !validEmail(p.person.email)
                ? "email"
                : "birthDate";
        return issue(
          field,
          field === "birthDate"
            ? `Informe uma data de nascimento válida no formato DD/MM/AAAA para o participante ${index + 1}.`
            : `Confira ${nameInvalid ? "o nome" : "os dados pessoais"} do participante ${index + 1}.`,
          p,
        );
      }
      if (
        draft.participants.some(
          (other) =>
            other.id !== p.id &&
            other.person.cpf.replace(/\D/g, "") ===
              p.person.cpf.replace(/\D/g, ""),
        )
      )
        return issue(
          "cpf",
          "Este participante já possui uma solicitação para esta corrida.",
          p,
        );
      if (!p.items.length)
        return issue(
          "races",
          `Escolha ao menos uma corrida para o participante ${index + 1}.`,
          p,
        );
      for (const item of p.items) {
        const race = catalog.find((r) => r.id === item.raceId);
        if (
          !race ||
          !draft.selectedRaceIds.includes(item.raceId) ||
          !isAvailable(race)
        )
          return issue(
            "races",
            `Remova a corrida indisponível do participante ${index + 1}.`,
            p,
          );
        const mode = race.modalities.find((m) => m.id === item.modality);
        const options = raceOptions(race, item.modality);
        if (!mode)
          return issue(
            "modality",
            `Selecione a modalidade para ${race.name}.`,
            p,
            race.id,
          );
        if (
          item.modality === "appai" &&
          ((item.kit === "numero" && mode.numberEnabled === false) ||
            (item.kit === "camiseta" && mode.shirtEnabled === false))
        )
          return issue(
            "modality",
            `Escolha uma opção APPAI disponível para ${race.name}.`,
            p,
            race.id,
          );
        if (!options.distances.includes(item.distance))
          return issue(
            "distance",
            `Selecione a distância para ${race.name}.`,
            p,
            race.id,
          );
        if (
          item.modality === "oficial" &&
          options.kitTypes.length &&
          !options.kitTypes.includes(item.kitType)
        )
          return issue(
            "kitType",
            `Selecione o tipo de kit para ${race.name}.`,
            p,
            race.id,
          );
        if (
          (mode.requireShirtSize ||
            (item.modality === "appai" && item.kit === "camiseta")) &&
          !mode.sizes.includes(item.size)
        )
          return issue(
            "size",
            `Selecione o tamanho da camiseta para ${race.name}.`,
            p,
            race.id,
          );
        if (
          options.pickupLocations.length &&
          !options.pickupLocations.includes(item.pickup)
        )
          return issue(
            "pickup",
            `Selecione o local de retirada para ${race.name}.`,
            p,
            race.id,
          );
        if (!fieldsReady(item, race))
          return issue(
            item.modality === "appai" ? "membership" : "registration",
            `Informe ${item.modality === "appai" ? "a matrícula APPAI" : "o número da inscrição"} para ${race.name}.`,
            p,
            race.id,
          );
        const additionalIssue = additionalPickupIssue(item);
        if (additionalIssue)
          return issue(
            additionalIssue,
            additionalIssue === "additionalPickup"
              ? "Informe se há itens adicionais para retirada."
              : "Descreva os itens adicionais para retirada em até 500 caracteres.",
            p,
            race.id,
          );
      }
    }
  if (stage === "documentos")
    for (const p of draft.participants)
      for (const item of p.items) {
        const race = catalog.find((r) => r.id === item.raceId);
        if (!race) continue;
        for (const doc of requiredDocuments(item, race)) {
          if (
            !item.documents[doc.id] &&
            !(doc.scope === "personal" && p.documents[doc.id])
          )
            return issue(
              "document",
              `Adicione ${doc.label.toLowerCase()} ${doc.scope === "race" ? `para ${race.name}` : `de ${p.person.name}`}.`,
              p,
              race.id,
              doc.id,
            );
        }
      }
  if (stage === "condicoes")
    for (const race of catalog.filter((r) =>
      draft.selectedRaceIds.includes(r.id),
    ))
      for (const condition of race.conditions)
        if (
          !(draft.acceptedConditions[race.id] || []).includes(
            conditionVersion(condition),
          )
        )
          return issue(
            "condition",
            `Leia e aceite as condições de ${race.name}.`,
            undefined,
            race.id,
            condition.id,
          );
  return null;
}
