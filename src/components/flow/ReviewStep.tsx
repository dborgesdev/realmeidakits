import { useState } from "react";
import type { PaymentMethod } from "../../state/pricing";
import { Link } from "react-router-dom";
import { formatIdentity } from "../../state/identityMasks";
import CheckoutSummary from "./CheckoutSummary";
import { useRequest } from "../../state/RequestContext";
import OrderSummary from "./OrderSummary";
export default function ReviewStep() {
  const { draft } = useRequest();
  const [method, setMethod] = useState<PaymentMethod>("pix");
  return (
    <>
      <h1>Confira sua solicitação</h1>
      <p>
        Pessoa responsável: {draft.responsible.name} · {draft.responsible.email}
      </p>

      {draft.participants.map((p) => (
        <section className="form-section" key={p.id}>
          <h2>{p.person.name}</h2>
          <p>
            {formatIdentity("cpf", p.person.cpf)} ·{" "}
            {formatIdentity("birthDate", p.person.birthDate)} ·{" "}
            {formatIdentity("phone", p.person.phone)}
          </p>
          <OrderSummary items={p.items} method={method} />
        </section>
      ))}
      <nav
        className="review-actions"
        aria-label="Editar pedido antes de finalizar"
      >
        <Link className="button secondary" to="/solicitacao/responsavel">
          Editar pessoa responsável
        </Link>
        <Link className="button secondary" to="/solicitacao/participantes">
          Editar participantes
        </Link>
        <Link className="button secondary" to="/solicitacao/documentos">
          Rever documentos
        </Link>
        <Link className="button secondary" to="/solicitacao/condicoes">
          Rever condições
        </Link>
      </nav>
      <CheckoutSummary method={method} setMethod={setMethod} />
    </>
  );
}
