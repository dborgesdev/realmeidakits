(() => {
  const panel = document.querySelector(".rak-operations");
  if (!panel) return;
  const feedback = panel.querySelector("#rak-feedback");
  const dialog = panel.querySelector("#rak-detail");
  const content = dialog.querySelector("[data-content]");
  let activeRow;
  let busy = false;

  async function request(action, row, values = {}) {
    const body = new window.URLSearchParams({
      action: "rak_operations_" + action,
      _ajax_nonce: panel.dataset.nonce,
      request: row.dataset.request,
      line: row.dataset.line,
      version: row.dataset.version,
      ...values,
    });
    const response = await window.fetch(panel.dataset.ajax, {
      method: "POST",
      credentials: "same-origin",
      body,
    });
    const result = await response.json().catch(() => null);
    if (!response.ok || !result?.success) {
      const error = new Error(typeof result?.data === "string" ? result.data :
        result?.data?.message ?? "Operação indisponível. Confira sua sessão e recarregue.");
      error.confirmDifference = result?.data?.confirmDifference;
      throw error;
    }
    return result.data;
  }

  function updateVersion(row, version) {
    for (const current of panel.querySelectorAll("tr[data-request]")) {
      if (current.dataset.request === row.dataset.request) current.dataset.version = version;
    }
  }

  async function save(row, values) {
    const result = await request("save", row, values);
    updateVersion(row, result.version);
    row.querySelector('[name="documentStatus"]').value = result.documentStatus;
    row.querySelector('[name="pickupStatus"]').value = result.pickupStatus;
  }

  async function detail(row, mode = "") {
    const result = await request("detail", row, { mode });
    content.innerHTML = result.html;
    const form = content.querySelector("[data-request-edit]");
    if (form) {
      form.dataset.version = result.version;
      configureEdit(form);
    }
  }

  function configureEdit(form) {
    const mode = form.elements.modality.value;
    for (const group of form.querySelectorAll("[data-modality]")) {
      group.disabled = group.hidden = group.dataset.modality !== mode;
    }
    const size = form.querySelector("[data-shirt-size]");
    if (size) {
      const show = mode === "appai" && form.elements.appai_kit.value === "camiseta";
      size.hidden = !show;
      size.firstElementChild.required = show;
      size.firstElementChild.disabled = !show;
    }
  }

  async function run(work, report = feedback) {
    if (busy) return;
    busy = true;
    panel.setAttribute("aria-busy", "true");
    report.textContent = "Processando…";
    try {
      report.textContent = await work();
    } catch (error) {
      report.textContent = error.message;
    } finally {
      busy = false;
      panel.removeAttribute("aria-busy");
    }
  }

  function selected() {
    return [...panel.querySelectorAll('[name="selected[]"]:checked')].map((box) => box.closest("tr"));
  }

  panel.querySelector("#rak-select-all")?.addEventListener("change", (event) => {
    for (const box of panel.querySelectorAll('[name="selected[]"]')) box.checked = event.target.checked;
  });
  panel.querySelector("#rak-export")?.addEventListener("submit", (event) => {
    if (event.submitter?.value === "all" || selected().length) return;
    event.preventDefault();
    feedback.textContent = "Selecione pelo menos um participante.";
  });
  panel.addEventListener("click", (event) => {
    const button = event.target.closest("button");
    if (!button) return;
    if (button.hasAttribute("data-close")) {
      dialog.close();
      return;
    }
    const row = button.closest("tr");
    if (button.hasAttribute("data-save")) {
      void run(async () => {
        await save(row, Object.fromEntries(["bib", "documentStatus", "pickupStatus", "documentReason"].map((name) => [name, row.querySelector('[name="' + name + '"]').value])));
        return "Alterações salvas.";
      });
    }
    if (button.matches("[data-detail], [data-view], [data-edit]")) {
      void run(async () => {
        activeRow = row;
        await detail(row, button.hasAttribute("data-edit") ? "edit" : button.hasAttribute("data-view") ? "view" : "");
        dialog.showModal();
        return "";
      });
    }
    if (button.dataset.batch) {
      const rows = selected();
      if (!rows.length) {
        feedback.textContent = "Selecione pelo menos um participante.";
        return;
      }
      if (!window.confirm("Aplicar a alteração a " + rows.length + " participantes selecionados?")) return;
      void run(async () => {
        const failures = [];
        for (const current of rows) {
          try {
            await save(current, { mode: button.dataset.batch, pickupStatus: panel.querySelector('[name="batchPickup"]').value });
          } catch (error) {
            failures.push(current.querySelector("strong").textContent + " — " + error.message);
          }
        }
        return (rows.length - failures.length) + " atualizados. " + failures.join(" · ");
      });
    }
  });

  dialog.addEventListener("change", (event) => {
    const form = event.target.closest("[data-request-edit]");
    if (!form) return;
    configureEdit(form);
    if (["modality", "appai_kit", "oficial_kitType"].includes(event.target.name)) {
      const confirmation = form.elements.confirmDifference;
      form.querySelector("[data-confirm-difference]").hidden = confirmation.disabled = true;
      confirmation.checked = false;
      form.querySelector("[data-edit-status]").textContent = "";
    }
  });
  dialog.addEventListener("submit", (event) => {
    if (event.target.matches('[data-rak-confirm]') && !window.confirm(event.target.dataset.rakConfirm)) { event.preventDefault(); return; }
    if (event.target.matches("[data-request-edit]")) {
      event.preventDefault();
      const form = event.target;
      const values = Object.fromEntries(new window.FormData(form));
      void run(async () => {
        try {
          await request("edit", activeRow, { ...values, version: form.dataset.version });
        } catch (error) {
          if (error.confirmDifference) {
            const confirmation = form.elements.confirmDifference;
            form.querySelector("[data-confirm-difference]").hidden = confirmation.disabled = false;
            confirmation.focus();
          }
          throw error;
        }
        window.location.reload();
        return "Edição salva.";
      }, form.querySelector("[data-edit-status]"));
      return;
    }
    if (!event.target.matches("[data-review]")) return;
    event.preventDefault();
    const values = Object.fromEntries(new window.FormData(event.target, event.submitter));
    const status = document.createElement("p");
    status.setAttribute("role", "status");
    event.target.append(status);
    void run(async () => {
      await save(activeRow, { ...values, mode: "review" });
      await detail(activeRow);
      const confirmation = document.createElement("p");
      confirmation.setAttribute("role", "status");
      confirmation.textContent = "Análise registrada.";
      content.prepend(confirmation);
      return "";
    }, status);
  });
})();
