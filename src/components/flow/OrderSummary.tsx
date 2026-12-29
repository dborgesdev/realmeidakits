import { useCatalog } from "../../state/CatalogContext";
import type { RaceSelection } from "../../types/domain";
import { additionalPickupLabel } from "../../state/requestRules";
import {
  itemPrice,
  type PaymentMethod,
  itemBasePrice,
  money,
  modalityLabel,
} from "../../state/pricing";
export default function OrderSummary({
  items,
  method = "pix",
}: {
  items: RaceSelection[];
  method?: PaymentMethod;
}) {
  const { events } = useCatalog();
  return (
    <section className="order-summary" aria-label="Resumo consolidado">
      <div className="order-items">
        {items.map((item) => {
          const race = events.find((r) => r.id === item.raceId)!;
          const price = itemPrice(item, race, method);
          const base = itemBasePrice(item, race, method);
          const additional = price !== null && base !== null ? price - base : 0;
          return (
            <article className="order-item" key={item.raceId}>
              <div className="w-full">
                <h3>{race.name}</h3>
                <p className="order-modality-value">
                  <strong className="order-modality-badge">
                    Modalidade:{" "}
                    {item.modality === "appai" ? "Kit APPAI" : "Kit Oficial"}
                  </strong>
                  <strong>
                    {price === null ? "A confirmar" : money(price)}
                  </strong>
                </p>
                <p>
                  {item.modality === "appai" && (
                    <>{modalityLabel(item).replace("APPAI · ", "")} · </>
                  )}
                  {item.distance}
                </p>
                {item.modality === "oficial" && item.kitType && (
                  <p>
                    {item.kitType}
                    {additional > 0 && <> · adicional {money(additional)}</>}
                  </p>
                )}
                {additional > 0 && base !== null && (
                  <p>Serviço de retirada {money(base)}</p>
                )}
                {item.size && <p>Camiseta: {item.size}</p>}
                {item.pickup && <p>{item.pickup}</p>}
                {item.modality === "oficial" && (
                  <p className="break-words">
                    <b>Itens adicionais para retirada:</b>{" "}
                    {additionalPickupLabel(item)}
                  </p>
                )}
                <small>
                  {item.modality === "appai"
                    ? `Matrícula ${item.membership}`
                    : `Inscrição ${item.registration}`}
                </small>
              </div>
            </article>
          );
        })}
      </div>
    </section>
  );
}
