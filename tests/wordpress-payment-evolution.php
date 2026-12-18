<?php
/** DEMONSTRAÇÃO: disposable WooCommerce only. No gateway or email transport. */
$_SERVER['HTTP_X_RAK_QA_CHECKOUT'] = '1';
define('RAK_PIX_GATEWAY', 'bacs');
define('RAK_CARD_GATEWAY', 'cheque');
require $argv[1] . '/wp-load.php';
if (wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1' || !class_exists('WC_Order')) exit(2);
require_once ABSPATH . 'wp-admin/includes/user.php';
use ReAlmeida\Kits\{Accounts, KitOrderRepository, OrderGroups, PaymentLifecycle, Repository, Rest, Schema};
add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);
function evolution(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo "OK $message\n";
}
global $wpdb;
$races = [];
$orders = [];
$rows = [];
$users = [];
try {
    $config = Schema::validate(['status' => 'open','officialEnabled' => true,'officialCents' => 10000,
        'officialCardCents' => 11000, 'sizes' => [], 'shirtImageId' => 0,
        'distances' => [['id' => 'demo','label' => '5 km','modality' => 'oficial']]]);
    evolution(!is_wp_error($config) && $config['priceCents'] === 10000 && $config['officialCardCents'] === 11000, 'preços Pix e cartão independentes');
    foreach (['AbCdEfGhIjKlMnOpQrStUv', 'AbCdEfGhIjKlMnOpQrStVw', ''] as $index => $code) {
        $race = wp_insert_post(['post_title' => 'DEMONSTRAÇÃO Corrida ' . $index, 'post_type' => 'corrida', 'post_status' => 'publish']);
        $races[] = $race;
        Repository::save($race, array_replace($config, ['whatsappUrl' => $code ? 'https://chat.whatsapp.com/' . $code : '']));
    }
    evolution(Rest::project(get_post($races[0]))['whatsappUrl'] === '' &&
        Rest::project(get_post($races[0]))['cardPrices']['official'] === 11000, 'catálogo expõe preços e mantém links privados');
    foreach ([1, 2] as $n) {
        $login = 'demo-purchase-' . wp_generate_uuid4();
        $users[] = wp_insert_user(['user_login' => $login, 'user_email' => $login . '@example.invalid', 'user_pass' => wp_generate_password(), 'role' => 'customer']);
    }
    foreach ($users as $owner) evolution(is_int($owner), 'titular sintético');
    $lines = array_map(static fn($race, $index) => ['raceId' => (string) $race, 'race' => 'DEMONSTRAÇÃO Corrida ' . $index,
        'participantId' => 41], $races, array_keys($races));
    $lines[] = $lines[0];
    $seed = static function (array $lines, int $owner) use (&$orders, &$rows): array {
        $order = wc_create_order(['customer_id' => $owner]);
        $order->set_total(100);
        PaymentLifecycle::register($order, 'pix', $lines);
        $id = KitOrderRepository::reserve($owner, wp_generate_uuid4(), ['lines' => $lines, 'total' => 10000]);
        $order->update_meta_data('_rak_request_id', $id);
        $order->save();
        KitOrderRepository::attach($id, $order->get_id());
        $orders[] = $order;
        $rows[] = $id;
        return [KitOrderRepository::get($id), $order];
    };
    [$row, $order] = $seed($lines, $users[0]);
    evolution(PaymentLifecycle::cancellable($order) && PaymentLifecycle::deadline($order) > time(), 'pedido novo recebe prazo e pode ser cancelado antes do gateway');
    evolution(OrderGroups::groups($row, $order) === [], 'pagamento pendente sem grupos');
    ob_start();
    OrderGroups::email($order, false, false, (object) ['id' => 'customer_on_hold_order']);
    evolution(ob_get_clean() === '', 'e-mail sem links enquanto pendente');
    $_POST['payment_method'] = 'gateway-diferente';
    evolution(is_wp_error(PaymentLifecycle::begin($order)), 'meio de pagamento adulterado é bloqueado');
    unset($_POST['payment_method']);
    $order->payment_complete();
    $groups = OrderGroups::groups($row, $order);
    evolution(count($groups) === 2, 'confirmação efetiva libera grupos válidos sem duplicar corrida');
    ob_start();
    OrderGroups::email($order, false, false, (object) ['id' => 'customer_processing_order']);
    $email = ob_get_clean();
    evolution(substr_count($email, 'Entrar no grupo de WhatsApp') === 2 && str_contains($email, 'dos grupos'), 'e-mail de confirmação traz os dois grupos');
    $processingEmail = WC()->mailer()->get_emails()['WC_Email_Customer_Processing_Order'];
    $processingEmail->object = $order;
    $nativeEmail = $processingEmail->get_content_html();
    evolution(str_contains($nativeEmail, $groups[0]['url']) && str_contains($nativeEmail, $groups[1]['url']),
        'template nativo WooCommerce inclui links de ambas as corridas');
    $processingEmail->object = null;
    $config['whatsappUrl'] = 'https://chat.whatsapp.com/ZbCdEfGhIjKlMnOpQrStVu';
    Repository::save($races[0], $config);
    evolution(str_ends_with(OrderGroups::groups($row, $order)[0]['url'], 'StVu'), 'pedido pago usa o link atualizado');
    evolution(!OrderGroups::link('https://chat.whatsapp.com.exemplo.invalid/AbCdEfGhIjKlMnOpQrStUv') &&
        !OrderGroups::link('https://wa.me/5500000000000'), 'domínio incorreto e link individual rejeitados');
    [$single, $one] = $seed([$lines[0]], $users[0]);
    $one->payment_complete();
    ob_start();
    OrderGroups::email($one, false, true, (object) ['id' => 'customer_completed_order']);
    evolution(str_contains(ob_get_clean(), 'do grupo de WhatsApp da sua corrida'), 'e-mail em texto simples utiliza singular');
    [$none, $noLink] = $seed([$lines[2]], $users[0]);
    $noLink->payment_complete();
    evolution(!OrderGroups::groups($none, $noLink), 'pedido pago sem links não oferece grupos');
    $request = new WP_REST_Request('POST', '/re-almeida/v1/account/orders/' . $row->id . '/groups/prompt');
    foreach ([$users[1], $users[0]] as $actor) {
        wp_set_current_user($actor);
        $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($actor, time() + HOUR_IN_SECONDS, 'logged_in');
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $first = rest_do_request($request);
        if ($actor === $users[1]) {
            evolution($first->get_status() === 404, 'outra conta não obtém links');
        } else {
            evolution(count($first->get_data()['groups'] ?? []) === 2 && rest_do_request($request)->get_data()['groups'] === [],
                'modal pode ser aberto uma vez por pedido');
        }
    }
    [$expiry, $unstarted] = $seed($lines, $users[0]);
    $unstarted->update_meta_data('_rak_pay_by', time() - 60);
    $unstarted->save_meta_data();
    PaymentLifecycle::expire((int) $expiry->id);
    evolution(wc_get_order($unstarted->get_id())->has_status('cancelled'), 'expiração cancela tentativa não iniciada');
    [$checking, $attempted] = $seed($lines, $users[0]);
    $attempted->update_meta_data('_rak_pay_by', time() - 60);
    $attempted->update_meta_data('_rak_gateway_attempt', gmdate('c'));
    $attempted->save_meta_data();
    PaymentLifecycle::expire((int) $checking->id);
    evolution(wc_get_order($attempted->get_id())->has_status('pending'), 'expiração preserva tentativa externa sem confirmação');
    if (isset($GLOBALS['mercadopago'])) {
        $official = WC()->payment_gateways()->payment_gateways();
        evolution(isset($official['woo-mercado-pago-pix'], $official['woo-mercado-pago-custom']),
            'gateways oficiais Pix e cartão registrados na loja brasileira');
        $attempted->set_payment_method('woo-mercado-pago-pix');
        $attempted->save();
        $cronCandidate = true;
        $beforeGateway = static function ($allowed) use (&$cronCandidate) {
            $cronCandidate = $allowed;
            return $allowed;
        };
        add_filter('woocommerce_cancel_unpaid_order', $beforeGateway, 9);
        apply_filters('woocommerce_cancel_unpaid_order', true, $attempted);
        remove_filter('woocommerce_cancel_unpaid_order', $beforeGateway, 9);
        evolution(!$cronCandidate, 'cron genérico veta pedidos de retirada antes de acionar o gateway');
        PaymentLifecycle::expire((int) $checking->id);
        evolution(!PaymentLifecycle::canReconcile($attempted) && wc_get_order($attempted->get_id())->has_status('pending'),
            'Pix oficial sem identificador externo continua protegido no vencimento');
        $statusRequest = new WP_REST_Request('POST', '/re-almeida/v1/account/orders/' . $checking->id . '/payment-status');
        wp_set_current_user($users[1]);
        $statusRequest->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        evolution(rest_do_request($statusRequest)->get_status() === 404, 'consulta de pagamento preserva titularidade');
        wp_set_current_user($users[0]);
        $statusRequest->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        evolution(rest_do_request($statusRequest)->get_status() === 409, 'consulta sem identificador externo não cria Pix');
        $GLOBALS['mercadopago']->orderMetadata->replacePaymentIds($attempted, ['900000000001']);
        $attempted = wc_get_order($attempted->get_id());
        evolution(PaymentLifecycle::canReconcile($attempted), 'identificador Pix torna tentativa elegível para conciliação nativa');
        evolution(rest_do_request($statusRequest)->get_status() === 503, 'falha da consulta externa não libera nova cobrança');
        PaymentLifecycle::expire((int) $checking->id);
        evolution(wc_get_order($attempted->get_id())->has_status('pending'), 'falha do provedor não cancela Pix no vencimento');

        $mp = $GLOBALS['mercadopago'];
        if ($wpdb instanceof WP_SQLite_DB) {
            add_filter('woocommerce_mercadopago_pix_status_lock_enabled', '__return_false');
        }
        // A fake token selects the plugin's normal test-mode HTTP path. The MU fixture blocks every unhandled request.
        add_filter('pre_option__mp_access_token_test', static fn() => 'TEST-DEMONSTRACAO-123456');
        $payments = [];
        $writes = [];
        $fakeHttp = static function ($pre, $args, $url) use (&$payments, &$writes) {
            if (wp_parse_url($url, PHP_URL_HOST) !== 'api.mercadopago.com' ||
                !preg_match('#^/v1/payments/(\d+)$#D', wp_parse_url($url, PHP_URL_PATH) ?? '', $match) ||
                !isset($payments[$match[1]])) return $pre;
            $id = $match[1];
            if ($args['method'] === 'PUT') {
                $writes[] = $id;
                $payments[$id]['status'] = 'cancelled';
                $payments[$id]['status_detail'] = 'by_collector';
            } elseif ($args['method'] !== 'GET') {
                throw new RuntimeException('Método externo inesperado na simulação.');
            }
            return ['headers' => [], 'body' => wp_json_encode($payments[$id]), 'response' => ['code' => 200, 'message' => 'OK']];
        };
        add_filter('pre_http_request', $fakeHttp, 10, 3);
        $external = static function (string $gateway) use ($seed, $lines, $users, $mp, &$payments): array {
            [$linked, $woo] = $seed($lines, $users[0]);
            $id = '9000000001' . $woo->get_id();
            $pix = $gateway === 'woo-mercado-pago-pix';
            $method = $pix ? 'pix' : 'master';
            $woo->set_currency('BRL');
            $woo->set_payment_method($gateway);
            $woo->update_meta_data('_rak_gateway_attempt', gmdate('c'));
            $mp->orderMetadata->setUsedGatewayData($woo, $gateway);
            $mp->orderMetadata->setIsProductionModeData($woo, 'no');
            $woo->save();
            $mp->orderMetadata->replacePaymentIds($woo, [$id]);
            $reference = $mp->storeConfig->getStoreId() . $woo->get_id();
            \MercadoPago\Woocommerce\Order\PaymentAttempt::record($woo, 'payment', $id, [
                'reference' => $reference, 'currency' => 'BRL', 'amount' => '100.00',
                'method' => $method, 'collector' => '123456', 'test_mode' => true,
            ]);
            $woo->save_meta_data();
            $payments[$id] = ['id' => $id, 'external_reference' => $reference, 'collector_id' => 123456,
                'currency_id' => 'BRL', 'transaction_amount' => 100, 'transaction_amount_refunded' => 0,
                'transaction_details' => ['total_paid_amount' => 100], 'payment_method_id' => $method,
                'payment_type_id' => $pix ? 'bank_transfer' : 'credit_card', 'status' => 'pending', 'status_detail' => 'pending_waiting_transfer',
                'date_created' => gmdate('c'), 'date_last_updated' => gmdate('c'), 'installments' => $pix ? 1 : 2];
            return [$linked, $woo, $id];
        };
        $status = static function ($linked): WP_REST_Response {
            $req = new WP_REST_Request('POST', '/re-almeida/v1/account/orders/' . $linked->id . '/payment-status');
            $req->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
            return rest_do_request($req);
        };
        [$pixRow, $pixOrder, $pixId] = $external('woo-mercado-pago-pix');
        $resume = $status($pixRow);
        evolution($resume->get_status() === 200 && $resume->get_data()['receiptUrl'] === $pixOrder->get_checkout_order_received_url(),
            'Pix pendente verificado reabre o recibo do mesmo pedido');
        evolution(!\ReAlmeida\Kits\RequestFinance::payable($pixRow, wc_get_order($pixOrder->get_id())) && !$writes,
            'consulta e retomada preservam a tentativa e não enviam nova cobrança');
        $payments[$pixId]['status'] = 'approved';
        $payments[$pixId]['status_detail'] = 'accredited';
        $approved = $status($pixRow);
        $paidPix = wc_get_order($pixOrder->get_id());
        evolution($approved->get_status() === 200 && !$approved->get_data()['receiptUrl'] &&
            $paidPix->get_date_paid() && count(OrderGroups::groups($pixRow, $paidPix)) === 2,
            'aprovação posterior do Pix concilia o pedido e libera seus grupos');
        PaymentLifecycle::expire((int) $pixRow->id);
        evolution(!$writes && wc_get_order($pixOrder->get_id())->is_paid(), 'Pix aprovado não recebe cancelamento');
        [$abandoned, $abandonedOrder, $abandonedId] = $external('woo-mercado-pago-pix');
        $abandonedOrder->update_meta_data('_rak_pay_by', time() - 60);
        $abandonedOrder->save_meta_data();
        PaymentLifecycle::expire((int) $abandoned->id);
        evolution($writes === [$abandonedId] && wc_get_order($abandonedOrder->get_id())->has_status('cancelled'),
            'expiração do Pix confirma cancelamento externo antes de cancelar o pedido');
        [$declined, $declinedOrder, $declinedId] = $external('woo-mercado-pago-custom');
        $payments[$declinedId]['status'] = 'rejected';
        $payments[$declinedId]['status_detail'] = 'cc_rejected_other_reason';
        evolution($status($declined)->get_status() === 200 && wc_get_order($declinedOrder->get_id())->has_status('failed'),
            'recusa do cartão é conciliada sem liberar os grupos');
        [$mismatch, $mismatchOrder, $mismatchId] = $external('woo-mercado-pago-pix');
        $mismatchOrder->update_meta_data('_rak_pay_by', time() - 60);
        $mismatchOrder->save_meta_data();
        $payments[$mismatchId]['external_reference'] = 'DEMONSTRACAO-OUTRO-PEDIDO';
        PaymentLifecycle::expire((int) $mismatch->id);
        evolution($writes === [$abandonedId] && wc_get_order($mismatchOrder->get_id())->has_status('pending'),
            'referência divergente impede cancelamento remoto e local');
        remove_filter('pre_http_request', $fakeHttp, 10);
    }
    foreach (['failed','cancelled'] as $status) {
        $attempted->update_status($status);
        evolution(!OrderGroups::groups($checking, $attempted), 'sem acesso a grupos quando ' . $status);
    }
    PaymentLifecycle::expire((int) $row->id);
    evolution(wc_get_order($order->get_id())->is_paid(), 'pedido pago jamais expira');
    $product = wc_get_product((int) RAK_WOOCOMMERCE_SERVICE_PRODUCT_ID);
    evolution($product instanceof WC_Product, 'produto virtual da réplica disponível');
    $account = $users[0];
    $repriceLine = $lines[0] + ['participantId' => 41, 'participant' => 'DEMONSTRAÇÃO Participante',
        'modality' => 'oficial', 'registration' => '', 'kitType' => '', 'size' => '', 'baseCents' => 10000,
        'cents' => 10000, 'additionalCents' => 0, 'paymentPrices' => ['pix' => ['base' => 10000, 'extra' => 0], 'card' => ['base' => 11500, 'extra' => 0]]];
    [$repricedRow, $repriced] = $seed([$repriceLine], $account);
    KitOrderRepository::replaceSnapshot($repricedRow, ['paymentMethod' => 'pix', 'total' => 10000,
        'responsible' => ['name' => 'DEMONSTRAÇÃO Titular', 'email' => 'titular@example.invalid', 'phone' => ''],
        'lines' => [$repriceLine]]);
    $item = new WC_Order_Item_Product();
    $item->set_product($product);
    $item->set_subtotal('100');
    $item->set_total('100');
    $item->update_meta_data('_rak_race_id', $repriceLine['raceId']);
    $item->update_meta_data('_rak_participant_id', $repriceLine['participantId']);
    $repriced->add_item($item);
    $repriced->calculate_totals();
    WC()->payment_gateways()->payment_gateways()['cheque']->enabled = 'yes';
    wp_set_current_user($account);
    $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($account, time() + HOUR_IN_SECONDS, 'logged_in');
    $edit = new WP_REST_Request('POST', '/re-almeida/v1/account/orders/' . $repricedRow->id . '/review');
    $edit->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    $edit->set_header('Content-Type', 'application/json');
    $edit->set_body(wp_json_encode(['paymentMethod' => 'card', 'expectedCents' => 10000]));
    evolution(rest_do_request($edit)->get_status() === 409, 'servidor rejeita valor adulterado na revisão');
    $edit->set_body(wp_json_encode(['paymentMethod' => 'card', 'expectedCents' => 11500]));
    $result = rest_do_request($edit);
    if ($result->get_status() !== 200) throw new RuntimeException(wp_json_encode($result->get_data()));
    $repriced = wc_get_order($repriced->get_id());
    evolution((float) $repriced->get_total() === 115.0 && $repriced->get_meta('_rak_payment_choice') === 'card' &&
        $result->get_data()['id'] === (int) $repricedRow->id, 'revisão altera preço e meio no mesmo pedido');


    [$manual, $toCancel] = $seed([$repriceLine], $account);
    $cancel = new WP_REST_Request('POST', '/re-almeida/v1/account/orders/' . $manual->id . '/cancel');
    $cancel->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    evolution(rest_do_request($cancel)->get_status() === 200 &&
        wc_get_order($toCancel->get_id())->has_status('cancelled'), 'titular pode cancelar pedido sem tentativa externa');
} finally {
    wp_set_current_user(0);
    unset($_COOKIE[LOGGED_IN_COOKIE]);
    foreach ($rows as $id) {
        $wpdb->delete(Accounts::table('notifications'), ['request_id' => $id]);
        $wpdb->delete(Accounts::table('vouchers'), ['request_id' => $id]);
        $wpdb->delete(Accounts::table('requests'), ['id' => $id]);
    }
    foreach ($orders as $order) $order->delete(true);
    foreach ($users as $user) if (is_int($user)) wp_delete_user($user);
    foreach ($races as $race) wp_delete_post($race, true);
}
