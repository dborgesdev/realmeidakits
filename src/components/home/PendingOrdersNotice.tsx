import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { useAccount } from "../../state/AccountContext";

export default function PendingOrdersNotice() {
  const { status, sessionVersion, profile, request } = useAccount();
  const key = profile ? profile.id + ":" + sessionVersion : "";
  const [pending, setPending] = useState("");
  useEffect(() => {
    if (status !== "authenticated" || !key) return;
    let active = true;
    request<{ pending: boolean }>("/account/orders/pending")
      .then((result) => {
        if (active) setPending(result.pending ? key : "");
      })
      .catch(() => {});
    return () => {
      active = false;
    };
  }, [key, request, status]);
  if (status !== "authenticated" || !key || key !== pending) return null;
  return (
    <section className="container notice">
      <div>
        <strong>Você tem solicitações aguardando pagamento</strong>
        <p>
          Continue seus pedidos ou cancele aqueles que não deseja mais realizar.
        </p>
      </div>
      <Link className="button secondary" to="/acompanhamento?filtro=pending">
        Ver pedidos pendentes
      </Link>
    </section>
  );
}
