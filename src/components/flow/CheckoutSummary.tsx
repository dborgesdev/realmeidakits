import { useState } from "react";
import { Link } from "react-router-dom";
import { useAccount } from "../../state/AccountContext";
import { useCatalog } from "../../state/CatalogContext";
import { useRequest } from "../../state/RequestContext";
import { money, totalPrice, type PaymentMethod } from "../../state/pricing";
import { accountUrl } from "../../data/accountClient";

type CouponQuote = {
  code: string;
  subtotal: number;
  discount: number;
  total: number;
};

type CreatedOrder = {
  id: number;
  number: string;
  checkoutUrl: string | null;
  paymentNotice?: string | null;
};

export default function CheckoutSummary({
  method,
  setMethod,
}: {
  method: PaymentMethod;
  setMethod: (method: PaymentMethod) => void;
}) {
  const { request } = useAccount();
  const { events } = useCatalog();
  const { draft, persistence } = useRequest();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [order, setOrder] = useState<CreatedOrder | null>(null);
  const [code, setCode] = useState("");
  const [applied, setApplied] = useState<{
    quotes: Partial<Record<PaymentMethod, CouponQuote>>;
    version: number;
  } | null>(null);
  const quotes =
    applied?.version === persistence.version ? applied.quotes : null;
  const coupon = quotes?.[method];
  const items = draft.participants.flatMap((person) => person.items);
  const prices = {
    pix: totalPrice(items, events),
    card: totalPrice(items, events, "card"),
  };
  const total = prices[method];

  async function applyCoupon() {
    setBusy(true);
    setError("");
    setApplied(null);
    try {
      const version = persistence.version;
      const eligible: PaymentMethod[] = prices.card.pending
        ? ["pix"]
        : ["pix", "card"];
      const results = await Promise.allSettled(
        eligible.map(
          async (paymentMethod) =>
            [
              paymentMethod,
              await request<CouponQuote>("/account/orders/coupon", "POST", {
                version,
                coupon: code,
                paymentMethod,
              }),
            ] as const,
        ),
      );
      const valid = Object.fromEntries(
        results.flatMap((result) =>
          result.status === "fulfilled" ? [result.value] : [],
        ),
      );
      const selected = valid[method];
      if (!selected) {
        const failure = results[eligible.indexOf(method)];
        throw failure?.status === "rejected"
          ? failure.reason
          : new Error("Cupom indisponível para esta forma de pagamento.");
      }
      setApplied({ quotes: valid, version });
      setCode(selected.code);
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Não foi possível aplicar o cupom.",
      );
    } finally {
      setBusy(false);
    }
  }

  async function finalize() {
    setBusy(true);
    setError("");
    try {
      const result = await request<CreatedOrder>("/account/orders", "POST", {
        version: persistence.version,
        paymentMethod: method,
        expectedCents: coupon?.total ?? total.known,
        ...(coupon ? { coupon: coupon.code } : {}),
      });
      persistence.markSubmitted();
      if (result.checkoutUrl)
        location.assign(accountUrl(result.checkoutUrl, ""));
      else if (!result.paymentNotice)
        location.assign(`/acompanhamento?pedido=${result.id}`);
      else setOrder(result);
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Não foi possível finalizar a solicitação.",
      );
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <fieldset className="form-section" disabled={busy || !!order}>
        <legend>Forma de pagamento</legend>
        {(["pix", "card"] as const).map((option) => (
          <label key={option}>
            <span>
              <input
                type="radio"
                name="payment-method"
                checked={option === method}
                disabled={prices[option].pending > 0}
                onChange={() => setMethod(option)}
              />{" "}
              {option === "pix" ? "Pix" : "Cartão"} ·{" "}
              {prices[option].pending
                ? "Indisponível"
                : money(quotes?.[option]?.total ?? prices[option].known)}
            </span>
          </label>
        ))}
        {prices.card.pending > 0 && (
          <p>
            Um dos serviços ou adicionais selecionados está disponível somente
            via Pix.
          </p>
        )}
      </fieldset>
      {!order && (
        <fieldset className="form-section">
          <legend>Cupom de desconto</legend>
          <label>
            Código do cupom
            <input
              value={code}
              maxLength={100}
              autoComplete="off"
              disabled={busy || !!coupon}
              onChange={(event) => setCode(event.target.value)}
              onKeyDown={(event) => {
                if (event.key === "Enter") {
                  event.preventDefault();
                  if (
                    code.trim() &&
                    !busy &&
                    !coupon &&
                    persistence.status === "saved"
                  )
                    void applyCoupon();
                }
              }}
            />
          </label>
          {coupon ? (
            <>
              <p role="status">Cupom aplicado com sucesso.</p>
              <button
                type="button"
                className="text-button"
                disabled={busy}
                onClick={() => {
                  setApplied(null);
                  setCode("");
                  setError("");
                }}
              >
                Remover cupom
              </button>
            </>
          ) : (
            <button
              type="button"
              className="button secondary"
              disabled={busy || !code.trim() || persistence.status !== "saved"}
              onClick={() => void applyCoupon()}
            >
              Aplicar cupom
            </button>
          )}
        </fieldset>
      )}
      <div aria-live="polite" aria-atomic="true">
        {coupon && (
          <>
            <p>
              Subtotal <strong>{money(coupon.subtotal)}</strong>
            </p>
            <p>
              Desconto <strong>− {money(coupon.discount)}</strong>
            </p>
          </>
        )}
        <p className="flow-total">
          Total a pagar{" "}
          <strong>
            {total.pending
              ? "A confirmar"
              : money(coupon?.total ?? total.known)}
          </strong>
        </p>
      </div>
      {applied && !coupon && (
        <p role="status">
          Revalide o cupom para esta forma de pagamento ou{" "}
          <button
            type="button"
            className="text-button"
            onClick={() => setApplied(null)}
          >
            continue sem cupom
          </button>
          .
        </p>
      )}
      {error && (
        <p role="alert" className="error">
          {error}
        </p>
      )}
      {order ? (
        <p role="status">
          Pedido {order.number}. {order.paymentNotice}{" "}
          <Link to={`/acompanhamento?pedido=${order.id}`}>
            Acompanhar pedido
          </Link>
        </p>
      ) : (
        <button
          type="button"
          className="button"
          disabled={
            busy ||
            (!!applied && !coupon) ||
            persistence.status !== "saved" ||
            !!total.pending ||
            total.known <= 0
          }
          onClick={() => void finalize()}
        >
          {busy
            ? "Validando solicitação…"
            : coupon?.total === 0
              ? "Confirmar pedido"
              : "Continuar para o pagamento"}
        </button>
      )}
    </>
  );
}
