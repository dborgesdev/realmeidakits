<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class KitOrders {
    public static function boot(): void {
        add_filter('site_status_tests', static function (array $tests): array {
            if (current_user_can('manage_options') && current_user_can('view_site_health_checks')) {
                $tests['direct']['rak_checkout'] = [
                    'label' => 'Checkout Re Almeida Kits',
                    'test' => [self::class, 'siteHealth'],
                ];
            }
            return $tests;
        });
        add_action('before_woocommerce_pay_form', static function ($order): void {
            if (!$order instanceof \WC_Order || (int) $order->get_customer_id() !== get_current_user_id()) return;
            $id = (int) $order->get_meta('_rak_request_id');
            if ($id) printf('<p><a class="button" href="%s">← Voltar à revisão do pedido</a></p>',
                esc_url(PublicPages::url('/solicitacao/revisao?pedido=' . $id)));
        });
        add_action('woocommerce_thankyou', static function (int $id): void {
            $order = wc_get_order($id);
            $request = $order ? (int) $order->get_meta('_rak_request_id') : 0;
            if (!$request || !is_user_logged_in() || (int) $order->get_customer_id() !== get_current_user_id()) return;
            $row = KitOrderRepository::get($request);
            if (!$row || (int) $row->order_id !== $id || (int) $row->owner_id !== get_current_user_id()) return;
            $snapshot = json_decode($row->snapshot, true) ?: [];
            echo '<section class="rak-order-next"><h2>Sua solicitação de retirada</h2><ul>';
            foreach (RequestOperations::lines($row, $snapshot) as $line) {
                printf('<li><strong>%s</strong> · %s</li>', esc_html($line['race']), esc_html($line['participant']));
            }
            echo '</ul>';
            echo RequestQueue::paid($order)
                ? '<p>Consulte a situação dos documentos e a liberação do voucher em Meus pedidos.</p>'
                : '<p>Consulte a situação do pagamento e as opções disponíveis em Meus pedidos.</p>';
            printf('<a class="button" href="%s">Acompanhar pedido</a></section>',
                esc_url(PublicPages::url('/acompanhamento?pedido=' . $request)));
        });
        add_action('rest_api_init', static function (): void {
            $permission = [RequestDrafts::class, 'permission'];
            register_rest_route('re-almeida/v1', '/account/orders/coupon', [
                'methods' => 'POST', 'permission_callback' => $permission, 'callback' => [self::class, 'quoteCoupon'],
            ]);
            register_rest_route('re-almeida/v1', '/account/orders/(?P<id>[1-9][0-9]*)/review', [
                'methods' => ['GET', 'POST'], 'permission_callback' => $permission, 'callback' => [self::class, 'review'],
            ]);
            register_rest_route('re-almeida/v1', '/account/orders/pending', [
                'methods' => 'GET', 'permission_callback' => $permission, 'callback' => [self::class, 'hasPending'],
            ]);
            register_rest_route('re-almeida/v1', '/account/orders', [
                ['methods' => 'GET', 'permission_callback' => $permission, 'callback' => [self::class, 'history']],
                ['methods' => 'POST', 'permission_callback' => $permission, 'callback' => [self::class, 'submit']],
            ]);
        });
    }

    private static function product(?string &$issue = null): ?\WC_Product {
        $issue = 'Defina RAK_ENABLE_WOOCOMMERCE_REQUESTS como true após configurar o produto e o checkout.';
        if (!defined('RAK_ENABLE_WOOCOMMERCE_REQUESTS') || RAK_ENABLE_WOOCOMMERCE_REQUESTS !== true) return null;
        $issue = 'Ative o WooCommerce.';
        if (!function_exists('wc_get_product')) return null;
        $issue = 'A tabela de solicitações não está disponível. Confira a migração do plugin e as permissões do banco.';
        if (!KitOrderRepository::ready()) return null;
        $issue = 'Configure a moeda do WooCommerce como BRL.';
        if (get_woocommerce_currency() !== 'BRL') return null;
        $issue = 'Selecione uma página pública e publicada para o checkout e configure o endpoint de pagamento do pedido no WooCommerce.';
        $checkout = wc_get_page_id('checkout');
        $page = $checkout > 0 ? get_post($checkout) : null;
        if (!$page || $page->post_type !== 'page' || $page->post_status !== 'publish' || $page->post_password ||
            get_option('woocommerce_checkout_pay_endpoint', 'order-pay') === '') return null;
        $issue = 'Desative o modo Em breve da loja para permitir acesso dos clientes ao checkout.';
        if (get_option('woocommerce_coming_soon') === 'yes') return null;
        $issue = 'Defina RAK_WOOCOMMERCE_SERVICE_PRODUCT_ID com o ID de um produto simples, virtual, publicado e sem gestão de estoque.';
        $id = defined('RAK_WOOCOMMERCE_SERVICE_PRODUCT_ID') ? absint(RAK_WOOCOMMERCE_SERVICE_PRODUCT_ID) : 0;
        $product = $id > 0 ? wc_get_product($id) : false;
        if (!$product || !$product->is_type('simple') || !$product->is_virtual() ||
            $product->managing_stock() || $product->get_status() !== 'publish') return null;
        $issue = null;
        return $product;
    }

    public static function siteHealth(): array {
        $issue = 'Diagnóstico restrito à administração.';
        if (current_user_can('manage_options') && current_user_can('view_site_health_checks')) self::product($issue);
        return [
            'label' => $issue ? 'Checkout Re Almeida Kits precisa de configuração' : 'Checkout Re Almeida Kits pronto para criar pedidos',
            'status' => $issue ? 'critical' : 'good',
            'badge' => ['label' => 'Re Almeida Kits', 'color' => 'blue'],
            'description' => '<p>' . esc_html($issue ?? 'Homologue o pagamento nativo com os meios configurados em ambiente de teste.') . '</p>',
            'actions' => '',
            'test' => 'rak_checkout',
        ];
    }

    public static function quoteCoupon(\WP_REST_Request $request) {
        $input = $request->get_json_params();
        $owner = NativeSession::user($request);
        $current = RequestDrafts::load($owner);
        if (strlen($request->get_body()) > 2048 || !is_string($input['coupon'] ?? null) ||
            empty($current['draft']) || !empty($current['submitted']) || $current['version'] !== ($input['version'] ?? null)) {
            return Identity::error('Salve a versão atual da solicitação antes de aplicar o cupom.', 409);
        }
        $product = self::product();
        if (!$product) return Identity::error('O checkout do serviço ainda não foi habilitado neste ambiente.', 503);
        $method = $request->get_json_params()['paymentMethod'] ?? 'pix';
        if (!is_string($method)) return Identity::error('Forma de pagamento inválida.');
        $quote = CheckoutInput::validate($owner, json_decode(wp_json_encode($current['draft']), true), $method);
        if (is_wp_error($quote)) return $quote;
        $pending = RequestFinance::pending($owner, $quote);
        if ($pending) {
            $previous = json_decode($pending->snapshot, true)['coupon'] ?? null;
            if ($previous && (json_decode($pending->snapshot, true)['paymentMethod'] ?? 'pix') === $method && $previous['code'] === wc_format_coupon_code(trim($input['coupon']))) return $previous;
            return Identity::error('Já existe um pedido para esta solicitação. Retome o pagamento em Meus pedidos.', 409);
        }
        return Coupons::quote(self::order($owner, $product, $quote), $quote['total'], $input['coupon']);
    }

    public static function submit(\WP_REST_Request $request) {
        if (strlen($request->get_body()) > 2048) return Identity::error('Dados excedem o limite permitido.', 413);
        $version = $request->get_json_params()['version'] ?? null;
        $expected = $request->get_json_params()['expectedCents'] ?? null;
        $code = $request->get_json_params()['coupon'] ?? '';
        $method = $request->get_json_params()['paymentMethod'] ?? 'pix';
        if (!in_array($method, ['pix', 'card'], true)) return Identity::error('Forma de pagamento inválida.');
        if (!is_string($code) || !is_int($version) || !is_int($expected)) return Identity::error('Informe a versão salva e o valor exibido.');
        $owner = NativeSession::user($request);
        return Accounts::locked('draft_' . $owner, static function () use ($version, $expected, $owner, $code, $method) {
            $current = RequestDrafts::load($owner);
            if (empty($current['key'])) return Identity::error('Salve o rascunho antes de finalizar.', 409);
            if (!KitOrderRepository::ready() || !function_exists('wc_get_order')) {
                return Identity::error('O checkout do serviço ainda não foi habilitado neste ambiente.', 503);
            }
            $existing = KitOrderRepository::find($owner, $current['key']);
            if (!$existing) $existing = KitOrderRepository::get((int) get_user_meta($owner, '_rak_draft_order_' . $current['key'], true));
            if ($existing) return self::resume($owner, $existing);
            if ($current['version'] !== $version || !$current['draft']) return Identity::error('O rascunho mudou. Confira a versão salva.', 409);
            $product = self::product();
            if (!$product) return Identity::error('O checkout do serviço ainda não foi habilitado neste ambiente.', 503);

            $quote = CheckoutInput::validate($owner, json_decode(wp_json_encode($current['draft']), true), $method);
            if (is_wp_error($quote)) return $quote;
            return RaceRegistrations::locked(static function () use ($quote, $owner, $current, $product, $code, $expected, $method) {
                $pending = RequestFinance::pending($owner, $quote);
                if (RaceRegistrations::conflicts($quote['lines'], true, (int) ($pending->id ?? 0))) {
                    return Identity::error(RaceRegistrations::DUPLICATE, 409);
                }
                if ($pending) {
                    $previous = json_decode($pending->snapshot, true) ?: [];
                    $previousCode = $previous['coupon']['code'] ?? '';
                    $previousTotal = $previous['coupon']['total'] ?? $previous['total'] ?? null;
                    if (($previous['paymentMethod'] ?? 'pix') !== $method || $previousCode !== ($code === '' ? '' : wc_format_coupon_code(trim($code))) || $previousTotal !== $expected) {
                        return Identity::error('Já existe um pedido para esta solicitação. Retome o pagamento em Meus pedidos.', 409);
                    }
                    update_user_meta($owner, '_rak_draft_order_' . $current['key'], (int) $pending->id);
                    return self::resume($owner, $pending);
                }
                $order = self::order($owner, $product, $quote);
                if ($code !== '') {
                    $discount = Coupons::quote($order, $quote['total'], $code);
                    if (is_wp_error($discount)) return $discount;
                    $quote['coupon'] = $discount;
                }
                if (($quote['coupon']['total'] ?? $quote['total']) !== $expected) {
                    return Identity::error('O valor mudou. Confira o total e aplique o cupom novamente, se necessário.', 409);
                }
                if (RequestFinance::inProgress($owner, $quote['lines'])) {
                    return Identity::error(RaceRegistrations::DUPLICATE, 409);
                }
                if ($expected > 0 && !PaymentLifecycle::configured($method)) {
                    return Identity::error('Esta forma de pagamento está indisponível no momento.', 503);
                }
                return self::create($owner, $current['key'], $order, $quote);
            });
        });
    }

    private static function order(int $owner, \WC_Product $product, array $quote): \WC_Order {
        $order = new \WC_Order();
        $order->set_created_via('re-almeida-kits');
        $order->set_customer_id($owner);
        $order->set_currency('BRL');
        $customer = new \WC_Customer($owner);
        $order->set_address($customer->get_billing(), 'billing');
        $names = preg_split('/\s+/', $quote['responsible']['name'], 2);
        $order->set_billing_first_name($names[0]);
        $order->set_billing_last_name($names[1] ?? '');
        $order->set_billing_email($quote['responsible']['email']);
        $order->set_billing_phone($quote['responsible']['phone']);
        foreach ($quote['lines'] as $line) {
            $amount = sprintf('%d.%02d', intdiv($line['cents'], 100), $line['cents'] % 100);
            $item = new \WC_Order_Item_Product();
            $item->set_product($product);
            $item->set_name($line['race'] . ' · serviço de retirada');
            $item->set_quantity(1);
            $item->set_subtotal($amount);
            $item->set_total($amount);
            $item->add_meta_data('_rak_participant_id', $line['participantId'], true);
            $item->add_meta_data('_rak_race_id', $line['raceId'], true);
            $item->add_meta_data('_rak_modality', $line['modality'], true);
            if ($line['registration'] !== '') $item->add_meta_data('_rak_registration', $line['registration'], true);
            foreach (['kitType', 'size', 'pickup', 'baseCents', 'additionalCents'] as $field) {
                if (($line[$field] ?? null) !== null && $line[$field] !== '') $item->add_meta_data('_rak_' . $field, $line[$field], true);
            }
            $order->add_item($item);
        }
        return $order;
    }

    private static function create(int $owner, string $key, \WC_Order $order, array $quote) {
        $quote['acceptedAt'] = gmdate('c');
        $id = KitOrderRepository::reserve($owner, $key, $quote);
        if (!$id) return Identity::error('Não foi possível reservar a solicitação.', 503);
        try {
            $order->add_meta_data('_rak_request_id', $id, true);
            PaymentLifecycle::register($order, $quote['paymentMethod'], $quote['lines']);
            $order->calculate_totals();
            if (isset($quote['coupon'])) {
                $applied = Coupons::apply($order, $quote['coupon']['code']);
                if (is_wp_error($applied)) {
                    $order->delete(true);
                    KitOrderRepository::discardUnattached($id);
                    return $applied;
                }
                $coupon = new \WC_Coupon($quote['coupon']['code']);
                $coupon->update_meta_data('_rak_coupon_order', '1');
                $coupon->save_meta_data();
            }
            $total = (string) $order->get_subtotal();
            $actual = preg_match('/^(\d+)(?:\.(\d{1,2}))?$/D', $total, $parts)
                ? (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0') : null;
            $free = isset($quote['coupon']) && (float) $order->get_total() === 0.0;
            if ($free) {
                $held = Coupons::holdForPayment($order);
                if (is_wp_error($held)) {
                    $order->delete(true);
                    KitOrderRepository::discardUnattached($id);
                    return $held;
                }
            }
            if ($actual !== $quote['total'] || (isset($quote['coupon']) && (int) round((float) $order->get_total() * 100) !== $quote['coupon']['total']) || !$order->get_id() || !KitOrderRepository::attach($id, $order->get_id())) {
                NotificationQueue::alert('order-create:' . $id, 'Solicitação ' . $id . ' exige conciliação do vínculo WooCommerce. Não recriar ou cobrar sem conferir.', $id);
                return Identity::error('O pedido aguarda conferência. Nenhum novo pedido será criado em outra tentativa.', 409);
            }
            if (!$free) PaymentLifecycle::schedule($id, $order);
            if ($free && (!$order->payment_complete() || !RequestQueue::paid(wc_get_order($order->get_id())))) {
                NotificationQueue::alert('order-free:' . $id, 'Pedido sem pagamento ' . $id . ' aguarda confirmação no WooCommerce.', $id);
                return Identity::error('O pedido sem pagamento aguarda conferência. Consulte Meus pedidos.', 409);
            }
            return self::result($order, $id);
        } catch (\Throwable) {
            NotificationQueue::alert('order-create:' . $id, 'Solicitação ' . $id . ' interrompida durante a criação do pedido. Conferir o WooCommerce antes de nova cobrança.', $id);
            // A reserved request is never retried blindly after an uncertain WooCommerce write.
            return Identity::error('O pedido aguarda conferência. Nenhum novo pedido será criado em outra tentativa.', 409);
        }
    }

    private static function resume(int $owner, object $row) {
        $order = $row->order_id ? wc_get_order((int) $row->order_id) : null;
        if (!$order || $order->get_customer_id() !== $owner) {
            return Identity::error('O pedido aguarda conferência. Consulte o atendimento.', 409);
        }
        return self::result($order, (int) $row->id);
    }

    private static function result(\WC_Order $order, int $requestId): array {
        $row = KitOrderRepository::get($requestId);
        $payable = $row && RequestFinance::payable($row, $order);
        return [
            'id' => $requestId,
            'number' => $order->get_order_number(),
            'deadline' => PaymentLifecycle::deadline($order) ?: null,
            'cancellable' => PaymentLifecycle::canCancel($order),
            'reconcilable' => PaymentLifecycle::canReconcile($order),
            'expired' => (bool) $order->get_meta('_rak_expired') || (PaymentLifecycle::expired($order) && PaymentLifecycle::cancellable($order)),
            'attempted' => PaymentLifecycle::attempted($order),
            'checkoutUrl' => $payable ? $order->get_checkout_payment_url() : null,
            'paymentNotice' => !$payable && !RequestQueue::paid($order) && !PaymentLifecycle::canReconcile($order) ?
                'Este pedido não está disponível para retomar pagamento. Se já pagou ou tem dúvidas, procure o atendimento para conferir a situação.' : null,
        ];
    }

    public static function review(\WP_REST_Request $request) {
        $owner = NativeSession::user($request);
        $id = (int) $request['id'];
        $read = static function () use ($owner, $id) {
            if (!KitOrderRepository::ready() || !function_exists('wc_get_order')) return Identity::error('Pedido não encontrado.', 404);
            $row = KitOrderRepository::get($id);
            $order = $row && (int) $row->owner_id === $owner ? RequestQueue::order($row) : null;
            if (!$order || (int) $order->get_customer_id() !== $owner) return Identity::error('Pedido não encontrado.', 404);
            $snapshot = json_decode($row->snapshot, true) ?: [];
            return [$row, $order, $snapshot];
        };
        if ($request->get_method() === 'GET') {
            $data = $read();
            if (is_wp_error($data)) return $data;
            [, $order, $snapshot] = $data;
            return self::result($order, $id) + [
                'method' => $snapshot['paymentMethod'] ?? null, 'coupon' => $snapshot['coupon'] ?? null,
                'total' => $order->get_total(), 'responsible' => $snapshot['responsible']['name'] ?? '',
                'lines' => array_map(static function ($line) {
                    return array_intersect_key($line, array_flip(['participant', 'race', 'modality', 'registration',
                        'kitType', 'size', 'pickup', 'cents', 'paymentPrices', 'documentRequirements', 'distance',
                        'additionalPickup', 'additionalPickupDetails']));
                }, $snapshot['lines'] ?? []),
                'editable' => PaymentLifecycle::cancellable($order) && !PaymentLifecycle::expired($order) &&
                    !empty($snapshot['paymentMethod']) && !empty($snapshot['lines'][0]['paymentPrices']),
            ];
        }
        if (strlen($request->get_body()) > 2048) return Identity::error('Dados excedem o limite permitido.', 413);
        $input = $request->get_json_params();
        $method = $input['paymentMethod'] ?? '';
        $code = $input['coupon'] ?? '';
        $expected = $input['expectedCents'] ?? null;
        if (!in_array($method, ['pix', 'card'], true) || !is_string($code) ||
            ($expected !== null && !is_int($expected))) return Identity::error('Revise a forma de pagamento e o valor.');
        return RaceRegistrations::locked(static function () use ($read, $owner, $id, $method, $code, $expected) {
            $data = $read();
            if (is_wp_error($data)) return $data;
            [$row, $order, $quote] = $data;
            if (!PaymentLifecycle::cancellable($order) || !RequestFinance::payable($row, $order) ||
                empty($quote['paymentMethod'])) return Identity::error('O pedido está em conferência ou o prazo terminou.', 409);
            $quote['paymentMethod'] = $method;
            unset($quote['coupon']);
            $quote['total'] = 0;
            foreach ($quote['lines'] as &$line) {
                $price = $line['paymentPrices'][$method] ?? null;
                if (!$price) return Identity::error('Uma das inscrições não oferece esta forma de pagamento.');
                $line['baseCents'] = $price['base'];
                $line['additionalCents'] = $price['extra'];
                $quote['total'] += $line['cents'] = $price['base'] + $price['extra'];
            }
            unset($line);
            $product = self::product();
            if (!$product) return Identity::error('Pagamento indisponível no momento.', 503);
            $preview = self::order($owner, $product, $quote);
            $discount = $code !== '' ? Coupons::quote($preview, $quote['total'], $code) :
                ['code' => '', 'subtotal' => $quote['total'], 'discount' => 0, 'total' => $quote['total']];
            if (is_wp_error($discount) || $expected === null) return $discount;
            if ($expected !== $discount['total']) return Identity::error('O total mudou. Confira os valores atualizados.', 409);
            if ($expected > 0 && !PaymentLifecycle::configured($method)) return Identity::error('Esta forma de pagamento está indisponível no momento.', 503);
            if (RaceRegistrations::conflicts(RequestFinance::registrationLines($row, $quote), true, $id)) {
                return Identity::error(RaceRegistrations::DUPLICATE, 409);
            }
            $items = array_values($order->get_items());
            if (count($items) !== count($quote['lines'])) return Identity::error('O pedido aguarda conferência.', 409);
            foreach ($items as $index => $item) {
                $line = $quote['lines'][$index];
                if ((string) $item->get_meta('_rak_race_id') !== (string) $line['raceId'] ||
                    (int) $item->get_meta('_rak_participant_id') !== (int) $line['participantId']) {
                    return Identity::error('O pedido aguarda conferência.', 409);
                }
            }
            $order->update_meta_data('_rak_payment_updating', 'yes');
            $order->save_meta_data();
            try {
                foreach ($order->get_items('coupon') as $itemId => $item) $order->remove_item($itemId);
                foreach ($items as $index => $item) {
                    $line = $quote['lines'][$index];
                    $amount = wc_format_decimal($line['cents'] / 100, 2);
                    $item->set_subtotal($amount);
                    $item->set_total($amount);
                    $item->update_meta_data('_rak_baseCents', $line['baseCents']);
                    $item->update_meta_data('_rak_additionalCents', $line['additionalCents']);
                    $item->save();
                }
                $order->update_meta_data('_rak_payment_choice', $method);
                $order->calculate_totals();
                if ($discount['code'] !== '') {
                    $applied = Coupons::apply($order, $discount['code']);
                    if (is_wp_error($applied)) throw new \RuntimeException('Cupom indisponível após revisão.');
                    $coupon = new \WC_Coupon($discount['code']);
                    $coupon->update_meta_data('_rak_coupon_order', '1');
                    $coupon->save_meta_data();
                    $quote['coupon'] = $discount;
                }
                if ((int) round((float) $order->get_total() * 100) !== $expected || !KitOrderRepository::replaceSnapshot($row, $quote)) {
                    throw new \RuntimeException('Total divergente após revisão.');
                }
                if ($expected === 0) {
                    $held = Coupons::holdForPayment($order);
                    if (is_wp_error($held) || !$order->payment_complete() || !RequestQueue::paid(wc_get_order($order->get_id()))) {
                        throw new \RuntimeException('Não foi possível confirmar o pedido sem cobrança.');
                    }
                }
                $order->delete_meta_data('_rak_payment_updating');
                $order->save_meta_data();
                return self::result($order, $id);
            } catch (\Throwable) {
                NotificationQueue::alert('order-reprice:' . $id, 'Revisão do pedido exige conciliação antes de pagamento.', $id);
                return Identity::error('O pedido aguarda conferência. Consulte Meus pedidos.', 409);
            }
        });
    }

    public static function hasPending(\WP_REST_Request $request): array {
        if (!KitOrderRepository::ready() || !function_exists('wc_get_order')) return ['pending' => false];
        $owner = NativeSession::user($request);
        $before = 0;
        do {
            $rows = KitOrderRepository::rows($owner, $before);
            foreach ($rows as $row) {
                $order = RequestQueue::order($row);
                if ($order && (int) $order->get_customer_id() === $owner && RequestFinance::payable($row, $order)) return ['pending' => true];
            }
            if ($rows) $before = (int) end($rows)->id;
        } while (count($rows) === 20);
        return ['pending' => false];
    }

    public static function history(\WP_REST_Request $request): array {
        $owner = NativeSession::user($request);
        if (!KitOrderRepository::ready() || !function_exists('wc_get_order')) return ['enabled' => false, 'orders' => []];
        $orders = [];
        $filter = $request['filter'];
        $before = absint($request['before']);
        $next = null;
        do {
            $rows = KitOrderRepository::rows($owner, $before);
            foreach ($rows as $row) {
                $before = (int) $row->id;
                $snapshot = json_decode($row->snapshot, true);
                $order = $row->order_id ? wc_get_order((int) $row->order_id) : null;
                if (!$order || $order->get_customer_id() !== $owner) {
                    if ($filter === 'pending') continue;
                    $orders[] = [
                        'id' => (int) $row->id, 'number' => null, 'checkoutUrl' => null,
                        'createdAt' => $row->created_at, 'total' => ($snapshot['coupon']['total'] ?? $snapshot['total'] ?? 0) / 100,
                        'currency' => 'BRL', 'paymentStatus' => 'unavailable', 'paid' => false,
                        'refunded' => 0, 'lines' => self::historyLines($row, $snapshot ?: [], false),
                    ];
                    if (count($orders) === 20) { $next = $before; break 2; }
                    continue;
                }
                $awaiting = RequestFinance::payable($row, $order);
                $processing = $order->has_status('on-hold') || ($order->has_status('pending') && PaymentLifecycle::attempted($order));
                if (($filter === 'pending' && !$awaiting) || ($filter === 'finished' && ($awaiting || $processing))) continue;
                $orders[] = self::result($order, (int) $row->id) + [
                    'createdAt' => $row->created_at,
                    'total' => $order->get_total(),
                    'currency' => $order->get_currency(),
                    'paymentStatus' => $order->get_status(),
                    'paid' => RequestQueue::paid($order),
                    'refunded' => $order->get_total_refunded(),
                    'groups' => OrderGroups::groups($row, $order),
                    'lines' => self::historyLines($row, $snapshot ?: [], RequestQueue::paid($order), $order),
                ];
                if (count($orders) === 20) { $next = $before; break 2; }
            }
        } while (count($rows) === 20);
        return ['enabled' => self::product() !== null, 'orders' => $orders, 'next' => $next];
    }

    private static function historyLines(object $row, array $snapshot, bool $editable, $order = null): array {
        Vouchers::sync($row);
        $lines = RequestOperations::lines($row, $snapshot);
        return array_map(static function (array $line, int $index) use ($row, $snapshot, $editable, $order): array {
            $voucher = VoucherRepository::get((int) $row->id, $index);
            $line['pickupStatus'] = Vouchers::pickupStatus($line, $voucher);
            return ['cancelled' => RequestOperations::cancelled($line, $order)] +
                OrderDocuments::describe((int) $row->owner_id, $snapshot, $line, $index, $editable) +
                ['voucher' => Vouchers::describe($voucher)];
        }, $lines, array_keys($lines));
    }
}
