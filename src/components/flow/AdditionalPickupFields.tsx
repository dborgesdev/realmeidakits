import type { RaceSelection } from "../../types/domain";
import { ADDITIONAL_PICKUP_LIMIT } from "../../state/requestRules";
import { controlId } from "../../state/validationRules";
import { FieldError, useFlowFeedback } from "./FlowFeedback";

export default function AdditionalPickupFields({
  item,
  participantId,
  onChange,
}: {
  item: RaceSelection;
  participantId: string;
  onChange: (patch: Partial<RaceSelection>) => void;
}) {
  const { field } = useFlowFeedback();
  const answerId = controlId("additionalPickup", participantId, item.raceId);
  const detailsId = controlId(
    "additionalPickupDetails",
    participantId,
    item.raceId,
  );
  return (
    <fieldset className="mt-4">
      <legend>Possui itens adicionais para retirada?</legend>
      {(["yes", "no"] as const).map((answer) => (
        <label key={answer} className="radio">
          <input
            {...(answer === "yes" ? field(answerId) : {})}
            type="radio"
            name={answerId}
            required
            checked={item.additionalPickup === answer}
            onChange={() =>
              onChange({
                additionalPickup: answer,
                ...(answer === "no" ? { additionalPickupDetails: "" } : {}),
              })
            }
          />
          {answer === "yes" ? "Sim" : "Não"}
        </label>
      ))}
      <FieldError id={answerId} />
      {item.additionalPickup === "yes" && (
        <label>
          Quais itens adicionais deverão ser retirados?
          <textarea
            {...field(detailsId, detailsId + "-help")}
            required
            maxLength={ADDITIONAL_PICKUP_LIMIT}
            rows={3}
            value={item.additionalPickupDetails ?? ""}
            onChange={(event) =>
              onChange({ additionalPickupDetails: event.target.value })
            }
          />
          <span id={detailsId + "-help"} className="field-help">
            Informe os itens adicionais adquiridos junto à organização da
            corrida.
          </span>
          <FieldError id={detailsId} />
        </label>
      )}
    </fieldset>
  );
}
