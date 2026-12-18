(() => {
  const dialog = document.getElementById("rak-order-groups");
  if (!dialog?.showModal) return;
  window.fetch(dialog.dataset.endpoint, { method: "POST", credentials: "same-origin", headers: { "X-WP-Nonce": dialog.dataset.nonce } })
    .then((response) => response.ok ? response.json() : null)
    .then((result) => {
      if (!result?.groups?.length) return;
      const list = dialog.querySelector("[data-groups]");
      for (const group of result.groups) {
        const item = document.createElement("li");
        const title = document.createElement("strong");
        title.textContent = group.race;
        const link = document.createElement("a");
        link.className = "button";
        link.href = group.url;
        link.target = "_blank";
        link.rel = "noopener noreferrer";
        link.textContent = "Entrar no grupo de WhatsApp";
        item.append(title, document.createElement("br"), link);
        list.append(item);
      }
      dialog.showModal();
    })
    .catch(() => {});
})();
