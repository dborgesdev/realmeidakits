import FilePicker from "../FilePicker";
import { useEffect, useState } from "react";
import { useAccount } from "../../state/AccountContext";

type IdentityStatus = {
  registered: boolean;
  status: "received" | "rejected" | null;
  maxBytes: number;
};

export default function PersonalIdentity({
  participantId,
}: {
  participantId?: number;
}) {
  const { request } = useAccount();
  const endpoint =
    "/account/identity-document" + (participantId ? "/" + participantId : "");
  const [identity, setIdentity] = useState<IdentityStatus | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  useEffect(() => {
    let active = true;
    request<IdentityStatus>(endpoint)
      .then((result) => {
        if (active) setIdentity(result);
      })
      .catch((cause: Error) => {
        if (active) setError(cause.message);
      });
    return () => {
      active = false;
    };
  }, [request, endpoint]);

  async function upload(file: File) {
    setError("");
    if (
      !identity ||
      file.size < 1 ||
      file.size > identity.maxBytes ||
      !/\.(pdf|jpe?g|png)$/i.test(file.name)
    ) {
      setError("Envie um PDF, JPG ou PNG dentro do limite indicado.");
      return;
    }
    setBusy(true);
    const body = new FormData();
    body.set("file", file);
    try {
      setIdentity(await request<IdentityStatus>(endpoint, "POST", body));
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Não foi possível enviar a identificação.",
      );
    } finally {
      setBusy(false);
    }
  }

  return (
    <section
      className="panel"
      aria-busy={busy}
      id={participantId ? undefined : "identificacao"}
    >
      {participantId ? (
        <h4>RG ou CNH do participante</h4>
      ) : (
        <h2>Meu RG ou CNH</h2>
      )}
      <p>
        Cadastre uma identificação para reutilizar em novas solicitações deste
        participante. Para atualizar uma inscrição já enviada, use a revisão de
        documentos em Meus Pedidos.
      </p>
      {identity && (
        <p role="status">
          {identity.status === "rejected"
            ? "Identificação rejeitada. Envie uma nova foto."
            : identity.registered
              ? "Identificação registrada."
              : "Nenhuma identificação cadastrada."}
        </p>
      )}
      <FilePicker
        label={
          identity?.registered
            ? "Substituir identificação"
            : "Enviar identificação"
        }
        accept=".pdf,.jpg,.jpeg,.png"
        disabled={busy || !identity}
        onFile={(file) => void upload(file)}
      />
      {identity && (
        <p className="field-help">
          PDF, JPG ou PNG até{" "}
          {(identity.maxBytes / 1048576).toLocaleString("pt-BR")} MB.
        </p>
      )}
      {busy && <p role="status">Enviando identificação…</p>}
      {error && (
        <p role="alert" className="error">
          {error}
        </p>
      )}
    </section>
  );
}
