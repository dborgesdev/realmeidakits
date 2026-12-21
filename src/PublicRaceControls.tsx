import { useLayoutEffect, useState } from "react";
import { createPortal } from "react-dom";
import Header from "./components/home/Header";
import Footer from "./components/home/Footer";
import RaceSelectionButton from "./components/RaceSelectionButton";
import SelectionSummary from "./components/selection/SelectionSummary";
import CatalogStatus from "./components/CatalogStatus";
import { useCatalog } from "./state/CatalogContext";
import type { Modality } from "./types/domain";

const targets = Array.from(
  document.querySelectorAll<HTMLElement>("[data-race-selection]"),
);
const header = document.getElementById("public-header");
const footer = document.getElementById("public-footer");
const summary = document.getElementById("public-selection");
const filterForm = document.querySelector<HTMLFormElement>(
  "#public-race-filter",
);
filterForm?.querySelector('button[name="modalidade"][value=""]')?.remove();
const filters = Array.from(
  filterForm?.querySelectorAll<HTMLButtonElement>("button[name=modalidade]") ??
    [],
);
const cards = Array.from(
  document.querySelectorAll<HTMLElement>("[data-race-modalities]"),
);
const detailLinks = Array.from(
  document.querySelectorAll<HTMLAnchorElement>(
    "[data-race-modalities] .event-card-link",
  ),
);
const empty = document.getElementById("public-race-empty");
if (document.getElementById("public-races")) {
  header?.replaceChildren();
  footer?.replaceChildren();
}

function activeModality(): Modality | undefined {
  const mode = new URL(location.href).searchParams.get("modalidade");
  return mode === "appai"
    ? "appai"
    : filterForm || mode === "oficial"
      ? "oficial"
      : undefined;
}

export default function PublicRaceControls() {
  const { status, findRace } = useCatalog();
  const [modality, setModality] = useState(activeModality);
  useLayoutEffect(() => {
    if (!filterForm) return;
    const form = filterForm;
    function refresh() {
      const selected = activeModality() ?? "oficial";
      setModality(selected);
      for (const button of filters)
        button.setAttribute("aria-pressed", String(button.value === selected));
      let visible = 0;
      for (const card of cards) {
        card.hidden = !card.dataset.raceModalities
          ?.split(" ")
          .includes(selected);
        if (!card.hidden) visible++;
      }
      for (const link of detailLinks) {
        const url = new URL(link.href);
        url.searchParams.set("modalidade", selected);
        link.href = url.href;
      }
      if (empty) empty.hidden = visible > 0;
    }
    function submit(event: SubmitEvent) {
      const button = event.submitter;
      if (!(button instanceof HTMLButtonElement) || !filters.includes(button))
        return;
      event.preventDefault();
      const url = new URL(location.href);
      url.searchParams.set("modalidade", button.value);
      if (url.href !== location.href) history.pushState(history.state, "", url);
      refresh();
    }
    refresh();
    form.addEventListener("submit", submit);
    window.addEventListener("popstate", refresh);
    return () => {
      form.removeEventListener("submit", submit);
      window.removeEventListener("popstate", refresh);
    };
  }, []);
  return (
    <>
      {header && createPortal(<Header publicPage />, header)}
      {footer && createPortal(<Footer publicPage />, footer)}
      {summary &&
        createPortal(
          status === "ready" ? (
            <SelectionSummary publicPage />
          ) : (
            <CatalogStatus />
          ),
          summary,
        )}
      {targets.map((target) => {
        const race = findRace(target.dataset.raceSelection || "");
        return (
          race &&
          createPortal(
            <RaceSelectionButton
              event={race}
              modality={
                race.modalities.some((mode) => mode.id === modality)
                  ? modality
                  : undefined
              }
            />,
            target,
            race.id,
          )
        );
      })}
    </>
  );
}
