<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class OrderGroups {
    public static function boot(): void {
        add_action('rest_api_init', static function (): void {
            register_rest_route('re-almeida/v1', '/account/orders/groups/next', [
                'methods' => 'GET', 'permission_callback' => [RequestDrafts::class, 'permission'],
                'callback' => [self::class, 'next'],
            ]);
            register_rest_route('re-almeida/v1', '/account/orders/(?P<id>[1-9][0-9]*)/groups/prompt', [
                'methods' => 'POST', 'permission_callback' => [RequestDrafts::class, 'permission'],
                'callback' => [self::class, 'claim'],
            ]);
        });
        add_action('woocommerce_email_after_order_table', [self::class, 'email'], 20, 4);
        add_action('woocommerce_thankyou', [self::class, 'thankYou'], 25);
    }

    public static function link(string $value): ?string {
        $parts = wp_parse_url(trim($value));
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || strtolower($parts['host'] ?? '') !== 'chat.whatsapp.com' ||
            isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) ||
            !preg_match('#^/[a-zA-Z0-9]{20,32}/?$#D', $parts['path'] ?? '')) return null;
        return 'https://chat.whatsapp.com' . rtrim($parts['path'], '/');
    }

    public static function groups(object $row, \WC_Order $order): array {
        if ((int) $row->order_id !== $order->get_id() || (int) $row->owner_id !== (int) $order->get_customer_id() ||
            !RequestQueue::paid($order)) return [];
        $snapshot = json_decode($row->snapshot, true) ?: [];
        $groups = [];
        foreach ($snapshot['lines'] ?? [] as $line) {
            $id = (int) $line['raceId'];
            if (isset($groups[$id]) || get_post_type($id) !== 'corrida') continue;
            $race = Repository::get($id);
            $url = self::link((string) ($race['whatsappUrl'] ?? ''));
            if ($url) $groups[$id] = ['race' => $line['race'], 'url' => $url];
        }
        return array_values($groups);
    }

    public static function next(\WP_REST_Request $request): array {
        if (!KitOrderRepository::ready() || !function_exists('wc_get_order')) return ['id' => null];
        $owner = NativeSession::user($request);
        $before = 0;
        do {
            $rows = KitOrderRepository::rows($owner, $before);
            foreach ($rows as $row) {
                $before = (int) $row->id;
                $order = RequestQueue::order($row);
                if ($order && !$order->get_meta('_rak_groups_prompted') && self::groups($row, $order)) return ['id' => $before];
            }
        } while (count($rows) === 20);
        return ['id' => null];
    }

    public static function claim(\WP_REST_Request $request) {
        $owner = NativeSession::user($request);
        $row = KitOrderRepository::get((int) $request['id']);
        if (!$row || (int) $row->owner_id !== $owner) return Identity::error('Pedido não encontrado.', 404);
        return RaceRegistrations::locked(static function () use ($row) {
            $order = RequestQueue::order($row);
            $groups = $order ? self::groups($row, $order) : [];
            if (!$groups || $order->get_meta('_rak_groups_prompted')) return ['groups' => []];
            $order->update_meta_data('_rak_groups_prompted', gmdate('c'));
            $order->save_meta_data();
            return ['groups' => $groups];
        });
    }

    public static function email($order, bool $admin, bool $plain, $email): void {
        if ($admin || !$order instanceof \WC_Order || !in_array($email->id ?? '', ['customer_processing_order', 'customer_completed_order'], true)) return;
        $row = KitOrderRepository::get((int) $order->get_meta('_rak_request_id'));
        $groups = $row ? self::groups($row, $order) : [];
        if (!$groups) return;
        $multiple = count($groups) > 1;
        $title = $multiple ? 'Participe dos grupos de WhatsApp das suas corridas' : 'Participe do grupo de WhatsApp da sua corrida';
        $text = $multiple ? 'Entre nos grupos abaixo para acompanhar as informações e orientações sobre a retirada dos seus kits.' :
            'Entre no grupo abaixo para acompanhar as informações e orientações sobre a retirada do seu kit.';
        if ($plain) {
            echo "\n" . $title . "\n" . $text . "\n";
            foreach ($groups as $group) echo wp_strip_all_tags($group['race']) . ' — ' . esc_url_raw($group['url']) . "\n";
            return;
        }
        printf('<h2>%s</h2><p>%s</p>', esc_html($title), esc_html($text));
        foreach ($groups as $group) {
            printf('<p><strong>%s</strong></p>', esc_html($group['race']));
            echo TransactionalMail::button($group['url'], 'Entrar no grupo de WhatsApp');
        }
    }

    public static function thankYou(int $orderId): void {
        $order = wc_get_order($orderId);
        $row = $order ? KitOrderRepository::get((int) $order->get_meta('_rak_request_id')) : null;
        if (!$row || (int) $row->owner_id !== get_current_user_id() || $order->get_meta('_rak_groups_prompted')) return;
        $groups = self::groups($row, $order);
        if (!$groups) return;
        wp_enqueue_script('rak-order-groups', plugins_url('assets/order-groups.js', FILE), [], VERSION, true);
        printf('<dialog id="rak-order-groups" class="rak-order-groups" style="margin:auto;max-width:min(34rem,calc(100%% - 2rem));padding:1.5rem;border:1px solid #ddd;border-radius:12px" aria-labelledby="rak-groups-title" data-endpoint="%s" data-nonce="%s">',
            esc_url(rest_url('re-almeida/v1/account/orders/' . $row->id . '/groups/prompt')), esc_attr(wp_create_nonce('wp_rest')));
        printf('<h2 id="rak-groups-title">%s</h2><p>%s</p><ul data-groups></ul><form method="dialog"><button type="submit" class="button">Fechar</button></form></dialog>',
            count($groups) === 1 ? 'Participe do grupo da sua corrida!' : 'Participe dos grupos das suas corridas!',
            count($groups) === 1 ? 'Entre no grupo de WhatsApp para acompanhar as informações e orientações sobre a retirada do seu kit.' :
            'Entre nos grupos de WhatsApp para acompanhar as informações e orientações sobre a retirada dos seus kits.');
    }
}
