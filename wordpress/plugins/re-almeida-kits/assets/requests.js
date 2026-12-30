(() => {
  const panel = document.querySelector(".rak-operations");
  if (!panel) return;
  const feedback = panel.querySelector("#rak-feedback");
  const dialog = panel.querySelector("#rak-detail");
  const content = dialog.querySelector("[data-content]");
  const detailStatus = dialog.querySelector("[data-detail-status]");
  let activeRow;
  let detailVersion;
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

  async function save(row, values, reportResult = false) {
    const result = await request("save", row, values);
    updateVersion(row, result.version);
    const current = [...panel.querySelectorAll("tr[data-request]")].find((candidate) =>
      candidate.dataset.request === row.dataset.request && candidate.dataset.line === (values.line ?? row.dataset.line));
    const documentStatus = current?.querySelector('[name="documentStatus"]');
    const pickupStatus = current?.querySelector('[name="pickupStatus"]');
    if (documentStatus) documentStatus.value = result.documentStatus;
    if (pickupStatus) {
      pickupStatus.value = result.pickupStatus;
      pickupStatus.dataset.saved = result.pickupStatus;
    }
    const voucher = current?.querySelector(".rak-voucher");
    if (voucher) {
      voucher.dataset.state = result.voucherState;
      voucher.textContent = result.voucherLabel;
      const reason = current.querySelector(".rak-voucher + details small");
      if (reason) reason.textContent = result.voucherReason;
    }
    return reportResult ? result : result.version;
  }

  async function detail(row, mode = "") {
    const result = await request("detail", row, { mode });
    detailVersion = result.version;
    content.innerHTML = result.html;
    const form = content.querySelector("[data-request-edit]");
    if (form) {
      form.dataset.version = result.version;
      configureEdit(form);
    }
  }

  async function openDetail(row, mode, confirmation = "") {
    activeRow = row;
    await detail(row, mode);
    detailStatus.textContent = confirmation;
    dialog.scrollTop = 0;
    dialog.showModal();
    return "";
  }

  const reopenKey = "rak-edited-request:" + window.location.search;
  const editedRequest = window.sessionStorage.getItem(reopenKey);
  if (editedRequest) {
    window.sessionStorage.removeItem(reopenKey);
    void run(() => openDetail({ dataset: JSON.parse(editedRequest) }, "view", "Edição salva."));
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
    const details = form.querySelector("[data-additional-pickup-details]");
    if (details) {
      form.querySelector("[data-additional-pickup]").hidden = mode !== "oficial";
      form.elements.additionalPickup.disabled = mode !== "oficial";
      const show = mode === "oficial" && form.elements.additionalPickup.value === "yes";
      details.hidden = !show;
      form.elements.additionalPickupDetails.disabled = !show;
      form.elements.additionalPickupDetails.required = show;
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

  const selectAll = panel.querySelector("#rak-select-all");
  const selectionCount = panel.querySelector("[data-selection-count]");
  const boxes = [...panel.querySelectorAll('[name="selected[]"]')];
  function syncSelection() {
    const count = boxes.filter((box) => box.checked).length;
    if (selectAll) {
      selectAll.checked = count === boxes.length;
      selectAll.indeterminate = count > 0 && count < boxes.length;
    }
    if (selectionCount) selectionCount.textContent = count + " selecionados nesta página";
    for (const button of panel.querySelectorAll("[data-selection]")) button.disabled = count === 0;
    const preparation = panel.querySelector('[name="batchPickup"]');
    if (preparation) preparation.disabled = count === 0;
  }
  selectAll?.addEventListener("change", () => {
    for (const box of boxes) box.checked = selectAll.checked;
    syncSelection();
  });
  panel.addEventListener("change", (event) => {
    if (event.target.matches('[name="selected[]"]')) syncSelection();
  });
  window.addEventListener("pageshow", syncSelection);
  syncSelection();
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
        const fields = ["bib", "documentStatus", "pickupStatus", "documentReason"]
          .map((name) => row.querySelector('[name="' + name + '"]'))
          .filter(Boolean);
        const values = Object.fromEntries(fields.map((field) => [field.name, field.value]));
        const pickup = row.querySelector('[name="pickupStatus"]');
        const savedPickup = pickup?.dataset.saved ?? [...(pickup?.options ?? [])].find((option) => option.defaultSelected)?.value;
        if (pickup?.value === "ready" && savedPickup !== "ready" && !row.querySelector('option[value="collected"]')) {
          const bib = values.bib?.trim();
          if (!bib) return "Informe o número de peito antes de liberar o kit.";
          if (!window.confirm("Liberar o kit com o número de peito " + bib + "?")) return "Liberação não confirmada.";
          values.confirmed = "yes";
        }
        const result = await save(row, values, true);
        return result.releaseMessage || "Alterações salvas.";
      });
    }
    if (button.matches("[data-view], [data-edit]")) {
      void run(() => openDetail(row, button.hasAttribute("data-edit") ? "edit" : "view"));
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
        const { request: requestId, line } = activeRow.dataset;
        window.sessionStorage.setItem(reopenKey, JSON.stringify({ request: requestId, line }));
        window.location.reload();
        return "Edição salva.";
      }, form.querySelector("[data-edit-status]"));
      return;
    }
    if (!event.target.matches("[data-review]")) return;
    event.preventDefault();
    const form = event.target;
    const values = Object.fromEntries(new window.FormData(form, event.submitter));
    const status = form.querySelector('[role="status"]') ?? document.createElement("p");
    status.setAttribute("role", "status");
    form.append(status);
    void run(async () => {
      detailVersion = await save(activeRow, { ...values, line: form.dataset.line, version: detailVersion, mode: "review" });
      const scrollTop = dialog.scrollTop;
      try {
        await detail(activeRow, "view");
      } catch {
        return "Análise registrada. Reabra os detalhes para atualizar a tela.";
      }
      const updated = [...content.querySelectorAll("[data-review]")].find((candidate) =>
        candidate.dataset.line === form.dataset.line && candidate.elements.document.value === values.document);
      (updated ?? content).append(status);
      dialog.scrollTop = scrollTop;
      updated?.querySelector('[value="' + values.decision + '"]')?.focus({ preventScroll: true });
      return "Análise registrada.";
    }, status);
  });
})();
