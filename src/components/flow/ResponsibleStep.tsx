import { Link } from "react-router-dom";
import { formatIdentity, maskIdentityInput } from "../../state/identityMasks";
import { useAccount } from "../../state/AccountContext";
export default function ResponsibleStep({
  birth,
  setBirth,
}: {
  birth: string;
  setBirth: (value: string) => void;
}) {
  const { profile } = useAccount();
  return (
    <>
      <h1>Quem será responsável pelo pedido?</h1>
      <p>Confira os dados da pessoa responsável pela solicitação.</p>
      <fieldset className="form-section">
        <legend>Dados do titular</legend>
        <label>
          Nome completo
          <input value={profile?.name ?? ""} readOnly />
        </label>
        <label>
          E-mail
          <input value={profile?.email ?? ""} readOnly />
        </label>
        <label>
          Telefone
          <input value={profile?.phone ?? ""} readOnly />
        </label>
        <label>
          CPF
          <input value={profile?.cpf ?? ""} readOnly />
        </label>
        <label>
          Data de nascimento
          <input
            id="responsible-birth"
            inputMode="numeric"
            autoComplete="bday"
            placeholder="DD/MM/AAAA"
            required
            readOnly={!!profile?.birthDate}
            value={formatIdentity("birthDate", profile?.birthDate || birth)}
            onChange={(event) =>
              setBirth(maskIdentityInput("birthDate", event.currentTarget))
            }
          />
        </label>
        <Link
          className="button secondary"
          to="/conta?continuar=%2Fsolicitacao%2Fresponsavel"
        >
          Editar meus dados
        </Link>
      </fieldset>
    </>
  );
}
