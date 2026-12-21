import { Check, Plus } from "lucide-react";
import type { Modality, Race } from "../types/domain";
import { useAccount } from "../state/AccountContext";
import { useRequest } from "../state/RequestContext";
import { isAvailable } from "../state/selectionRules";

export default function RaceSelectionButton({
  event,
  modality,
}: {
  event: Race;
  modality?: Modality;
}) {
  const { status } = useAccount();
  const { draft, toggleRace, persistence } = useRequest();
  const selected = !draft.order && draft.selectedRaceIds.includes(event.id);
  const available = isAvailable(event);
  return (
    <button
      type="button"
      className={`button ${selected ? "secondary" : ""}`}
      disabled={
        (!available && !selected) ||
        status === "loading" ||
        (status === "authenticated" && !persistence.loaded)
      }
      aria-pressed={selected}
      aria-label={`${selected ? "Remover" : "Selecionar"} ${event.name}`}
      onClick={() => toggleRace(event, modality)}
    >
      {selected ? <Check size={18} /> : <Plus size={18} />}{" "}
      {selected
        ? "Selecionada · remover"
        : available
          ? "Selecionar corrida"
          : "Seleção encerrada"}
    </button>
  );
}
