<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class OrderItemCancellation {
    private const ACTION = 'rak_cancel_order_registration';

    public static function boot(): void {
        add_filter('woocommerce_hidden_order_itemmeta', static fn(array $keys): array => array_merge($keys, [
            '_rak_participant_id', '_rak_race_id', '_rak_modality', '_rak_registration',
            '_rak_kitType', '_rak_size', '_rak_pickup', '_rak_baseCents', '_rak_additionalCents',
        ]));
        add_action('woocommerce_after_order_itemmeta', [self::class, 'render'], 10, 2);
        add_action('wp_ajax_' . self::ACTION, [self::class, 'submit']);
        add_action('admin_enqueue_scripts', static function (): void {
            $screen = get_current_screen();
            if (!in_array($screen?->id, ['shop_order', 'woocommerce_page_wc-orders'], true)) return;
            wp_enqueue_script(self::ACTION, plugins_url('assets/order-item-cancellation.js', FILE), [], VERSION, true);
        });
    }

    private static function authorized(int $orderId): bool {
        return $orderId > 0 && current_user_can('edit_shop_orders') && current_user_can('edit_shop_order', $orderId);
    }

    private static function request(\WC_Order $order): ?object {
        if (!KitOrderRepository::ready()) return null;
        $row = KitOrderRepository::get((int) $order->get_meta('_rak_request_id'));
        return $row && (int) $row->order_id === $order->get_id() && (int) $row->owner_id === $order->get_customer_id() ? $row : null;
    }

    private static function matches(\WC_Order_Item_Product $item, array $line): bool {
        return (int) $item->get_meta('_rak_participant_id') > 0 &&
            (int) $item->get_meta('_rak_participant_id') === (int) ($line['participantId'] ?? 0) &&
            (string) $item->get_meta('_rak_race_id') === (string) ($line['raceId'] ?? '');
    }

    private static function index(\WC_Order $order, \WC_Order_Item_Product $item, array $snapshot): ?int {
        $lines = array_filter($snapshot['lines'] ?? [], static fn(array $line): bool => self::matches($item, $line));
        if (count($lines) !== 1) return null;
        $index = array_key_first($lines);
        $items = array_filter($order->get_items(), static fn($candidate): bool =>
            $candidate instanceof \WC_Order_Item_Product && self::matches($candidate, $lines[$index]));
        return count($items) === 1 && isset($items[$item->get_id()]) ? $index : null;
    }

    private static function unavailable(\WC_Order $order, object $row, int $index, array $line): string {
        if (($line['pickupStatus'] ?? '') === 'collected' || VoucherRepository::get((int) $row->id, $index)?->state === 'used') {
            return 'O kit já foi retirado.';
        }
        if (RequestOperations::cancelled($line, $order)) return 'Esta inscrição já está cancelada.';
        if ($order->has_status(['refunded', 'failed', 'trash']) || RequestQueue::fullyRefunded($order)) {
            return 'O pedido está encerrado.';
        }
        return '';
    }

    public static function render(int $itemId, $item): void {
        if (!is_admin() || !$item instanceof \WC_Order_Item_Product || !self::authorized($item->get_order_id())) return;
        $order = $item->get_order();
        if (!$order instanceof \WC_Order || !($row = self::request($order))) return;
        $snapshot = json_decode($row->snapshot, true) ?: [];
        $index = self::index($order, $item, $snapshot);
        if ($index === null) return;
        $line = RequestOperations::line($row, $snapshot, $index);
        [$person, $selection] = RequestQueue::item($snapshot, $line);
        $appai = $line['modality'] === 'appai';
        $kit = RequestExport::shirtOrChip(['line' => $line, 'item' => $selection]);
        $voucher = VoucherRepository::get((int) $row->id, $index);
        $cancelled = RequestOperations::cancelled($line, $order);
        $status = $voucher?->state === 'used' ? 'Retirada realizada' :
            (RequestOperations::PICKUP[$line['pickupStatus'] ?? ''] ?? '');
        $additional = $line + $selection;
        $fields = [
            'Participante' => $person['name'] ?? $line['participant'] ?? '',
            'CPF' => $person['cpf'] ?? $line['cpf'] ?? '',
            'Corrida' => $line['race'] ?? '',
            'Modalidade' => RequestEdit::MODES[$line['modality']] ?? '',
            ($appai ? 'Matrícula' : 'Número de inscrição') => RequestQueue::registration($line, $selection),
            'Quilometragem' => $selection['distance'] ?? $line['distance'] ?? '',
            ($kit === 'CHIP' ? 'Kit' : 'Tamanho da camiseta') => $kit === 'CHIP' ? 'Somente número de peito' : $kit,
            'Número de peito' => $line['bib'] ?? '',
            'Local de retirada' => RequestQueue::pickupLocation(['line' => $line, 'item' => $selection]),
            'Itens adicionais' => ($additional['additionalPickup'] ?? '') === 'yes' ? ($additional['additionalPickupDetails'] ?? '') : '',
            'Situação' => $cancelled ? 'Cancelada' : $status,
            'Histórico de retirada' => $cancelled && ($voucher?->state === 'used' || ($line['pickupStatus'] ?? '') === 'collected') ? 'Retirada realizada' : '',
        ];
        echo '<ul>';
        foreach ($fields as $label => $value) {
            if ($value !== null && $value !== '') printf('<li><strong>%s:</strong> %s</li>', esc_html($label), esc_html((string) $value));
        }
        echo '</ul>';
        $blocked = self::unavailable($order, $row, $index, $line);
        if ($blocked !== '') {
            printf('<p>%s</p>', esc_html($blocked));
            return;
        }
        printf('<details data-rak-cancel-item data-order="%d" data-item="%d" data-nonce="%s"><summary>Cancelar inscrição</summary>',
            $order->get_id(), $itemId, esc_attr(wp_create_nonce(self::ACTION . '_' . $order->get_id() . '_' . $itemId)));
        printf('<p>%s</p>', esc_html(sprintf('Confirme o cancelamento de %s na corrida %s.', $fields['Participante'], $fields['Corrida'])));
        echo '<p><label>Motivo do cancelamento<br><textarea rows="3" maxlength="500"></textarea></label></p>';
        echo '<p><button type="button" class="button" data-rak-confirm-cancel>Confirmar cancelamento</button></p><p role="alert"></p></details>';
    }

    public static function cancel(int $orderId, int $itemId, string $reason) {
        if (!self::authorized($orderId)) return Identity::error('Acesso restrito à administração do pedido.', 403);
        if ($reason === '' || mb_strlen($reason) > 500) return Identity::error('Informe um motivo de até 500 caracteres.');
        $order = wc_get_order($orderId);
        $row = $order instanceof \WC_Order ? self::request($order) : null;
        if (!$row) return Identity::error('Solicitação vinculada não encontrada.', 404);
        return Accounts::locked('request_ops_' . $row->id, static function () use ($orderId, $itemId, $row, $reason) {
            $order = wc_get_order($orderId);
            $current = $order instanceof \WC_Order ? self::request($order) : null;
            $item = $current ? $order->get_item($itemId) : false;
            $snapshot = json_decode($current->snapshot ?? '', true) ?: [];
            $index = $item instanceof \WC_Order_Item_Product ? self::index($order, $item, $snapshot) : null;
            if (!$current || $current->id !== $row->id || $index === null) return Identity::error('Inscrição vinculada ao item não encontrada.', 404);
            $line = RequestOperations::line($current, $snapshot, $index);
            $blocked = self::unavailable($order, $current, $index, $line);
            if ($blocked !== '') return Identity::error($blocked, 409);
            $result = RequestOperations::cancelLocked($current, $index, $reason);
            if (is_wp_error($result)) return $result;
            $order->add_order_note(sprintf('Inscrição cancelada no item #%d (%s · %s). Motivo: %s',
                $itemId, $line['participant'], $line['race'], $reason), false, true);
            Vouchers::syncLocked($current, $index);
            return true;
        });
    }

    public static function submit(): void {
        $order = absint($_POST['order'] ?? 0);
        $item = absint($_POST['item'] ?? 0);
        check_ajax_referer(self::ACTION . "_{$order}_{$item}", 'nonce');
        $reason = is_string($_POST['reason'] ?? null) ? sanitize_text_field(wp_unslash($_POST['reason'])) : '';
        $result = self::cancel($order, $item, $reason);
        if (is_wp_error($result)) wp_send_json_error($result->get_error_message(), $result->get_error_data()['status'] ?? 400);
        wp_send_json_success();
    }
}
