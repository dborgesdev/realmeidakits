import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { useAccount } from "../../state/AccountContext";
import { accountUrl } from "../../data/accountClient";
import { money, type PaymentMethod } from "../../state/pricing";
import type { RaceSelection } from "../../types/domain";
import { additionalPickupLabel } from "../../state/requestRules";

type Price = { base: number; extra: number };
type PaymentQuote = {
  code: string;
  subtotal: number;
  discount: number;
  total: number;
};
type Review = {
  number: string;
  total: string;
  responsible: string;
  method: PaymentMethod | null;
  checkoutUrl: string | null;
  coupon: PaymentQuote | null;
  editable: boolean;
  lines: ({
    participant: string;
    race: string;
    modality: string;
    registration?: string;
    distance?: string;
    kitType?: string;
    size?: string;
    pickup?: { label?: string };
    cents: number;
    paymentPrices?: Record<PaymentMethod, Price | null>;
    documentRequirements?: { id: string; label: string; required: boolean }[];
  } & Pick<RaceSelection, "additionalPickup" | "additionalPickupDetails">)[];
};

export default function ExistingOrderReview({ id }: { id: string }) {
  const { request } = useAccount();
  const [review, setReview] = useState<Review | null>(null);
  const [method, setMethod] = useState<PaymentMethod>("pix");
  const [code, setCode] = useState("");
  const [quote, setQuote] = useState<PaymentQuote | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const path = `/account/orders/${id}/review`;
  useEffect(() => {
    let active = true;
    request<Review>(path)
      .then((data) => {
        if (!active) return;
        setReview(data);
        setMethod(data.method ?? "pix");
        setCode(data.coupon?.code ?? "");
        setQuote(data.coupon);
      })
      .catch((cause) => {
        if (active)
          setError(
            cause instanceof Error ? cause.message : "Pedido indisponível.",
          );
      });
    return () => {
      active = false;
    };
  }, [path, request]);

  async function submit(expectedCents?: number) {
    setBusy(true);
    setError("");
    try {
      if (expectedCents === undefined) {
        setQuote(
          await request<PaymentQuote>(path, "POST", {
            paymentMethod: method,
            coupon: code,
          }),
        );
      } else {
        const result = await request<{
          checkoutUrl: string | null;
          paymentNotice?: string | null;
        }>(path, "POST", {
          paymentMethod: method,
          coupon: quote?.code ?? "",
          expectedCents,
        });
        if (result.checkoutUrl)
          location.assign(accountUrl(result.checkoutUrl, ""));
        else if (!result.paymentNotice)
          location.assign(`/acompanhamento?pedido=${id}`);
        else setError(result.paymentNotice);
      }
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Não foi possível revisar este pedido.",
      );
    } finally {
      setBusy(false);
    }
  }

  const totalFor = (option: PaymentMethod) => {
    if (!review?.lines.length) return null;
    let total = 0;
    for (const line of review.lines) {
      const price = line.paymentPrices?.[option];
      if (!price) return null;
      total += price.base + price.extra;
    }
    return total;
  };
  const base = totalFor(method);
  const unchanged =
    review &&
    review.method === method &&
    (review.coupon?.code ?? "") === code &&
    (review.coupon?.code ?? "") === (quote?.code ?? "");
  return (
    <div className="container page narrow">
      <h1>
        {review ? `Revisão do pedido ${review.number}` : "Revisão do pedido"}
      </h1>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {!review && !error && <p role="status">Carregando pedido…</p>}
      {review && (
        <>
          <p>Pessoa responsável: {review.responsible}</p>
          {review.lines.map((line, index) => {
            const price = review.editable ? line.paymentPrices?.[method] : null;
            return (
              <section className="form-section" key={index}>
                <h2>{line.participant}</h2>
                <h3>{line.race}</h3>
                <p className="order-modality-value">
                  <strong className="order-modality-badge">
                    Modalidade:{" "}
                    {line.modality === "oficial" ? "Kit Oficial" : "Kit APPAI"}
                  </strong>
                  <strong>
                    {money(price ? price.base + price.extra : line.cents)}
                  </strong>
                </p>
                <p>
                  {[
                    line.distance,
                    line.kitType,
                    line.size,
                    line.pickup?.label,
                    line.registration,
                  ]
                    .filter(Boolean)
                    .join(" · ")}
                </p>
                {line.modality === "oficial" && (
                  <p className="break-words">
                    <b>Itens adicionais para retirada:</b>{" "}
                    {additionalPickupLabel(line)}
                  </p>
                )}
                {!!line.documentRequirements?.length && (
                  <ul>
                    {line.documentRequirements.map((doc) => (
                      <li key={doc.id}>{doc.label}</li>
                    ))}
                  </ul>
                )}
              </section>
            );
          })}
          {review.editable && (
            <fieldset className="form-section" disabled={busy}>
              <legend>Forma de pagamento e cupom</legend>
              {(["pix", "card"] as const).map((option) => {
                const total = totalFor(option);
                return (
                  <label key={option}>
                    <span>
                      <input
                        type="radio"
                        name="existing-payment-method"
                        disabled={total === null}
                        checked={method === option}
                        onChange={() => {
                          setMethod(option);
                          setQuote(null);
                        }}
                      />{" "}
                      {option === "pix" ? "Pix" : "Cartão"} ·{" "}
                      {total === null ? "Indisponível" : money(total)}
                    </span>
                  </label>
                );
              })}
              <label>
                Código do cupom
                <input
                  value={code}
                  maxLength={100}
                  onChange={(event) => {
                    setCode(event.target.value);
                    setQuote(null);
                  }}
                />
              </label>
              {code && (
                <button
                  type="button"
                  className="button secondary"
                  onClick={() => void submit()}
                >
                  Validar cupom
                </button>
              )}
            </fieldset>
          )}
          {(quote ?? (!review.editable ? review.coupon : null)) && (
            <p>Desconto {money((quote ?? review.coupon)!.discount)}</p>
          )}
          <p className="flow-total">
            Total a pagar{" "}
            <strong>
              {money(
                review.editable
                  ? (quote?.total ?? base ?? Number(review.total) * 100)
                  : Number(review.total) * 100,
              )}
            </strong>
          </p>
          {review.checkoutUrl && (!review.editable || unchanged) && (
            <a className="button" href={accountUrl(review.checkoutUrl, "")}>
              Continuar para o pagamento
            </a>
          )}
          {review.editable && !unchanged && (
            <button
              type="button"
              className="button"
              disabled={busy || (!!code && !quote) || base === null}
              onClick={() => void submit(quote?.total ?? base ?? undefined)}
            >
              Salvar e continuar para o pagamento
            </button>
          )}
          {!review.checkoutUrl && (
            <p>
              Consulte Meus pedidos para acompanhar a situação do pagamento.
            </p>
          )}
        </>
      )}
      <p>
        <Link to={`/acompanhamento?pedido=${id}`}>Ver em Meus pedidos</Link>
      </p>
    </div>
  );
}
