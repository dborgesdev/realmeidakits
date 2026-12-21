import { useEffect, useRef, useState } from "react";
import type { Draft, Race } from "../types/domain";
import { useAccount } from "./AccountContext";
import {
  AccountError,
  clearContinuation,
  rememberedContinuation,
} from "../data/accountClient";
import { clearStoredDraft, readDraft } from "./draftStorage";
import { raceOptions } from "./catalogRules";
import { initialDraft } from "./draft";

type Payload = Omit<Draft, "responsible" | "order"> & { stage: string };
type Remote = { version: number; draft: Payload | null; submitted?: boolean };
type Loaded = {
  owner: number;
  sessionVersion: number;
  version: number;
  saved: string | null;
  submitted?: boolean;
};

function payload(
  draft: Omit<Draft, "responsible" | "order">,
  stage: string,
): Payload {
  return {
    selectedRaceIds: draft.selectedRaceIds,
    raceModalities: draft.raceModalities,
    participants: draft.participants,
    acceptedConditions: draft.acceptedConditions,
    preferredModality: draft.preferredModality,
    prepared: draft.prepared,
    nextParticipantNumber: draft.nextParticipantNumber,
    stage,
  };
}

function reconcile(
  draft: Payload,
  races: Race[],
  known: Map<number, string>,
): Payload {
  const catalog = new Map(races.map((race) => [race.id, race]));
  return {
    ...draft,
    stage: draft.stage === "pagamento" ? "revisao" : draft.stage,
    selectedRaceIds: draft.selectedRaceIds.filter((id) => catalog.has(id)),
    raceModalities: Object.fromEntries(
      draft.selectedRaceIds.flatMap((id) => {
        const mode = draft.raceModalities?.[id];
        return mode &&
          catalog.get(id)?.modalities.some((entry) => entry.id === mode)
          ? [[id, mode]]
          : [];
      }),
    ),
    participants: draft.participants.map((person) => ({
      ...person,
      person: {
        ...person.person,
        birthDate:
          person.person.birthDate || known.get(person.directoryId ?? 0) || "",
      },
      directoryId: known.has(person.directoryId ?? 0)
        ? person.directoryId
        : undefined,
      directoryVersion: known.has(person.directoryId ?? 0)
        ? person.directoryVersion
        : undefined,
      items: person.items.flatMap((item) => {
        const race = catalog.get(item.raceId);
        const mode = race?.modalities.find(
          (entry) => entry.id === item.modality,
        );
        if (!race || !mode) return [];
        const options = raceOptions(race, mode.id);
        return [
          {
            ...item,
            distance: options.distances.includes(item.distance)
              ? item.distance
              : "",
            kitType: options.kitTypes.includes(item.kitType)
              ? item.kitType
              : "",
            pickup: options.pickupLocations.includes(item.pickup)
              ? item.pickup
              : "",
            size: mode.sizes?.includes(item.size) ? item.size : "",
          },
        ];
      }),
    })),
  };
}

export function useRemoteDraft(
  draft: Draft,
  stage: string,
  races: Race[],
  catalogReady: boolean,
  restore: (draft: Payload, owner: number) => void,
  applyDocuments: (draft: Payload, owner: number, sent?: Payload) => void,
) {
  const { status, profile, request, participants, sessionVersion } =
    useAccount();
  const owner = profile?.id ?? null;
  const discarded = useRef(false);
  const resumedFromAccount = useRef(
    rememberedContinuation()?.startsWith("/solicitacao/"),
  );
  const [loaded, setLoaded] = useState<Loaded | null>(null);
  const [failure, setFailure] = useState<{
    owner: number;
    sessionVersion: number;
    message: string;
  } | null>(null);
  const [loadingAttempt, setLoadingAttempt] = useState(0);
  const [inFlight, setInFlight] = useState(false);
  const current =
    loaded?.owner === owner && loaded.sessionVersion === sessionVersion
      ? loaded
      : null;
  const error =
    failure?.owner === owner && failure.sessionVersion === sessionVersion
      ? failure.message
      : "";
  const serialized = JSON.stringify(payload(draft, stage));
  const dirty =
    !!current &&
    !current.submitted &&
    (current.saved === null
      ? draft.selectedRaceIds.length > 0
      : current.saved !== serialized);

  useEffect(() => {
    if (
      owner === null ||
      status !== "authenticated" ||
      !catalogReady ||
      current ||
      error
    )
      return;
    let active = true;
    request<Remote>("/account/draft")
      .then(async (remote) => {
        if (!active) return;
        if (remote.submitted) {
          const requested =
            window.location.pathname.startsWith("/solicitacao/") ||
            new URLSearchParams(window.location.search)
              .get("continuar")
              ?.startsWith("/solicitacao/");
          if (!requested) {
            clearStoredDraft();
            clearContinuation();
            restore({ ...initialDraft(), stage: "pedido" }, owner);
          }
          try {
            remote = await request<Remote>("/account/draft/reset", "POST", {
              version: remote.version,
            });
          } catch (cause) {
            if (!(cause instanceof AccountError) || cause.status !== 409)
              throw cause;
            remote = await request<Remote>("/account/draft");
            if (remote.submitted) throw cause;
          }
          if (!active) return;
        }
        if (remote.draft) {
          const saved = remote.draft;
          const guest = resumedFromAccount.current
            ? readDraft(null)
            : undefined;
          const added =
            guest?.selectedRaceIds.filter(
              (id) => !saved.selectedRaceIds.includes(id),
            ) ?? [];
          const raceModalities = { ...saved.raceModalities };
          const assignedRaces = new Set(
            saved.participants.flatMap((person) =>
              person.items.map((item) => item.raceId),
            ),
          );
          for (const id of guest?.selectedRaceIds ?? []) {
            if (!raceModalities[id] && !assignedRaces.has(id))
              raceModalities[id] = guest?.raceModalities?.[id];
          }
          const next = reconcile(
            {
              ...saved,
              selectedRaceIds: [...saved.selectedRaceIds, ...added].slice(
                0,
                100,
              ),
              raceModalities,
            },
            races,
            new Map(
              participants.map((entry) => [entry.id, entry.person.birthDate]),
            ),
          );
          restore(next, owner);
          setLoaded({
            owner,
            sessionVersion,
            version: remote.version,
            submitted: remote.submitted,
            saved: JSON.stringify(payload(remote.draft, remote.draft.stage)),
          });
        } else {
          setLoaded({
            owner,
            sessionVersion,
            version: remote.version,
            saved: null,
          });
        }
        resumedFromAccount.current = false;
      })
      .catch((cause: unknown) => {
        if (active)
          setFailure({
            owner,
            sessionVersion,
            message:
              cause instanceof Error
                ? cause.message
                : "Não foi possível carregar o rascunho.",
          });
      });
    return () => {
      active = false;
    };
  }, [
    owner,
    status,
    current,
    error,
    catalogReady,
    request,
    races,
    participants,
    restore,
    loadingAttempt,
    sessionVersion,
  ]);

  useEffect(() => {
    if (!current || status !== "authenticated" || !dirty || error || inFlight)
      return;
    const timer = window.setTimeout(() => {
      setInFlight(true);
      request<Remote>("/account/draft", "PUT", {
        version: current.version,
        draft: JSON.parse(serialized),
      })
        .then(({ version, draft: saved }) => {
          if (saved)
            applyDocuments(saved, current.owner, JSON.parse(serialized));
          setLoaded((previous) =>
            previous === current
              ? { ...current, version, saved: serialized }
              : previous,
          );
        })
        .catch((cause: unknown) =>
          setFailure({
            owner: current.owner,
            sessionVersion: current.sessionVersion,
            message:
              cause instanceof Error
                ? cause.message
                : "Não foi possível salvar.",
          }),
        )
        .finally(() => setInFlight(false));
    }, 650);
    return () => window.clearTimeout(timer);
  }, [
    current,
    status,
    dirty,
    error,
    inFlight,
    request,
    serialized,
    applyDocuments,
  ]);

  useEffect(() => {
    if (!dirty) return;
    const warn = (event: BeforeUnloadEvent) => {
      if (discarded.current) return;
      event.preventDefault();
      event.returnValue = "";
    };
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty]);

  async function changeDocument(
    method: "POST" | "DELETE",
    file: FormData | string,
  ) {
    if (!current || dirty || error || inFlight)
      throw new Error("Aguarde o salvamento do rascunho.");
    const path =
      "/account/draft/documents" + (typeof file === "string" ? "/" + file : "");
    if (file instanceof FormData) file.set("version", String(current.version));
    setInFlight(true);
    try {
      const result = await request<Remote>(
        path,
        method,
        typeof file === "string" ? { version: current.version } : file,
      );
      if (!result.draft)
        throw new Error("Resposta inválida do serviço de documentos.");
      applyDocuments(result.draft, current.owner);
      setLoaded((previous) =>
        previous === current
          ? {
              ...current,
              version: result.version,
              saved: JSON.stringify(
                payload(result.draft!, result.draft!.stage),
              ),
            }
          : previous,
      );
    } finally {
      setInFlight(false);
    }
  }

  async function reset(discard = false) {
    if (owner === null || inFlight || (!current && !discard))
      throw new Error("Aguarde a operação em andamento.");
    setInFlight(true);
    try {
      const latest = current ?? (await request<Remote>("/account/draft"));
      const result = await request<Remote>("/account/draft/reset", "POST", {
        version: latest.version,
        discard,
      });
      setLoaded({
        owner,
        sessionVersion,
        version: result.version,
        saved: null,
      });
      discarded.current = discard;
      setFailure(null);
    } finally {
      setInFlight(false);
    }
  }

  return {
    markSubmitted: () => {
      clearStoredDraft();
      clearContinuation();
      setLoaded((previous) =>
        previous ? { ...previous, submitted: true, saved: null } : previous,
      );
    },
    reset,
    version: current?.version ?? 0,
    submitted: current?.submitted === true,
    changeDocument,
    documentBusy: inFlight,
    loaded: !!current,
    dirty,
    status: error
      ? "error"
      : owner === null
        ? "guest"
        : !current
          ? "loading"
          : dirty
            ? "saving"
            : current.saved
              ? "saved"
              : "empty",
    error,
    retry: () => {
      setFailure(null);
      setLoadingAttempt((attempt) => attempt + 1);
    },
  };
}
