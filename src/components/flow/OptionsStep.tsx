import { useState } from "react";
import { controlId } from "../../state/validationRules";
import { FieldError, useFlowFeedback } from "./FlowFeedback";
import { useCatalog } from "../../state/CatalogContext";
import { useRequest } from "../../state/RequestContext";
import { money, itemPrice } from "../../state/pricing";
import type { RaceSelection } from "../../types/domain";
import { raceOptions } from "../../state/catalogRules";
import RaceImage from "../RaceImage";
import AdditionalPickupFields from "./AdditionalPickupFields";
export default function OptionsStep({
  participantId,
  items,
}: {
  participantId: string;
  items: RaceSelection[];
}) {
  const { events } = useCatalog();
  const { updateItem: editItem, assign } = useRequest();
  const [editingModality, setEditingModality] = useState<string | null>(null);
  const { field, clear } = useFlowFeedback();
  const updateItem = (id: string, patch: Partial<RaceSelection>) =>
    editItem(participantId, id, patch);
  return (
    <>
      <h3 className="subsection-title">Opções de cada corrida</h3>
      <p>
        Você pode combinar modalidades e distâncias. Os dados pessoais serão
        preenchidos uma única vez.
      </p>
      {items.map((item) => {
        const race = events.find((r) => r.id === item.raceId)!;
        const mode = race.modalities.find((m) => m.id === item.modality);
        const options = raceOptions(race, item.modality);
        const price = itemPrice(item, race);
        const modalityId = controlId("modality", participantId, race.id);
        return (
          <fieldset className="form-section race-section" key={race.id}>
            <legend>{race.name}</legend>
            <span className="badge">CONFIGURAÇÃO DA CORRIDA</span>
            <button
              className="text-button remove-race"
              type="button"
              onClick={() => assign(participantId, race)}
              aria-label={`Remover ${race.name}`}
            >
              Remover corrida
            </button>
            {mode && editingModality !== race.id ? (
              <div className="flex flex-wrap items-center gap-3">
                <div className="modality-choice" data-selected="true">
                  <strong>
                    {item.modality === "appai" ? "Kit APPAI" : "Kit Oficial"}
                  </strong>
                  <span className="modality-choice-status">
                    <span className="modality-choice-check" aria-hidden="true">
                      ✓
                    </span>{" "}
                    Selecionado
                  </span>
                </div>
                {race.modalities.length > 1 && (
                  <button
                    className="text-button"
                    type="button"
                    id={modalityId + "-edit"}
                    onClick={() => {
                      setEditingModality(race.id);
                      requestAnimationFrame(() =>
                        document.getElementById(modalityId)?.focus(),
                      );
                    }}
                  >
                    Alterar modalidade
                  </button>
                )}
              </div>
            ) : (
              <div>
                {!mode && (
                  <span>
                    A modalidade escolhida não está mais disponível para esta
                    corrida. Escolha uma opção disponível.
                  </span>
                )}
                <div
                  className="modality-choices"
                  {...field(modalityId)}
                  tabIndex={-1}
                  role="group"
                  aria-label={`Modalidade — ${race.name}`}
                >
                  {race.modalities.map((m) => (
                    <button
                      className="modality-choice"
                      type="button"
                      key={m.id}
                      aria-pressed={item.modality === m.id}
                      onClick={() => {
                        if (item.modality !== m.id)
                          updateItem(race.id, { modality: m.id });
                        clear();
                        setEditingModality(null);
                        requestAnimationFrame(() =>
                          document
                            .getElementById(modalityId + "-edit")
                            ?.focus(),
                        );
                      }}
                    >
                      <span>
                        {m.id === "appai" ? "Kit APPAI" : "Kit Oficial"}
                      </span>
                      <span
                        className="modality-choice-status"
                        aria-hidden="true"
                      >
                        <span className="modality-choice-check">✓</span>{" "}
                        Selecionado
                      </span>
                    </button>
                  ))}
                </div>
                <FieldError id={modalityId} />
              </div>
            )}
            {mode && (
              <>
                <div className="form-grid">
                  <label>
                    Distância
                    <select
                      required
                      {...field(controlId("distance", participantId, race.id))}
                      aria-label={`Distância — ${race.name}`}
                      value={item.distance}
                      onChange={(e) =>
                        updateItem(race.id, { distance: e.target.value })
                      }
                    >
                      <option value="">Selecione a distância</option>
                      {options.distances.map((d) => (
                        <option key={d}>{d}</option>
                      ))}
                    </select>
                    <FieldError
                      id={controlId("distance", participantId, race.id)}
                    />
                  </label>
                  {item.modality === "oficial" &&
                    options.kitTypes.length > 0 && (
                      <label>
                        Tipo de kit
                        <select
                          required
                          {...field(
                            controlId("kitType", participantId, race.id),
                          )}
                          aria-label={`Tipo de kit — ${race.name}`}
                          value={item.kitType}
                          onChange={(e) =>
                            updateItem(race.id, { kitType: e.target.value })
                          }
                        >
                          <option value="">Selecione seu kit</option>
                          {options.kitTypes.map((k) => (
                            <option key={k} value={k}>
                              {k}
                              {mode.kitAdditions?.[k]
                                ? " · +" + money(mode.kitAdditions[k])
                                : ""}
                            </option>
                          ))}
                        </select>
                        <FieldError
                          id={controlId("kitType", participantId, race.id)}
                        />
                      </label>
                    )}
                  {item.modality === "oficial" && mode.sizes.length > 0 && (
                    <label>
                      Camiseta contratada com a organização
                      <select
                        required={mode.requireShirtSize}
                        {...field(controlId("size", participantId, race.id))}
                        value={item.size}
                        onChange={(event) =>
                          updateItem(race.id, { size: event.target.value })
                        }
                      >
                        <option value="">Selecione a opção de camiseta</option>
                        {mode.sizes.map((size) => (
                          <option key={size}>{size}</option>
                        ))}
                      </select>
                      <FieldError
                        id={controlId("size", participantId, race.id)}
                      />
                    </label>
                  )}
                </div>
                {item.modality === "appai" && (
                  <>
                    <fieldset>
                      <legend>Opção do Kit APPAI</legend>
                      {mode.shirtEnabled !== false && (
                        <label className="radio">
                          <input
                            type="radio"
                            name={`kit-${participantId}-${race.id}`}
                            checked={item.kit === "camiseta"}
                            onChange={() =>
                              updateItem(race.id, { kit: "camiseta" })
                            }
                          />
                          Camiseta com número de peito
                        </label>
                      )}
                      {mode.numberEnabled !== false && (
                        <label className="radio">
                          <input
                            type="radio"
                            name={`kit-${participantId}-${race.id}`}
                            checked={item.kit === "numero"}
                            onChange={() =>
                              updateItem(race.id, { kit: "numero" })
                            }
                          />
                          Somente número de peito
                        </label>
                      )}
                    </fieldset>
                    {item.kit === "camiseta" && (
                      <>
                        {mode.shirtImage && (
                          <RaceImage
                            src={mode.shirtImage}
                            alt={`Camiseta de ${race.name}`}
                            width="400"
                            height="400"
                            loading="lazy"
                            className="shirt-preview"
                          />
                        )}
                        <label>
                          Tamanho da camiseta
                          <select
                            required
                            {...field(
                              controlId("size", participantId, race.id),
                            )}
                            aria-label={`Tamanho da camiseta — ${race.name}`}
                            value={item.size}
                            onChange={(e) =>
                              updateItem(race.id, { size: e.target.value })
                            }
                          >
                            <option value="">Selecione um tamanho</option>
                            {mode.sizes.map((s) => (
                              <option key={s}>{s}</option>
                            ))}
                          </select>
                          <FieldError
                            id={controlId("size", participantId, race.id)}
                          />
                          <span className="field-help">
                            Tamanhos cadastrados para esta corrida.
                          </span>
                        </label>
                      </>
                    )}
                  </>
                )}
                {options.pickupLocations.length > 0 && (
                  <label>
                    Local de retirada
                    <select
                      required
                      {...field(controlId("pickup", participantId, race.id))}
                      aria-label={`Local de retirada — ${race.name}`}
                      value={item.pickup}
                      onChange={(e) =>
                        updateItem(race.id, { pickup: e.target.value })
                      }
                    >
                      <option value="">Selecione o local</option>
                      {options.pickupLocations.map((p) => (
                        <option key={p}>{p}</option>
                      ))}
                    </select>
                    <FieldError
                      id={controlId("pickup", participantId, race.id)}
                    />
                  </label>
                )}
                {mode.pickupDetails
                  ?.filter((p) => p.label === item.pickup)
                  .map((p) => (
                    <div className="notice" key={p.id}>
                      <p>{p.address}</p>
                      {p.at && <p>{new Date(p.at).toLocaleString("pt-BR")}</p>}
                      <p>{p.guidance}</p>
                    </div>
                  ))}
                {item.modality === "oficial" && (
                  <AdditionalPickupFields
                    item={item}
                    participantId={participantId}
                    onChange={(patch) => updateItem(race.id, patch)}
                  />
                )}
                <p className="item-price" aria-live="polite">
                  {price === null ? "Valor a confirmar" : money(price)}{" "}
                  <small>· total da modalidade e opções</small>
                </p>
              </>
            )}
          </fieldset>
        );
      })}
    </>
  );
}
