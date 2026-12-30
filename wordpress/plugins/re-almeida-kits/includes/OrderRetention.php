<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class OrderRetention {
    private const AUDIT = 'rak_removal_audit_';
    private const DISCARDED = 'rak_discarded_order_';
    private static array $orderEvents = [];
    private static array $accountEvents = [];
    private static array $privacyEvents = [];

    public static function boot(): void {
        // Core has no pre-delete-user filter. Abort before any deletion callback changes data.
        add_action('delete_user', [self::class, 'beforeAccount'], PHP_INT_MIN);
        add_action('wpmu_delete_user', [self::class, 'beforeAccount'], PHP_INT_MIN);
        add_action('deleted_user', [self::class, 'afterAccount']);

        add_action('woocommerce_before_trash_order', static fn($id, $order) => self::beforeOrder($order, 'trash'), PHP_INT_MIN, 2);
        add_action('woocommerce_before_delete_order', static fn($id, $order) => self::beforeOrder($order, 'delete'), PHP_INT_MIN, 2);
        add_action('woocommerce_trash_order', static fn($id) => self::afterOrder($id, 'trash'));
        add_action('woocommerce_delete_order', static fn($id) => self::afterOrder($id, 'delete'));
        add_filter('pre_trash_post', static fn($result, $post) => self::beforePost($result, $post, 'trash'), PHP_INT_MIN, 2);
        add_filter('pre_delete_post', static fn($result, $post) => self::beforePost($result, $post, 'delete'), PHP_INT_MIN, 2);
        add_action('trashed_post', static fn($id) => self::afterOrder($id, 'trash'));
        add_action('deleted_post', static fn($id) => self::afterOrder($id, 'delete'));

        add_filter('woocommerce_privacy_erase_order_personal_data', static function ($erase, $order) {
            return $erase && !self::linkedObligation($order);
        }, 10, 2);
        add_filter('woocommerce_privacy_remove_order_personal_data_props', [self::class, 'privacyProps'], 10, 2);
        add_action('woocommerce_privacy_remove_order_personal_data', [self::class, 'afterPrivacy']);
    }

    private static function linked(int $order): ?object {
        if (!KitOrderRepository::ready()) return null;
        global $wpdb;
        $table = Accounts::table('requests');
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE order_id=%d", $order));
    }

    private static function accountOrders(int $user): array {
        global $wpdb;
        $table = Accounts::table('requests');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE owner_id=%d AND order_id IS NOT NULL", $user), OBJECT_K);
        // Also protect orders assigned to this account when their request has a different owner.
        $orders = wc_get_orders(['customer_id' => $user, 'type' => 'shop_order', 'return' => 'ids',
            'status' => [...array_keys(wc_get_order_statuses()), 'trash'], 'limit' => -1]);
        foreach (array_diff($orders, array_column($rows, 'order_id')) as $id) {
            $row = self::linked((int) $id);
            if ($row) $rows[$row->id] = $row;
        }
        return $rows;
    }

    private static function status(\WC_Order $order): string {
        $status = $order->get_status();
        return $status === 'trash' ? preg_replace('/^wc-/', '', (string) $order->get_meta('_wp_trash_meta_status')) : $status;
    }

    private static function inPayment(\WC_Order $order): bool {
        if ($order->get_meta('_rak_payment_updating') || $order->get_meta('_rak_payment_conflict')) return true;
        $status = self::status($order);
        if ($order->get_date_paid()) return false;
        return in_array($status, ['on-hold', 'processing'], true) ||
            ($status === 'pending' && (PaymentLifecycle::attempted($order) || $order->get_transaction_id() || $order->get_payment_method()));
    }

    public static function discardedUnpaid(\WC_Order $order): bool {
        $status = self::status($order);
        return !$order->get_date_paid() && !in_array($status, ['processing', 'completed', 'refunded'], true) &&
            !self::inPayment($order) && (!$order->get_transaction_id() || in_array($status, ['cancelled', 'failed'], true));
    }

    public static function wasDiscardedUnpaid(int $order, int $request): bool {
        $event = get_option(self::DISCARDED . $order);
        return is_array($event) && (int) $event['request'] === $request && $event['unpaid'];
    }

    public static function closeReviewed(int $request, bool $apply = false) {
        if (!defined('WP_CLI') || !WP_CLI || !current_user_can('manage_options') || !current_user_can(RequestOperations::CAPABILITY)) {
            return Identity::error('Regularização restrita ao administrador pelo WP-CLI.', 403);
        }
        $reviewed = [11 => 87, 12 => 89, 13 => 94, 14 => 95, 15 => 109, 16 => 110, 19 => 116];
        if (!isset($reviewed[$request])) return Identity::error('Solicitação fora da revisão autorizada.');
        return Accounts::locked('request_ops_' . $request, static function () use ($request, $reviewed, $apply) {
            $row = KitOrderRepository::get($request);
            $order = $row ? RequestQueue::order($row) : null;
            if (!$order || $order->get_id() !== $reviewed[$request] ||
                (int) $order->get_customer_id() !== (int) $row->owner_id || !get_userdata((int) $row->owner_id) ||
                (int) $order->get_meta('_rak_request_id') !== $request || self::inPayment($order)) {
                return Identity::error('O vínculo ou a situação financeira mudou. Confira no WooCommerce.', 409);
            }
            $unpaid = $request !== 19;
            if ($unpaid) {
                if (!$order->has_status('trash') || !self::discardedUnpaid($order) || $order->get_payment_method() ||
                    $order->get_transaction_id() || $order->get_meta('_Mercado_Pago_Payment_IDs') ||
                    (float) $order->get_total_refunded() > 0) return Identity::error('O descarte sem pagamento não pôde ser confirmado.', 409);
            } else {
                $confirmedRefund = 0.0;
                foreach ($order->get_refunds() as $refund) {
                    if ($refund->get_refunded_payment()) $confirmedRefund += (float) $refund->get_amount();
                }
                if (!$order->has_status('refunded') || !$order->get_date_paid() ||
                    (float) $order->get_total() <= 0 || wc_add_number_precision($confirmedRefund) < wc_add_number_precision((float) $order->get_total())) {
                    return Identity::error('O reembolso integral confirmado pelo meio de pagamento não consta no pedido.', 409);
                }
            }
            $lines = RequestOperations::lines($row, json_decode($row->snapshot, true) ?: []);
            if (!$lines) return Identity::error('Solicitação sem inscrições para conferir.', 409);
            $pending = [];
            foreach ($lines as $index => $line) {
                $voucher = VoucherRepository::get($request, $index);
                if (RequestFinance::open($line) || ($line['pickupStatus'] ?? '') === 'collected' ||
                    in_array($voucher->state ?? '', ['used', 'released'], true)) {
                    return Identity::error('Há uma pendência operacional ou voucher. Faça a análise individual.', 409);
                }
                if (empty($line['cancelled'])) $pending[] = $index;
            }
            $reason = $unpaid ? 'Descarte de pedido sem pagamento confirmado em revisão administrativa.' :
                'Reembolso integral confirmado em revisão administrativa.';
            if (!$apply) return ['request' => $request, 'lines' => count($pending), 'reason' => $reason];
            global $wpdb;
            $state = RequestOperations::read($row);
            foreach ($pending as $index) {
                $state['version']++;
                $state['lines'][$index]['cancelled'] = true;
                $state['audit'][] = self::event(['line' => $index, 'type' => 'registration_cancelled', 'reason' => $reason,
                    'before' => ['cancelled' => false], 'after' => ['cancelled' => true]]);
            }
            if ($pending && !update_user_meta((int) $row->owner_id, '_rak_request_ops_' . $request, wp_slash($state))) {
                return Identity::error('Falha ao registrar o encerramento operacional.', 503);
            }
            $option = 'rak_link_issue_' . $request;
            $issue = get_option($option, []);
            if (!empty($issue['notification'])) {
                $wpdb->update(Accounts::table('notifications'), ['status' => 'suppressed', 'result' => $reason],
                    ['id' => (int) $issue['notification'], 'request_id' => $request, 'status' => 'pending']);
            }
            if ($issue) delete_option($option);
            return ['request' => $request, 'lines' => count($pending), 'reason' => $reason];
        });
    }

    private static function obligation(object $row, \WC_Order $order): string {
        if (self::inPayment($order)) return 'pagamento em processamento ou conciliação';
        $status = self::status($order);
        $refunded = (float) $order->get_total_refunded();
        if ($status === 'refunded' || ($refunded > 0 && $refunded >= (float) $order->get_total())) return '';
        if (!$order->get_date_paid() && $status !== 'completed') return '';
        $snapshot = json_decode($row->snapshot, true) ?: [];
        $lines = RequestOperations::lines($row, $snapshot);
        if (!$lines) return 'pedido pago com retirada a conferir';
        foreach ($lines as $line) {
            if (($line['pickupStatus'] ?? '') !== 'collected') return 'retirada pendente';
        }
        return '';
    }

    private static function linkedObligation(\WC_Order $order): string {
        $row = self::linked($order->get_id());
        return $row ? self::obligation($row, $order) : '';
    }

    private static function event(array $data): array {
        return $data + ['actor' => get_current_user_id(), 'at' => gmdate('c')];
    }

    private static function log(array $event): void {
        if (!add_option(self::AUDIT . wp_generate_uuid4(), $event, '', false) && function_exists('wc_get_logger')) {
            wc_get_logger()->warning(wp_json_encode($event), ['source' => 'rak-order-retention']);
        }
    }

    private static function block(string $action, array $reasons, array $event): void {
        self::log(self::event(['action' => $action, 'result' => 'blocked', 'orders' => array_keys($reasons), 'reasons' => $reasons] + $event));
        $details = [];
        foreach ($reasons as $id => $reason) $details[] = '#' . $id . ' (' . $reason . ')';
        wp_die(esc_html('Operação bloqueada. Resolva as pendências antes de continuar. Pedidos: ' . implode(', ', $details) . '.'),
            'Operação bloqueada — Re Almeida Kits', ['response' => 409, 'back_link' => true]);
    }

    public static function beforeAccount(int $user): void {
        if (!KitOrderRepository::ready() || !function_exists('wc_get_order')) return;
        $orders = $reasons = [];
        foreach (self::accountOrders($user) as $row) {
            $id = (int) $row->order_id;
            $orders[] = $id;
            $order = wc_get_order($id);
            if ($order instanceof \WC_Order && ($reason = self::obligation($row, $order)) !== '') $reasons[$id] = $reason;
        }
        if ($reasons) self::block('account_delete', $reasons, ['account' => $user]);
        if ($orders) self::$accountEvents[$user] = self::event(['action' => 'account_delete', 'account' => $user, 'orders' => $orders]);
    }

    public static function afterAccount(int $user): void {
        if (!isset(self::$accountEvents[$user])) return;
        self::log(self::$accountEvents[$user] + ['result' => 'completed']);
        unset(self::$accountEvents[$user]);
    }

    private static function beforePost($result, \WP_Post $post, string $action) {
        if ($result === null && $post->post_type === 'shop_order' && function_exists('wc_get_order')) {
            self::beforeOrder(wc_get_order($post->ID), $action);
        }
        return $result;
    }

    private static function beforeOrder($order, string $action): void {
        if (!$order instanceof \WC_Order) return;
        $id = $order->get_id();
        $row = self::linked($id);
        if (!$row) return;
        // Destructive operations must use the stored financial state, even if the caller edited the object.
        $order = new \WC_Order($id);
        $event = ['action' => 'order_' . $action, 'order' => $id, 'request' => (int) $row->id];
        $reason = self::obligation($row, $order);
        if ($reason !== '') self::block($event['action'], [$id => $reason], $event);
        self::$orderEvents[$action][$id] ??= self::event($event + ['unpaid' => self::discardedUnpaid($order)]);
    }

    private static function afterOrder(int $id, string $action): void {
        $event = self::$orderEvents[$action][$id] ?? null;
        if (!$event) return;
        unset(self::$orderEvents[$action][$id]);
        $event += ['result' => 'completed'];
        self::log($event);
        if ($action === 'delete' && $event['unpaid']) add_option(self::DISCARDED . $id, $event, '', false);
    }

    public static function privacyProps(array $props, \WC_Order $order): array {
        $row = self::linked($order->get_id());
        if (!$row) return $props;
        $reason = self::obligation($row, $order);
        if ($reason !== '') unset($props['customer_id'], $props['transaction_id']);
        self::$privacyEvents[$order->get_id()] = self::event([
            'action' => 'order_anonymize', 'order' => $order->get_id(), 'request' => (int) $row->id,
            'operational_identifiers_retained' => $reason !== '',
        ]);
        return $props;
    }

    public static function afterPrivacy(\WC_Order $order): void {
        $id = $order->get_id();
        if (!isset(self::$privacyEvents[$id])) return;
        self::log(self::$privacyEvents[$id] + ['result' => 'completed']);
        unset(self::$privacyEvents[$id]);
    }
}
