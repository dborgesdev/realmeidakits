import { useEffect, useRef, useState } from "react";
import { useAccount } from "../../state/AccountContext";

export type RaceGroup = { race: string; url: string };

export function GroupLinks({ groups }: { groups: RaceGroup[] }) {
  return (
    <ul className="flex flex-col gap-4">
      {groups.map((group) => (
        <li
          key={group.race + group.url}
          className="flex flex-col items-start gap-2"
        >
          <strong>{group.race}</strong>
          <a
            className="button secondary"
            href={group.url}
            target="_blank"
            rel="noopener noreferrer"
          >
            Entrar no grupo de WhatsApp
          </a>
        </li>
      ))}
    </ul>
  );
}

export default function OrderGroupPrompt() {
  const { request } = useAccount();
  const [groups, setGroups] = useState<RaceGroup[]>([]);
  const dialog = useRef<HTMLDialogElement>(null);
  const requested = useRef(false);
  useEffect(() => {
    if (requested.current) return;
    requested.current = true;
    request<{ id: number | null }>("/account/orders/groups/next")
      .then(({ id }) =>
        id
          ? request<{ groups: RaceGroup[] }>(
              `/account/orders/${id}/groups/prompt`,
              "POST",
              {},
            )
          : { groups: [] },
      )
      .then((result) => setGroups(result.groups))
      .catch(() => {
        requested.current = false;
      });
  }, [request]);
  useEffect(() => {
    if (groups.length) dialog.current?.showModal();
  }, [groups]);
  if (!groups.length) return null;
  return (
    <dialog
      ref={dialog}
      className="panel m-auto max-h-[85vh] w-11/12 max-w-lg overflow-auto"
      aria-labelledby="order-groups-title"
    >
      <h2 id="order-groups-title">
        {groups.length === 1
          ? "Participe do grupo da sua corrida!"
          : "Participe dos grupos das suas corridas!"}
      </h2>
      <p>
        {groups.length === 1
          ? "Entre no grupo de WhatsApp para acompanhar as informações e orientações sobre a retirada do seu kit."
          : "Entre nos grupos de WhatsApp para acompanhar as informações e orientações sobre a retirada dos seus kits."}
      </p>
      <GroupLinks groups={groups} />
      <form method="dialog" className="mt-4">
        <button className="button secondary" autoFocus>
          Fechar
        </button>
      </form>
    </dialog>
  );
}
