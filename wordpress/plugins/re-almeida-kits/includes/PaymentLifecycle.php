<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class PaymentLifecycle {
    private const EXPIRY = '_rak_pay_by';
    private const ATTEMPT = '_rak_gateway_attempt';
    private const CRON = 'rak_expire_order';
    public const HOURS = 'rak_payment_hours';

    public static function gateway(string $method): string {
        return match ($method) {
            'pix' => defined('RAK_PIX_GATEWAY') ? RAK_PIX_GATEWAY : 'woo-mercado-pago-pix',
            'card' => defined('RAK_CARD_GATEWAY') ? RAK_CARD_GATEWAY : 'woo-mercado-pago-custom',
            default => '',
        };
    }

    public static function configured(string $method): bool {
        $gateway = self::gateway($method);
        $other = self::gateway($method === 'pix' ? 'card' : 'pix');
        if (!$gateway || $gateway === $other) return false;
        $gateways = WC()->payment_gateways()->payment_gateways();
        $instance = $gateways[$gateway] ?? null;
        if (($instance->enabled ?? '') !== 'yes') return false;
        if ($instance instanceof \MercadoPago\Woocommerce\Gateways\AbstractGateway) {
            return $instance->commission === 0.0 && $instance->discount === 0.0 &&
                $instance->get_option('currency_conversion', 'no') !== 'yes' && get_woocommerce_currency() === 'BRL';
        }
        return true;
    }

    public static function boot(): void {
        add_action(self::CRON, [self::class, 'expire']);
        add_filter('woocommerce_available_payment_gateways', static function (array $gateways): array {
            $id = absint(get_query_var('order-pay'));
            $order = $id ? wc_get_order($id) : false;
            $method = $order ? (string) $order->get_meta('_rak_payment_choice') : '';
            if (!$method) return $gateways;
            return array_intersect_key($gateways, [self::gateway($method) => true]);
        });
        add_action('rest_api_init', static function (): void {
            register_rest_route('re-almeida/v1', '/account/orders/(?P<id>[1-9][0-9]*)/cancel', [
                'methods' => 'POST', 'permission_callback' => [RequestDrafts::class, 'permission'],
                'callback' => static fn($request) => self::cancel((int) $request['id'], NativeSession::user($request), false),
            ]);
            register_rest_route('re-almeida/v1', '/account/orders/(?P<id>[1-9][0-9]*)/payment-status', [
                'methods' => 'POST', 'permission_callback' => [RequestDrafts::class, 'permission'],
                'callback' => static fn($request) => self::reconcile((int) $request['id'], NativeSession::user($request)),
            ]);
        });
    }

    public static function register(\WC_Order $order, string $method, array $lines): void {
        $deadline = time() + max(1, (int) get_option(self::HOURS, 24)) * HOUR_IN_SECONDS;
        foreach ($lines as $line) {
            $race = Repository::get((int) $line['raceId']);
            $end = !empty($race['closesAt']) ? strtotime($race['closesAt']) : false;
            if ($end) $deadline = min($deadline, $end);
        }
        $order->add_meta_data('_rak_payment_choice', $method, true);
        $order->add_meta_data(self::EXPIRY, $deadline, true);
    }

    public static function deadline(\WC_Order $order): int {
        return (int) $order->get_meta(self::EXPIRY);
    }

    public static function schedule(int $request, \WC_Order $order): void {
        $deadline = self::deadline($order);
        if ($deadline && !wp_next_scheduled(self::CRON, [$request])) wp_schedule_single_event($deadline, self::CRON, [$request]);
    }

    public static function cancellable(\WC_Order $order): bool {
        return self::deadline($order) > 0 && $order->has_status('pending') && !$order->get_date_paid() &&
            !$order->get_transaction_id() && !$order->get_meta('_rak_payment_updating') && !$order->get_payment_method() && !$order->get_meta(self::ATTEMPT) &&
            (float) $order->get_total_refunded() === 0.0;
    }

    public static function attempted(\WC_Order $order): bool {
        return (bool) $order->get_meta(self::ATTEMPT);
    }

    public static function canReconcile(\WC_Order $order): bool {
        $plugin = $GLOBALS['mercadopago'] ?? null;
        $metadata = $plugin->orderMetadata ?? null;
        if (!$metadata || !is_callable([$plugin->hooks->order ?? null, 'syncOrderStatus']) ||
            !$order->has_status(['pending', 'on-hold', 'failed']) || $order->get_date_paid() ||
            (float) $order->get_total_refunded() !== 0.0) return false;
        if (!in_array($order->get_payment_method(), [
            'woo-mercado-pago-pix', 'woo-mercado-pago-custom', 'woo-mercado-pago-basic', 'woo-mercado-pago-wallet-button',
        ], true)) return false;
        return (bool) ($metadata->getPaymentIds($order) || $metadata->getPreferenceIds($order) || $metadata->getPpOrderId($order));
    }

    public static function canCancel(\WC_Order $order): bool {
        if (self::cancellable($order)) return true;
        if (!self::canReconcile($order) || $order->get_meta('_rak_payment_updating')) return false;
        $metadata = $GLOBALS['mercadopago']->orderMetadata;
        // A hosted checkout preference can remain payable even when its current search is empty.
        return !$metadata->getPreferenceIds($order) &&
            in_array($order->get_payment_method(), ['woo-mercado-pago-custom', 'woo-mercado-pago-pix'], true);
    }

    private static function reconcile(int $request, int $owner) {
        $row = KitOrderRepository::get($request);
        if (!$row || $owner !== (int) $row->owner_id) return Identity::error('Pedido não encontrado.', 404);
        if (!AccountAuth::throttle('payment-status-' . $owner, 12, MINUTE_IN_SECONDS)) return Identity::error('Aguarde antes de consultar novamente.', 429);
        return RaceRegistrations::locked(static function () use ($row, $owner) {
            $order = RequestQueue::order($row);
            if (!$order || $owner !== (int) $order->get_customer_id()) return Identity::error('Pedido não encontrado.', 404);
            if (!self::canReconcile($order)) return Identity::error('Não há um pagamento disponível para consulta.', 409);
            try {
                $GLOBALS['mercadopago']->hooks->order->syncOrderStatus($order);
            } catch (\Exception $error) {
                return Identity::error('Não foi possível confirmar o estado do pagamento. Tente novamente em instantes.', 503);
            }
            $order = wc_get_order($order->get_id());
            if (!$order) return Identity::error('Pedido não encontrado.', 404);
            return ['receiptUrl' => $order->get_payment_method() === 'woo-mercado-pago-pix' &&
                $order->has_status(['pending', 'on-hold']) && !$order->get_date_paid() && !self::expired($order)
                ? $order->get_checkout_order_received_url() : null];
        });
    }

    public static function expired(\WC_Order $order): bool {
        $deadline = self::deadline($order);
        return $deadline > 0 && $deadline <= time();
    }

    public static function blocks(\WC_Order $order): bool {
        return $order->has_status(['pending', 'on-hold']) && !(self::expired($order) && self::cancellable($order)) &&
            (float) $order->get_total_refunded() === 0.0;
    }

    public static function begin(\WC_Order $order) {
        $method = (string) $order->get_meta('_rak_payment_choice');
        if (!$method) return true;
        $posted = $_POST['payment_method'] ?? '';
        $gateway = self::gateway($method);
        if (!self::configured($method) || !is_string($posted) || $posted !== $gateway ||
            !isset(WC()->payment_gateways()->get_available_payment_gateways()[$gateway])) {
            return Identity::error('A forma de pagamento não corresponde ao pedido.', 409);
        }
        if (self::expired($order) || !$order->has_status('pending') || $order->get_date_paid() ||
            $order->get_transaction_id() || $order->get_meta(self::ATTEMPT)) {
            return Identity::error('Há uma tentativa anterior ou o prazo terminou. Consulte Meus pedidos.', 409);
        }
        // A Pix QR can remain payable at the provider for up to seven days.
        $untilDeadline = static fn($minutes): int => max(
            (int) $minutes,
            (int) ceil((self::deadline($order) - time()) / MINUTE_IN_SECONDS),
            $gateway === 'woo-mercado-pago-pix' ? 8 * DAY_IN_SECONDS / MINUTE_IN_SECONDS : 0
        );
        add_filter('woocommerce_coupon_hold_minutes', $untilDeadline);
        try {
            $held = Coupons::holdForPayment($order);
        } finally {
            remove_filter('woocommerce_coupon_hold_minutes', $untilDeadline);
        }
        if (is_wp_error($held)) return $held;
        $order->update_meta_data(self::ATTEMPT, gmdate('c'));
        $order->save_meta_data();
        return true;
    }

    public static function expire(int $request): void {
        $result = self::cancel($request, null, true);
        if (is_wp_error($result) && $result->get_error_code() === 'rak_retry_expiry') {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::CRON, [$request]);
        }
    }

    private static function cancel(int $request, ?int $owner, bool $expiry) {
        $ran = false;
        $result = RaceRegistrations::locked(static function () use ($request, $owner, $expiry, &$ran) {
            $ran = true;
            $row = KitOrderRepository::get($request);
            if (!$row || ($owner !== null && $owner !== (int) $row->owner_id)) return Identity::error('Pedido não encontrado.', 404);
            $order = RequestQueue::order($row);
            if (!$order || (int) $order->get_customer_id() !== (int) $row->owner_id) return Identity::error('Pedido não encontrado.', 404);
            if ($order->has_status('cancelled')) return ['cancelled' => true];
            if ($expiry && !self::expired($order)) return true;
            if (!self::cancellable($order)) {
                $hooks = $GLOBALS['mercadopago']->hooks->order ?? null;
                $confirmed = false;
                if (self::canCancel($order) &&
                    is_callable([$hooks, 'reconcileUnpaidOrderCancellation'])) {
                    try {
                        $confirmed = $hooks->reconcileUnpaidOrderCancellation(true, $order);
                    } catch (\Exception $error) {
                        $confirmed = false;
                    }
                    $order = wc_get_order($order->get_id());
                    if (!$order) return Identity::error('Pedido não encontrado.', 404);
                    if ($order->has_status('cancelled')) {
                        if ($expiry) {
                            $order->update_meta_data('_rak_expired', 'yes');
                            $order->save_meta_data();
                        }
                        wc_release_coupons_for_order($order);
                        return ['cancelled' => true];
                    }
                }
                if (!$confirmed || !$order->has_status(['pending', 'on-hold', 'failed']) ||
                    $order->get_date_paid() || (float) $order->get_total_refunded() !== 0.0) {
                    if ($expiry && self::expired($order) && $order->has_status(['pending', 'on-hold'])) {
                        NotificationQueue::alert('expiry:' . $request, 'Prazo encerrado. Confirme se a tentativa no gateway ainda pode receber pagamento antes de cancelar.', $request);
                    }
                    return Identity::error('Este pedido exige conferência antes do cancelamento.', 409);
                }
            }
            if ($expiry) $order->update_meta_data('_rak_expired', 'yes');
            if (!$order->update_status('cancelled', $expiry ? 'Prazo de pagamento encerrado.' : 'Cancelado a pedido do titular.')) {
                return Identity::error('Não foi possível cancelar o pedido.', 503);
            }
            wc_release_coupons_for_order($order);
            return ['cancelled' => true];
        });
        return $expiry && !$ran ? new \WP_Error('rak_retry_expiry') : $result;
    }
}
