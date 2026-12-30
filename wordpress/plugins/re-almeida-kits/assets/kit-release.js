document.querySelectorAll("[data-rak-release-editor]").forEach((button) => {
  const editor = document.getElementById(button.getAttribute("aria-controls"));
  if (!editor) return;
  button.addEventListener("click", () => {
    const open = editor.hidden;
    editor.hidden = !open;
    button.setAttribute("aria-expanded", String(open));
    button.textContent = open ? "Fechar" : "Corrigir";
    button.setAttribute("aria-label", button.getAttribute("aria-label").replace(/^(Corrigir|Fechar)/, button.textContent));
  });
});
