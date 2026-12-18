import { useAccount } from "../../state/AccountContext";
import {
  formatIdentity,
  maskIdentityInput,
  maskedField,
} from "../../state/identityMasks";
import { controlId } from "../../state/validationRules";
import { FieldError, useFlowFeedback } from "./FlowFeedback";
import { useRequest } from "../../state/RequestContext";
import { makeParticipant } from "../../state/draft";
import { participantSource } from "../../state/participantRules";
import type {
  Participant,
  ParticipantSource,
  Person,
} from "../../types/domain";
export default function DataStep({
  participant,
}: {
  participant: Participant;
}) {
  const account = useAccount();
  const { setDraft, draft } = useRequest();
  const { field } = useFlowFeedback();
  const storedBirth =
    account.participants.find(
      (entry) => entry.person.cpf === participant.person.cpf,
    )?.person.birthDate ||
    (account.profile?.cpf === participant.person.cpf
      ? account.profile.birthDate
      : "");
  const edit = (key: keyof Person, value: string) =>
    setDraft((d) => ({
      ...d,
      participants: d.participants.map((p) => {
        if (p.id !== participant.id) return p;
        if (key !== "cpf" || value === p.person.cpf)
          return { ...p, person: { ...p.person, [key]: value } };
        const saved = account.participants.find(
          (entry) => entry.person.cpf === value,
        );
        return {
          ...p,
          directoryId: saved?.id,
          directoryVersion: saved?.version,
          documents: {},
          items: p.items.map((item) => ({ ...item, documents: {} })),
          existingDocumentIds: [],
          reuseAuthorized: false,
          person: {
            ...p.person,
            cpf: value,
            birthDate:
              saved?.person.birthDate ||
              (account.profile?.cpf === value ? account.profile.birthDate : ""),
          },
        };
      }),
    }));
  const source = participantSource(participant);
  const selected =
    source === "saved" ? String(participant.directoryId) : source;
  const selectionId = controlId("participant-source", participant.id);

  function select(value: string) {
    if (value === selected) return;
    const profile = account.profile;
    const saved =
      value === "self"
        ? account.participants.find(
            (entry) => entry.person.cpf === profile?.cpf,
          )
        : account.participants.find((entry) => String(entry.id) === value);
    const nextSource: ParticipantSource =
      value === "self"
        ? "self"
        : saved
          ? "saved"
          : value === "new"
            ? "new"
            : "";
    const person =
      nextSource === "self" && profile
        ? {
            name: profile.name,
            cpf: profile.cpf,
            birthDate: profile.birthDate || saved?.person.birthDate || "",
            phone: profile.phone,
            email: profile.email,
          }
        : (saved?.person ?? makeParticipant(1).person);
    setDraft((current) => ({
      ...current,
      participants: current.participants.map((p) => {
        if (p.id !== participant.id) return p;
        const sameIdentity =
          !!person.cpf &&
          person.cpf === p.person.cpf &&
          saved?.id === p.directoryId;
        return {
          ...p,
          source: nextSource,
          person,
          directoryId: saved?.id,
          directoryVersion: saved?.version,
          ...(sameIdentity
            ? {}
            : {
                documents: {},
                existingDocumentIds: [],
                reuseAuthorized: false,
                items: p.items.map((item) => ({ ...item, documents: {} })),
              }),
        };
      }),
    }));
  }

  return (
    <fieldset className="form-section">
      <legend>Dados pessoais</legend>
      <label>
        Participante
        <select
          {...field(selectionId)}
          value={selected}
          onChange={(event) => select(event.target.value)}
          required
        >
          <option value="" disabled>
            Selecione um cadastro
          </option>
          <option value="new">Cadastrar novo participante</option>
          <option value="self">Usar meus dados</option>
          {account.participants.map((entry) => (
            <option
              key={entry.id}
              value={entry.id}
              disabled={draft.participants.some(
                (other) =>
                  other.id !== participant.id && other.directoryId === entry.id,
              )}
            >
              {entry.person.name}
            </option>
          ))}
        </select>
        <FieldError id={selectionId} />
      </label>
      {source &&
        (
          [
            { key: "name", label: "Nome completo", type: "text" },
            { key: "cpf", label: "CPF", type: "text" },
            { key: "birthDate", label: "Data de nascimento", type: "text" },
            { key: "phone", label: "Telefone", type: "tel" },
            { key: "email", label: "E-mail", type: "email" },
          ] as const
        ).map((input) => {
          const id = controlId(input.key, participant.id);
          return (
            <label key={input.key}>
              {input.label}
              {input.key !== "email" ? " (obrigatório)" : " (opcional)"}
              <input
                {...field(id)}
                type={input.type}
                required={input.key !== "email"}
                readOnly={
                  (input.key === "cpf" &&
                    (source === "self" || source === "saved") &&
                    !!participant.person.cpf) ||
                  (input.key === "birthDate" &&
                    !!storedBirth &&
                    storedBirth === participant.person.birthDate)
                }
                maxLength={
                  input.key === "name"
                    ? 80
                    : input.key === "email"
                      ? 120
                      : undefined
                }
                inputMode={maskedField(input.key) ? "numeric" : undefined}
                placeholder={
                  input.key === "birthDate" ? "DD/MM/AAAA" : undefined
                }
                autoComplete={
                  {
                    name: "name",
                    cpf: "off",
                    birthDate: "bday",
                    phone: "tel-national",
                    email: "email",
                  }[input.key]
                }
                value={
                  maskedField(input.key)
                    ? formatIdentity(input.key, participant.person[input.key])
                    : participant.person[input.key]
                }
                onChange={(event) =>
                  edit(
                    input.key,
                    maskedField(input.key)
                      ? maskIdentityInput(input.key, event.currentTarget)
                      : event.currentTarget.value,
                  )
                }
              />
              <FieldError id={id} />
            </label>
          );
        })}
      {source && (
        <p className="field-help">
          O cadastro será salvo automaticamente ao continuar. Os dados são
          preenchidos uma vez para as corridas desta pessoa.
          {draft.responsible.name
            ? ` Responsável: ${draft.responsible.name}.`
            : ""}
        </p>
      )}
    </fieldset>
  );
}
