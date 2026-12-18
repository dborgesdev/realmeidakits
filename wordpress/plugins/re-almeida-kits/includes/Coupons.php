<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class Coupons {
    private const DISABLED = '_rak_coupon_disabled';

    public static function boot(): void {
        add_filter('woocommerce_coupon_is_valid', static fn($valid, $coupon) => $valid && !$coupon->get_meta(self::DISABLED), 10, 2);
        add_action('init', static function (): void {
            foreach (['pending', 'on-hold'] as $status) {
                $hook = 'woocommerce_order_status_' . $status;
                remove_action($hook, 'wc_update_coupon_usage_counts');
                add_action($hook, static function ($id): void {
                    $order = wc_get_order($id);
                    if (!$order || !$order->get_meta('_rak_request_id') || $order->get_date_paid()) wc_update_coupon_usage_counts($id);
                });
            }
        });
        add_action('admin_menu', static function (): void {
            if (self::allowed()) add_submenu_page('edit.php?post_type=corrida', 'Cupons de desconto', 'Cupons de desconto',
                'manage_woocommerce', 'rak-coupons', [self::class, 'screen']);
        });
        add_action('admin_post_rak_coupon_save', [self::class, 'save']);
    }

    public static function allowed(): bool {
        return class_exists('WC_Coupon') && current_user_can('manage_woocommerce') && current_user_can(RequestOperations::CAPABILITY);
    }

    private static function coupon(string $code) {
        if (!wc_coupons_enabled()) return Identity::error('Este cupom não está disponível.');
        $code = trim($code);
        if ($code === '' || strlen($code) > 100) return Identity::error('Cupom inválido.');
        $id = wc_get_coupon_id_by_code(wc_format_coupon_code($code));
        if (!$id) return Identity::error('Cupom inválido.');
        $coupon = new \WC_Coupon($id);
        if ($coupon->get_meta(self::DISABLED) || get_post_status($id) !== 'publish' ||
            !in_array($coupon->get_discount_type(), ['percent', 'fixed_cart'], true)) {
            return Identity::error('Este cupom não está disponível.');
        }
        $expiry = $coupon->get_date_expires();
        if ($expiry && $expiry->getTimestamp() < time()) {
            return Identity::error('Este cupom está vencido.');
        }
        return $coupon;
    }

    public static function quote(\WC_Order $order, int $subtotal, string $code) {
        $coupon = self::coupon($code);
        if (is_wp_error($coupon)) return $coupon;
        $discounts = new \WC_Discounts($order);
        // Unsaved WooCommerce line items all have ID zero. Give the quote distinct keys.
        $items = [];
        foreach (array_values($order->get_items()) as $key => $line) {
            $items[$key] = (object) [
                'key' => $key, 'object' => $line, 'product' => $line->get_product(),
                'quantity' => $line->get_quantity(), 'price' => wc_add_number_precision($line->get_subtotal()),
            ];
        }
        $discounts->set_items($items);
        $result = $discounts->apply_coupon($coupon);
        if (is_wp_error($result)) {
            $limit = $coupon->get_usage_limit();
            $used = $coupon->get_usage_count() + $coupon->get_data_store()->get_tentative_usage_count($coupon->get_id());
            return Identity::error($limit && $used >= $limit
                ? 'Este cupom atingiu o limite de utilizações.' : 'Este cupom não está disponível.');
        }
        $discount = (int) round(array_sum($discounts->get_discounts_by_coupon()) * 100);
        if ($discount <= 0 || $discount > $subtotal) return Identity::error('Este cupom não está disponível.');
        return ['code' => $coupon->get_code(), 'subtotal' => $subtotal, 'discount' => $discount, 'total' => $subtotal - $discount];
    }

    public static function apply(\WC_Order $order, string $code): true|\WP_Error {
        // WC_Order::apply_coupon normally records usage immediately on pending orders.
        $defer = static fn(array $statuses): array => [...$statuses, 'pending', 'on-hold'];
        add_filter('woocommerce_update_coupon_usage_invalid_statuses', $defer);
        try {
            $result = $order->apply_coupon($code);
            return is_wp_error($result) ? Identity::error('Este cupom não está disponível. Confira o código e tente novamente.', 409) : true;
        } finally {
            remove_filter('woocommerce_update_coupon_usage_invalid_statuses', $defer);
        }
    }

    public static function holdForPayment(\WC_Order $order): true|\WP_Error {
        $codes = $order->get_coupon_codes();
        if (!$codes) return true;
        $code = $codes[0];
        return Accounts::locked('coupon_order_' . $order->get_id(), static function () use ($order, $code) {
            $order = wc_get_order($order->get_id());
            if (!$order) return Identity::error('Pedido indisponível.', 409);
            $coupon = new \WC_Coupon($code);
            if (!$coupon->get_id()) return Identity::error('Este cupom não está disponível.');
            if ($order->get_data_store()->get_recorded_coupon_usage_counts($order)) return true;
            $store = $order->get_data_store();
            $id = $coupon->get_id();
            $active = static fn($key): bool => is_string($key) && preg_match('/^_(?:coupon_held|maybe_used_by)_(\d+)_/', $key, $parts)
                && (int) $parts[1] > time() && metadata_exists('post', $id, $key);
            $global = $coupon->get_usage_limit() > 0;
            $perCustomer = $coupon->get_usage_limit_per_user() > 0;
            if ((!$global || $active($store->get_coupon_held_keys($order, $id))) &&
                (!$perCustomer || $active($store->get_coupon_held_keys_for_users($order, $id))) &&
                ($global || $perCustomer)) return true;

            wc_release_coupons_for_order($order);
            $available = self::coupon($code);
            if (is_wp_error($available)) return $available;
            $valid = (new \WC_Discounts($order))->is_coupon_valid($available);
            if (is_wp_error($valid)) {
                $used = $coupon->get_usage_count() + $coupon->get_data_store()->get_tentative_usage_count($id);
                return Identity::error($coupon->get_usage_limit() && $used >= $coupon->get_usage_limit()
                    ? 'Este cupom atingiu o limite de utilizações.' : 'Este cupom não está disponível.', 409);
            }
            $couponStore = $available->get_data_store();
            if ($global) {
                $held = $couponStore->check_and_hold_coupon($available);
                if ($held === 0) return Identity::error('Este cupom atingiu o limite de utilizações.', 409);
                if (!is_string($held)) return Identity::error('Não foi possível reservar o cupom. Tente novamente.', 503);
                $store->set_coupon_held_keys($order, [$id => $held], []);
                $order->save_meta_data();
            }
            if ($perCustomer) {
                $owner = $order->get_customer_id();
                $emails = [sanitize_email($order->get_billing_email())];
                if ($owner) $emails[] = sanitize_email(get_userdata($owner)->user_email ?? '');
                $aliases = array_unique(array_filter([$owner, ...$emails]));
                $held = $couponStore->check_and_hold_coupon_for_user($available, $aliases, $owner ?: $emails[0]);
                if (!is_string($held)) {
                    wc_release_coupons_for_order($order);
                    return Identity::error('Este cupom não está disponível para esta conta.', 409);
                }
                $store->set_coupon_held_keys($order, [], [$id => $held]);
                $order->save_meta_data();
            }
            return true;
        });
    }

    public static function url(): string {
        return admin_url('edit.php?post_type=corrida&page=rak-coupons');
    }

    private static function authorize(): void {
        if (!self::allowed()) wp_die('Acesso restrito.', '', ['response' => 403]);
    }

    public static function screen(): void {
        self::authorize();
        $ids = get_posts(['post_type' => 'shop_coupon', 'post_status' => 'publish', 'numberposts' => -1,
            'meta_key' => '_rak_coupon', 'fields' => 'ids']);
        echo '<div class="wrap"><h1>Cupons de desconto</h1><p>Os cupons se aplicam aos serviços de retirada, com um cupom por pedido.</p>';
        if (isset($_GET['saved'])) echo '<p role="status">Alteração salva.</p>';
        if (current_user_can('edit_shop_coupons')) {
            printf('<p><a class="button" href="%s">Ver todos os cupons no WooCommerce</a></p>',
                esc_url(admin_url('edit.php?post_type=shop_coupon')));
        }
        self::form(new \WC_Coupon());
        foreach ($ids as $id) self::form(new \WC_Coupon($id));
        echo '</div>';
    }

    private static function form(\WC_Coupon $coupon): void {
        $id = $coupon->get_id();
        $date = $coupon->get_date_expires();
        $limit = $coupon->get_usage_limit();
        $used = $coupon->get_usage_count();
        $active = !$coupon->get_meta(self::DISABLED);
        $state = !$active ? 'Inativo' : ($date && $date->getTimestamp() < time() ? 'Expirado' : ($limit && $used >= $limit ? 'Esgotado' : 'Ativo'));
        printf('<form class="card" method="post" action="%s"><h2>%s</h2><input type="hidden" name="action" value="rak_coupon_save"><input type="hidden" name="id" value="%d">',
            esc_url(admin_url('admin-post.php')), esc_html($id ? $coupon->get_code() : 'Criar cupom'), $id);
        wp_nonce_field('rak_coupon_' . $id);
        if ($id) printf('<p>%s · %d utilizações · %s restantes · %s</p>', esc_html($state), $used,
            $limit ? (string) max(0, $limit - $used) : '∞', $date ? esc_html(wp_date('d/m/Y', $date->getTimestamp())) : 'Sem validade');
        printf('<p><label>Código <input name="code" required maxlength="100" value="%s" %s></label></p>', esc_attr($coupon->get_code()), ($used || $coupon->get_meta('_rak_coupon_order')) ? 'readonly' : '');
        printf('<p><label>Tipo <select name="type"><option value="percent" %s>Percentual</option><option value="fixed_cart" %s>Valor fixo</option></select></label> <label>Valor <input name="amount" inputmode="decimal" required value="%s"></label></p>',
            selected($coupon->get_discount_type(), 'percent', false), selected($coupon->get_discount_type(), 'fixed_cart', false), esc_attr($coupon->get_amount()));
        printf('<p><label>Máximo de utilizações <input name="limit" type="number" min="1" value="%s" %s></label> <label><input type="checkbox" name="unlimited" %s onchange="this.form.elements.limit.disabled=this.checked"> Quantidade ilimitada</label></p>',
            $limit ?: '', disabled(!$limit, true, false), checked(!$limit, true, false));
        printf('<p><label>Validade <input name="expires" type="date" value="%s" %s></label> <label><input type="checkbox" name="no_expiry" %s onchange="this.form.elements.expires.disabled=this.checked"> Sem data de validade</label></p>',
            $date ? esc_attr(wp_date('Y-m-d', $date->getTimestamp())) : '', disabled(!$date, true, false), checked(!$date, true, false));
        printf('<p><label><input type="checkbox" name="active" %s> Ativo</label></p><button class="button button-primary">Salvar cupom</button>', checked($active, true, false));
        if ($id && !$used && !$coupon->get_meta('_rak_coupon_order')) echo ' <button class="button" name="delete" value="1" formnovalidate>Excluir cupom sem utilização</button>';
        echo '</form>';
    }

    public static function save(): void {
        self::authorize();
        $id = absint($_POST['id'] ?? 0);
        check_admin_referer('rak_coupon_' . $id);
        $value = static fn($key) => is_string($_POST[$key] ?? null) ? trim(wp_unslash($_POST[$key])) : '';
        $result = RaceRegistrations::locked(static function () use ($id, $value) {
            $coupon = new \WC_Coupon($id);
            if ($id && (!$coupon->get_id() || !$coupon->get_meta('_rak_coupon'))) return Identity::error('Cupom não encontrado.', 404);
            if (isset($_POST['delete'])) {
                if (!$id || $coupon->get_usage_count() || $coupon->get_meta('_rak_coupon_order')) return Identity::error('Este cupom faz parte do histórico de pedidos.', 409);
                $coupon->delete(false);
                return true;
            }
            $code = wc_format_coupon_code($value('code'));
            if ($coupon->get_usage_count() || $coupon->get_meta('_rak_coupon_order')) $code = $coupon->get_code();
            $matching = wc_get_coupon_id_by_code($code);
            if (!preg_match('/^[\p{L}\p{N}_-]{1,100}$/uD', $code) || ($matching && $matching !== $id)) return Identity::error('Informe um código de cupom único.');
            $type = $value('type');
            $amount = str_replace(',', '.', $value('amount'));
            $limit = isset($_POST['unlimited']) ? 0 : filter_var($value('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!in_array($type, ['percent', 'fixed_cart'], true) || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount) ||
                (float) $amount <= 0 || ($type === 'percent' && (float) $amount > 100) || $limit === false) return Identity::error('Confira o valor e o limite de utilizações.');
            $expiry = null;
            if (!isset($_POST['no_expiry'])) {
                $date = $value('expires');
                $expiry = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());
                if (!$expiry || $expiry->format('Y-m-d') !== $date) return Identity::error('Informe uma data de validade válida.');
                $expiry = $expiry->setTime(23, 59, 59)->getTimestamp();
            }
            $coupon->set_code($code);
            $coupon->set_discount_type($type);
            $coupon->set_amount($amount);
            $coupon->set_usage_limit($limit);
            $coupon->set_date_expires($expiry);
            $coupon->set_individual_use(true);
            $productId = defined('RAK_WOOCOMMERCE_SERVICE_PRODUCT_ID') ? (int) RAK_WOOCOMMERCE_SERVICE_PRODUCT_ID : 0;
            if (!$productId) return Identity::error('Configure o produto de retirada antes de salvar cupons.', 503);
            $coupon->set_product_ids([$productId]);
            $coupon->update_meta_data('_rak_coupon', '1');
            $coupon->update_meta_data(self::DISABLED, isset($_POST['active']) ? '' : '1');
            $coupon->save();
            return true;
        });
        if (is_wp_error($result)) wp_die(esc_html($result->get_error_message()), '', ['response' => $result->get_error_data()['status']]);
        wp_safe_redirect(add_query_arg('saved', '1', self::url()));
        exit;
    }
}
