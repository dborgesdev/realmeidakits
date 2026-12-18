import { useRef, useState } from "react";
import { useRequest } from "../../state/RequestContext";

export default function DiscardDraft() {
  const { draft, persistence, restart } = useRequest();
  const dialog = useRef<HTMLDialogElement>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  if (
    persistence.submitted ||
    (!draft.selectedRaceIds.length && persistence.status !== "error")
  )
    return null;

  async function discard() {
    setBusy(true);
    setError("");
    try {
      await restart(true);
      window.location.assign("/corridas");
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Não foi possível descartar a solicitação.",
      );
      setBusy(false);
    }
  }

  return (
    <>
      <button
        type="button"
        className="button secondary"
        onClick={() => dialog.current?.showModal()}
      >
        Descartar solicitação e começar novamente
      </button>
      <dialog
        ref={dialog}
        className="panel m-auto max-w-md"
        aria-labelledby="discard-draft-title"
        onCancel={(event) => {
          if (busy) event.preventDefault();
        }}
      >
        <h2 id="discard-draft-title">Deseja começar novamente?</h2>
        <p>
          Os dados desta solicitação em andamento serão descartados. Seu
          cadastro, seus participantes e seus pedidos anteriores serão
          preservados.
        </p>
        {error && <p role="alert">{error}</p>}
        <div className="account-actions">
          <button
            autoFocus
            type="button"
            className="button secondary"
            disabled={busy}
            onClick={() => dialog.current?.close()}
          >
            Voltar
          </button>
          <button
            type="button"
            className="button"
            disabled={busy}
            onClick={() => void discard()}
          >
            Descartar e começar novamente
          </button>
        </div>
      </dialog>
    </>
  );
}
