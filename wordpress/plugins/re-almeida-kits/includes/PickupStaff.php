<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class PickupStaff {
    public const ROLE = 'rak_pickup_staff';
    public const EXPORT = 'rak_export_pickup';
    private const AUDIT = 'rak_pickup_export_';

    public static function restricted(?\WP_User $user = null): bool {
        return in_array(self::ROLE, ($user ?? wp_get_current_user())->roles, true);
    }

    public static function upgrade(): void {
        $allowed = ['read', Vouchers::CAPABILITY, self::EXPORT];
        $role = get_role(self::ROLE) ?: add_role(self::ROLE, 'Conferência de retirada', []);
        if (!$role) return;
        foreach (array_diff(array_keys($role->capabilities), $allowed) as $cap) $role->remove_cap($cap);
        foreach ($allowed as $cap) if (!$role->has_cap($cap)) $role->add_cap($cap);
        $admin = get_role('administrator');
        if ($admin && !$admin->has_cap(self::EXPORT)) $admin->add_cap(self::EXPORT);
    }

    public static function url(): string {
        return admin_url('admin.php?page=rak-pickup');
    }

    public static function boot(): void {
        add_filter('map_meta_cap', static function (array $primitive, string $cap, int $id, array $args): array {
            $user = get_userdata($id);
            if (!$user || !self::restricted($user)) return $primitive;
            if ($cap === 'edit_user' && (int) ($args[0] ?? 0) === $id) return ['read'];
            return in_array($cap, ['read', Vouchers::CAPABILITY, self::EXPORT, 'exist'], true) ? $primitive : ['do_not_allow'];
        }, PHP_INT_MAX, 4);
        add_filter('login_redirect', static fn($url, $requested, $user) => $user instanceof \WP_User && self::restricted($user) ? self::url() : $url, PHP_INT_MAX, 3);
        add_filter('woocommerce_login_redirect', static fn($url, $user) => $user instanceof \WP_User && self::restricted($user) ? self::url() : $url, PHP_INT_MAX, 2);
        add_filter('woocommerce_prevent_admin_access', static fn($prevent) => self::restricted() ? false : $prevent, PHP_INT_MAX);
        add_filter('wp_is_application_passwords_available_for_user', static fn($available, $user) => $available && !self::restricted($user), 99, 2);
        add_filter('show_admin_bar', static fn($visible) => self::restricted() ? false : $visible);
        add_action('admin_bar_menu', static function (\WP_Admin_Bar $bar): void {
            if (!self::restricted()) return;
            foreach ($bar->get_nodes() ?: [] as $node) $bar->remove_node($node->id);
        }, PHP_INT_MAX);
        add_action('admin_menu', [self::class, 'limitMenu'], PHP_INT_MAX);
        add_action('wp_loaded', static function (): void {
            if (!self::restricted() || is_admin()) return;
            $actions = ['save_account_details', 'edit_address', 'woocommerce_checkout_place_order'];
            if (in_array($_POST['action'] ?? '', $actions, true) || isset($_POST['woocommerce-pay-nonce'])) {
                wp_die('Acesso restrito à conferência.', '', ['response' => 403]);
            }
        }, 0);
        add_action('template_redirect', static function (): void {
            if (!self::restricted() || !function_exists('is_account_page')) return;
            if (isset($_GET['wc-ajax'])) wp_die('Acesso restrito à conferência.', '', ['response' => 403]);
            if (is_account_page() || is_checkout() || is_cart()) {
                wp_safe_redirect(self::url());
                exit;
            }
        }, -100);
        add_action('admin_init', [self::class, 'guard'], 0);
        add_filter('rest_pre_dispatch', static function ($result, $server, \WP_REST_Request $request) {
            if (!self::restricted()) return $result;
            $route = $request->get_route();
            if (in_array($request->get_method(), ['GET', 'HEAD'], true) && preg_match('#^/re-almeida/v1/corridas(?:/[a-z0-9-]+)?/?$#D', $route)) return $result;
            if ($request->get_method() === 'POST' && preg_match('#^/re-almeida/v1/pickup/(lookup|search|confirm)$#D', $route)) return $result;
            return Identity::error('Acesso restrito à conferência.', 403);
        }, 0, 3);
        add_filter('wp_authenticate_user', static fn($user) => defined('XMLRPC_REQUEST') && XMLRPC_REQUEST && $user instanceof \WP_User && self::restricted($user)
            ? Identity::error('Acesso restrito à conferência.', 403) : $user);
        add_action('admin_post_rak_pickup_export', [self::class, 'export']);
    }

    public static function limitMenu(): void {
        if (!self::restricted()) return;
        global $menu, $submenu;
        foreach ($menu as $item) if (!in_array($item[2], ['rak-pickup', 'profile.php'], true)) remove_menu_page($item[2]);
        foreach ($submenu as $parent => $items) {
            foreach ($items as $item) if (!in_array($item[2], ['rak-pickup', 'profile.php'], true)) remove_submenu_page($parent, $item[2]);
        }
    }

    public static function guard(): void {
        if (!self::restricted()) return;
        global $pagenow;
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($pagenow === 'admin.php' && ($_GET['page'] ?? '') === 'rak-pickup' && $method === 'GET') return;
        if ($pagenow === 'admin.php' && ($_GET['page'] ?? '') === 'rak-pickup' && $method === 'POST' &&
            !isset($_REQUEST['action']) && is_string($_POST['rak_pickup_submit'] ?? null) &&
            is_string($_POST['_wpnonce'] ?? null) && wp_verify_nonce($_POST['_wpnonce'], PickupList::ACTION)) return;
        if ($pagenow === 'profile.php' && $method === 'GET') return;
        if ($pagenow === 'profile.php' && $method === 'POST' && ($_POST['action'] ?? '') === 'update' &&
            is_string($_POST['user_id'] ?? null) && $_POST['user_id'] === (string) get_current_user_id()) {
            $submitted = array_intersect_key($_POST, array_flip(['action', 'user_id', '_wpnonce', '_wp_http_referer', 'pass1', 'pass2']));
            if (array_filter($submitted, static fn($field) => !is_string($field))) {
                wp_die('Dados do perfil inválidos.', '', ['response' => 400]);
            }
            $user = wp_get_current_user();
            $_POST = $submitted + ['email' => wp_slash($user->user_email), 'nickname' => wp_slash($user->nickname)];
            return;
        }
        if ($pagenow === 'admin-post.php' && $method === 'POST' && ($_REQUEST['action'] ?? '') === 'rak_pickup_export' &&
            ($_POST['action'] ?? '') === 'rak_pickup_export') return;
        if ($pagenow === 'index.php' && $method === 'GET' && !$_GET) {
            wp_safe_redirect(self::url());
            exit;
        }
        wp_die('Acesso restrito à conferência.', '', ['response' => 403]);
    }

    public static function actor(): array {
        $user = wp_get_current_user();
        return ['actor' => (int) $user->ID, 'actorName' => $user->ID ? $user->display_name : ''];
    }

    public static function name(array $event): string {
        return ($event['actorName'] ?? '') ?: (!empty($event['actor']) ? 'Usuário #' . (int) $event['actor'] . ' (nome não registrado)' : 'Sem responsável registrado');
    }

    public static function collectedBy(?object $voucher): string {
        if (!$voucher || $voucher->state !== 'used') return '';
        if (!$voucher->collected_at) return self::name(['actor' => $voucher->collected_by]);
        foreach (array_reverse(json_decode($voucher->audit, true) ?: []) as $event) {
            if (!empty($voucher->operation_id) && ($event['operation'] ?? '') === $voucher->operation_id) return self::name($event);
        }
        return self::name(['actor' => $voucher->collected_by]);
    }

    public static function log(array $scope): bool {
        return add_option(self::AUDIT . wp_generate_uuid4(), self::actor() + ['at' => gmdate('Y-m-d H:i:s'), 'scope' => $scope], '', false);
    }

    public static function export(): void {
        if (!current_user_can(self::EXPORT)) wp_die('Acesso restrito.', '', ['response' => 403]);
        if (isset($_GET['kit_export'])) {
            PickupList::export();
            return;
        }
        check_admin_referer('rak_pickup_export');
        $race = $_POST['race'] ?? '';
        if (!is_string($race) || !preg_match('/^(?:|[1-9][0-9]{0,17})$/D', $race) || ($race && get_post_type((int) $race) !== 'corrida')) {
            wp_die('Corrida inválida.', '', ['response' => 400]);
        }
        $entries = static function () use ($race): \Generator {
            foreach (RequestQueue::entries(RequestQueue::filters(['race' => $race, 'previous' => '1'])) as $entry) {
                if (($entry['voucher']->state ?? '') === 'used' || PickupList::released($entry)) yield $entry;
            }
        };
        RequestExport::send($entries(), false, ['type' => 'conferência', 'race' => $race ?: 'todas'], true);
    }

    public static function history(): void {
        if (!current_user_can(RequestOperations::CAPABILITY)) return;
        global $wpdb;
        $page = max(1, absint($_GET['exports_page'] ?? 1));
        $records = $wpdb->get_col($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 21 OFFSET %d",
            $wpdb->esc_like(self::AUDIT) . '%', ($page - 1) * 20));
        if (!$records && $page === 1) return;
        echo '<details class="rak-export-history"' . (isset($_GET['exports_page']) ? ' open' : '') . '><summary>Histórico de exportações</summary><ul>';
        foreach (array_slice($records, 0, 20) as $raw) {
            $event = maybe_unserialize($raw);
            if (!is_array($event)) continue;
            $scope = $event['scope'];
            $race = ($scope['race'] ?? 'todas') === 'todas' ? 'Todas as corridas'
                : (get_the_title((int) $scope['race']) ?: 'Corrida #' . (int) $scope['race']);
            $type = ['all' => 'Planilha completa', 'selected' => 'Planilha selecionada',
                'files' => 'Documentos selecionados', 'conferência' => 'Planilha de conferência'][$scope['type']] ?? 'Exportação';
            $count = count($scope['selected'] ?? []);
            printf('<li>%s UTC · %s · %s · %s%s</li>', esc_html($event['at']), esc_html(self::name($event)),
                esc_html($type), esc_html($race), $count ? esc_html(' · ' . $count . ' linha(s) selecionada(s)') : '');
            if (!empty($scope['filters'])) {
                printf('<li>Filtros aplicados: %s</li>', esc_html(implode(', ', $scope['filters'])));
            }
        }
        echo '</ul>';
        if ($page > 1) printf('<a class="button" href="%s">Mais recentes</a> ', esc_url(add_query_arg('exports_page', $page - 1)));
        if (count($records) > 20) printf('<a class="button" href="%s">Mais antigas</a>', esc_url(add_query_arg('exports_page', $page + 1)));
        echo '</details>';
    }
}
