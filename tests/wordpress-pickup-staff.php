<?php
/** DEMONSTRAÇÃO: only a disposable loopback WordPress/WooCommerce installation. */
require $argv[1] . '/wp-load.php';
if (wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1' || !class_exists('WC_Order')) exit(2);
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
use ReAlmeida\Kits\{Accounts, KitOrderRepository, PickupStaff, RequestOperations, VoucherPickup, VoucherRepository, Vouchers};

function pickup_check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "OK $label\n";
}
function pickup_login(string $login, string $pass): WP_User {
    $user = wp_authenticate($login, $pass);
    if (!$user instanceof WP_User) throw new RuntimeException('Autenticação sintética falhou.');
    $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($user->ID, time() + 3600, 'logged_in');
    wp_set_current_user((int) wp_validate_auth_cookie($_COOKIE[LOGGED_IN_COOKIE], 'logged_in'));
    return $user;
}
function pickup_rest(string $method, string $path, array $data = [], bool $nonce = true): int {
    $request = new WP_REST_Request($method, $path);
    if ($nonce) $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    $request->set_header('Content-Type', 'application/json');
    $request->set_body(wp_json_encode($data));
    return rest_do_request($request)->get_status();
}
global $wpdb, $pagenow, $menu, $submenu;
add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);
add_filter('wp_die_handler', static fn() => static function ($message, $title, $args): never {
    throw new RuntimeException(is_string($message) ? $message : 'Bloqueado', (int) ($args['response'] ?? 500));
});
$users = [];
$orders = [];
$requests = [];
$oldLog = (int) $wpdb->get_var("SELECT MAX(option_id) FROM $wpdb->options");
try {
    PickupStaff::upgrade();
    $capabilities = array_keys(array_filter(get_role(PickupStaff::ROLE)->capabilities));
    sort($capabilities);
    $expected = ['read', Vouchers::CAPABILITY, PickupStaff::EXPORT];
    sort($expected);
    pickup_check($capabilities === $expected, 'função existente contém apenas as capacidades operacionais');
    $password = wp_generate_password(24);
    for ($i = 1; $i <= 2; $i++) {
        $login = 'demo-pickup-' . wp_generate_uuid4();
        $id = wp_insert_user(['user_login' => $login, 'user_email' => $login . '@example.invalid', 'user_pass' => $password,
            'display_name' => 'DEMONSTRAÇÃO Conferente ' . $i, 'role' => PickupStaff::ROLE]);
        pickup_check(is_int($id), 'conta sintética criada');
        $users[$id] = $login;
    }
    $adminId = (int) (get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 1])[0] ?? 0);
    foreach ($users as $id => $login) {
        $actor = pickup_login($login, $password);
        pickup_check($actor->ID === $id && apply_filters('login_redirect', admin_url(), '', $actor) === PickupStaff::url(), 'login nativo encaminha à conferência');
        pickup_check(current_user_can(Vouchers::CAPABILITY) && current_user_can(PickupStaff::EXPORT) && current_user_can('edit_user', $id), 'consulta, exportação e próprio perfil autorizados');
        foreach (['manage_options', 'manage_woocommerce', 'edit_posts', 'upload_files', 'install_plugins', 'promote_users', RequestOperations::CAPABILITY] as $cap) {
            pickup_check(!current_user_can($cap), 'nega ' . $cap);
        }
        pickup_check(!current_user_can('edit_user', $adminId) && !current_user_can('promote_user', $id), 'nega editar terceiro e elevar próprio privilégio');
        $menu = [['Painel', 'read', 'index.php'], ['Perfil', 'read', 'profile.php'], ['Mídia', 'upload_files', 'upload.php'], ['Conferir retirada', Vouchers::CAPABILITY, 'rak-pickup']];
        $submenu = [];
        PickupStaff::limitMenu();
        $visible = array_column($menu, 2);
        sort($visible);
        pickup_check($visible === ['profile.php', 'rak-pickup'], 'menu mostra apenas próprio perfil e conferência');

        foreach (['plugins.php', 'users.php', 'update-core.php', 'admin-ajax.php', 'admin-post.php'] as $pagenow) {
            $_GET = []; $_POST = []; $_REQUEST = []; $_SERVER['REQUEST_METHOD'] = 'GET';
            try { PickupStaff::guard(); throw new RuntimeException('Guarda deixou passar ' . $pagenow); }
            catch (RuntimeException $error) { pickup_check($error->getCode() === 403, 'URL proibida bloqueada ' . $pagenow); }
        }
        pickup_check(pickup_rest('GET', '/wp/v2/users/me') === 403 &&
            pickup_rest('GET', '/re-almeida/v1/account/orders') === 403 &&
            pickup_rest('POST', '/re-almeida/v1/pickup/lookup', [], false) === 403, 'REST restrito e nonce obrigatório');

        $order = wc_create_order(['customer_id' => $adminId]);
        $orders[] = $order;
        $order->set_total(10);
        $order->payment_complete();
        $line = ['raceId' => '990000001', 'race' => 'DEMONSTRAÇÃO Corrida', 'participantId' => $id,
            'participant' => 'DEMONSTRAÇÃO Participante', 'modality' => 'oficial', 'documentStatus' => 'not_required',
            'pickupStatus' => 'ready', 'documentRequirements' => []];
        $snapshot = ['lines' => [$line], 'draft' => ['participants' => [['directoryId' => $id,
            'items' => [['raceId' => $line['raceId'], 'documents' => []]]]]]];
        $request = KitOrderRepository::reserve($adminId, wp_generate_uuid4(), $snapshot);
        $requests[] = $request;
        pickup_check(KitOrderRepository::attach($request, $order->get_id()), 'solicitação sintética vinculada');
        $voucher = Vouchers::sync(KitOrderRepository::get($request))[0];
        pickup_check(pickup_rest('POST', '/re-almeida/v1/pickup/search', ['q' => 'DEMONSTRAÇÃO']) === 200 &&
            pickup_rest('POST', '/re-almeida/v1/pickup/lookup', ['code' => VoucherRepository::code($voucher)]) === 200, 'consulta por participante, corrida e código');
        pickup_check(pickup_rest('POST', '/re-almeida/v1/pickup/confirm', ['token' => $voucher->token, 'actor' => $adminId]) === 200 &&
            pickup_rest('POST', '/re-almeida/v1/pickup/confirm', ['token' => $voucher->token]) === 409, 'baixa e bloqueio da repetição');
        $saved = VoucherRepository::get($request, 0);
        $events = json_decode($saved->audit, true);
        $event = end($events);
        pickup_check((int) $saved->collected_by === $id && $event['actorName'] === $actor->display_name &&
            $event['request'] === $request && $event['from'] === 'released' && $event['to'] === 'used', 'auditoria registra sessão real e ignora ator do payload');
        wp_update_user(['ID' => $id, 'display_name' => 'DEMONSTRAÇÃO Nome alterado']);
        pickup_check(PickupStaff::collectedBy($saved) === $actor->display_name, 'nome gravado permanece após alteração de perfil');
        pickup_check(PickupStaff::log(['type' => 'conferência', 'race' => 'todas']), 'exportação registra escopo e operador');
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rak-demo-' . wp_generate_uuid4();
        mkdir($directory);
        $files = [];
        try {
            $rows = [[
                'line' => $line + ['bib' => 'DEMO'], 'holder' => 'DEMO TITULAR RESTRITO', 'registration' => 'DEMO INSCRIÇÃO RESTRITA',
                'order' => $order, 'voucher' => $saved, 'item' => [],
            ]];
            $writer = new ReflectionMethod(ReAlmeida\Kits\RequestExport::class, 'workbook');
            $writer->invokeArgs(null, [$directory, $rows, &$files, true]);
            $xml = file_get_contents($directory . '/sheet.xml');
            pickup_check(str_contains($xml, 'Retirado por') && str_contains($xml, 'Data e hora da retirada') &&
                str_contains($xml, $actor->display_name) && !str_contains($xml, 'RESTRIT'), 'planilha operacional inclui auditoria e omite dados restritos');
        } finally {
            foreach ($files as $file) unlink(is_array($file) ? $file['filename'] : $file);
            rmdir($directory);
        }


        $newPassword = wp_generate_password(24);
        $pagenow = 'profile.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['action' => 'update', 'user_id' => (string) $id, 'pass1' => $newPassword, 'pass2' => $newPassword,
            'email' => $actor->user_email, 'nickname' => $login, 'role' => 'administrator'];
        PickupStaff::guard();
        pickup_check(!is_wp_error(edit_user($id)) && in_array(PickupStaff::ROLE, get_userdata($id)->roles, true), 'senha própria atualizada sem aceitar promoção');
        pickup_login($login, $newPassword);
        $reset = get_password_reset_key(get_userdata($id));
        $target = check_password_reset_key($reset, $login);
        pickup_check($target instanceof WP_User && $target->ID === $id, 'recuperação nativa gera chave para a própria conta');
        reset_password($target, $password);
    }
    wp_set_current_user($adminId);
    ob_start();
    PickupStaff::history();
    $html = ob_get_clean();
    pickup_check(current_user_can('manage_options') && current_user_can(RequestOperations::CAPABILITY) &&
        str_contains($html, 'Histórico de exportações'), 'administrador preserva privilégios e consulta auditoria');
} finally {
    wp_set_current_user(0);
    $_POST = [];
    unset($_COOKIE[LOGGED_IN_COOKIE]);
    foreach ($requests as $id) {
        foreach ($wpdb->get_col($wpdb->prepare('SELECT id FROM ' . Accounts::table('vouchers') . ' WHERE request_id=%d', $id)) as $voucherId) {
            wp_clear_scheduled_hook('rak_voucher_mail', [(int) $voucherId]);
        }
        $wpdb->delete(Accounts::table('vouchers'), ['request_id' => $id]);
        $wpdb->delete(Accounts::table('requests'), ['id' => $id]);
    }
    foreach ($orders as $order) $order->delete(true);
    foreach ($users as $id => $login) wp_delete_user($id);
    foreach ($wpdb->get_col($wpdb->prepare("SELECT option_name FROM $wpdb->options WHERE option_id>%d AND option_name LIKE %s", $oldLog, $wpdb->esc_like('rak_pickup_export_') . '%')) as $option) delete_option($option);
}
