<?php
/** DEMONSTRAÇÃO: native coupon and text contracts against disposable loopback WooCommerce only. */
$_SERVER['HTTP_X_RAK_QA_CHECKOUT'] = '1';
require $argv[1] . '/wp-load.php';
if (wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1' || !class_exists('WC_Coupon')) exit(2);
use ReAlmeida\Kits\{Coupons, Rest};
add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);
function acceptance($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo "OK $message\n";
}

$orders = [];
$coupons = [];
$product = new WC_Product_Simple();
$product->set_name('DEMONSTRAÇÃO — serviço de retirada');
$product->set_virtual(true);
$product->set_tax_status('none');
$product->set_regular_price('50.00');
$product->save();
$race = wp_insert_post(['post_title' => 'DEMONSTRAÇÃO &#8211; &#xE9; &copy;', 'post_type' => 'corrida']);
try {
    acceptance(Rest::project(get_post($race))['name'] === 'DEMONSTRAÇÃO – é ©', 'entidades decimais, hexadecimais e nomeadas na projeção');
    acceptance(apply_filters('woocommerce_registration_redirect', wc_get_page_permalink('myaccount')) === 'http://127.0.0.1:8097/conta/', 'retorno padrão de cadastro');
    $_POST['rak_return'] = '/solicitacao/revisao';
    acceptance(apply_filters('woocommerce_registration_redirect', '') === '/solicitacao/revisao', 'retorno legítimo de cadastro');
    unset($_POST['rak_return']);

    $make = static function (string $type, int $amount, int $limit = 0) use ($product, &$coupons): WC_Coupon {
        $coupon = new WC_Coupon();
        $coupon->set_code('demo-' . wp_generate_uuid4());
        $coupon->set_discount_type($type);
        $coupon->set_amount($amount);
        $coupon->set_usage_limit($limit);
        $coupon->set_product_ids([$product->get_id()]);
        $coupon->save();
        $coupons[] = $coupon;
        return $coupon;
    };
    $order = static function () use ($product): WC_Order {
        $order = new WC_Order();
        $order->add_meta_data('_rak_request_id', PHP_INT_MAX);
        foreach ([35, 65] as $amount) {
            $item = new WC_Order_Item_Product();
            $item->set_product($product);
            $item->set_quantity(1);
            $item->set_subtotal($amount);
            $item->set_total($amount);
            $order->add_item($item);
        }
        return $order;
    };
    $fixed = $make('fixed_cart', 18);
    $percent = $make('percent', 12, 1);
    $full = $make('fixed_cart', 150);
    $pending = $order();
    acceptance(Coupons::quote($pending, 10000, $fixed->get_code())['total'] === 8200, 'cupom nativo sem marcador e valor fixo com dois serviços');
    acceptance(Coupons::quote($pending, 10000, $percent->get_code())['total'] === 8800, 'percentual com dois serviços');
    acceptance(Coupons::quote($pending, 10000, $full->get_code())['total'] === 0, 'desconto limitado ao subtotal');
    acceptance(is_wp_error(Coupons::quote($pending, 10000, 'demo-inexistente')), 'código desconhecido');
    $fixed->set_date_expires(time() - 86400);
    $fixed->save();
    acceptance(Coupons::quote($pending, 10000, $fixed->get_code())->get_error_message() === 'Este cupom está vencido.', 'cupom vencido');
    $fixed->set_date_expires(null);
    $fixed->update_meta_data('_rak_coupon_disabled', '1');
    $fixed->save();
    acceptance(Coupons::quote($pending, 10000, $fixed->get_code())->get_error_message() === 'Este cupom não está disponível.', 'cupom inativo');
    $pending->calculate_totals();
    $orders[] = $pending;
    Coupons::apply($pending, $percent->get_code());
    acceptance((float) $pending->get_total() === 88.0 && (float) $pending->get_discount_total() === 12.0, 'total e linha nativa do pedido');
    acceptance((new WC_Coupon($percent->get_id()))->get_usage_count() === 0, 'pedido pendente sem consumo definitivo');
    $rival = $order();
    $rival->calculate_totals();
    $orders[] = $rival;
    Coupons::apply($rival, $percent->get_code());
    acceptance(!is_wp_error(Coupons::holdForPayment($pending)), 'reserva nativa da última utilização');
    acceptance(!is_wp_error(Coupons::holdForPayment($pending)), 'retomada mantém a mesma reserva');
    acceptance(is_wp_error(Coupons::holdForPayment($rival)), 'outra tentativa não pega a última utilização');
    $pending->update_status('failed');
    acceptance(!is_wp_error(Coupons::holdForPayment($rival)), 'recusa libera reserva para outra tentativa');
    wc_release_coupons_for_order($rival);
    $pending->update_status('on-hold');
    acceptance((new WC_Coupon($percent->get_id()))->get_usage_count() === 0, 'pedido em espera sem consumo definitivo');
    $pending->payment_complete();
    $pending->payment_complete();
    acceptance((new WC_Coupon($percent->get_id()))->get_usage_count() === 1, 'pagamento repetido contabiliza uma utilização');
    acceptance(Coupons::quote($order(), 10000, $percent->get_code())->get_error_message() === 'Este cupom atingiu o limite de utilizações.', 'cupom esgotado');
    $pending->update_status('cancelled');
    acceptance((new WC_Coupon($percent->get_id()))->get_usage_count() === 0, 'cancelamento libera utilização');
    $personal = $make('percent', 5);
    $personal->set_usage_limit_per_user(1);
    $personal->save();
    $forSameCustomer = [];
    for ($i = 0; $i < 2; $i++) {
        $attempt = $order();
        $attempt->set_customer_id(1);
        $attempt->set_billing_email('demonstracao@example.invalid');
        $attempt->calculate_totals();
        acceptance(Coupons::apply($attempt, $personal->get_code()) === true, 'pedido com cupom nativo limitado por cliente');
        $orders[] = $attempt;
        $forSameCustomer[] = $attempt;
    }
    acceptance(Coupons::holdForPayment($forSameCustomer[0]) === true &&
        Coupons::holdForPayment($forSameCustomer[0]) === true, 'retomada preserva a reserva por cliente');
    acceptance(is_wp_error(Coupons::holdForPayment($forSameCustomer[1])), 'limite por cliente impede segunda reserva');
    wc_release_coupons_for_order($forSameCustomer[0]);

    $zero = $order();
    $zero->calculate_totals();
    $orders[] = $zero;
    Coupons::apply($zero, $full->get_code());
    $zero->payment_complete();
    acceptance(!$zero->needs_payment() && (float) $zero->get_total() === 0.0 && $zero->get_date_paid(), 'pedido integralmente descontado sem gateway');
} finally {
    foreach ($orders as $order) $order->delete(true);
    foreach ($coupons as $coupon) $coupon->delete(true);
    $product->delete(true);
    wp_delete_post($race, true);
}
