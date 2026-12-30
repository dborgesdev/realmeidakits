document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-rak-confirm-cancel]');
    if (!button) return;

    const panel = button.closest('[data-rak-cancel-item]');
    const reason = panel.querySelector('textarea');
    const message = panel.querySelector('[role="alert"]');
    if (!reason.value.trim()) {
        message.textContent = 'Informe o motivo do cancelamento.';
        reason.focus();
        return;
    }

    button.disabled = true;
    message.textContent = 'Registrando o cancelamento…';
    try {
        const response = await window.fetch(window.ajaxurl, {
            method: 'POST',
            body: new window.URLSearchParams({
                action: 'rak_cancel_order_registration',
                order: panel.dataset.order,
                item: panel.dataset.item,
                nonce: panel.dataset.nonce,
                reason: reason.value,
            }),
        });
        const result = await response.json();
        if (result.success) {
            window.location.reload();
            return;
        }
        message.textContent = typeof result.data === 'string' ? result.data : 'Recarregue o pedido e tente novamente.';
    } catch {
        message.textContent = 'Não foi possível confirmar a operação. Recarregue o pedido e confira a situação.';
    }
    button.disabled = false;
});
