<?php
/** DEMONSTRAÇÃO. Run in the disposable local WordPress/WooCommerce fixture. */
require $argv[1] . '/wp-load.php';
if (wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1' || !class_exists('WC_Order')) exit(2);
require_once ABSPATH . 'wp-admin/includes/user.php';

use ReAlmeida\Kits\{Accounts, KitOrderRepository, RaceRegistrations, Repository, RequestEdit, RequestExport,
    RequestOperations, RequestQueue, RequestView, Schema, VoucherPickup, VoucherRepository};

function verify(bool $result, string $description): void {
    if (!$result) throw new RuntimeException($description);
    echo "OK $description\n";
}

function demoCpf(string $base): string {
    for ($n = 9; $n <= 10; $n++) {
        $sum = 0;
        for ($i = 0; $i < $n; $i++) $sum += (int) $base[$i] * ($n + 1 - $i);
        $base .= (string) (($sum * 10 % 11) % 10);
    }
    return $base;
}

add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
global $wpdb;
$admin = (int) get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0];
$login = 'demo-request-' . wp_generate_uuid4();
$staff = wp_create_user($login, wp_generate_password(), $login . '@example.invalid');
$operator = get_user_by('id', $staff);
$operator->add_cap(RequestOperations::CAPABILITY);
$race = wp_insert_post(['post_type' => 'corrida', 'post_status' => 'publish', 'post_title' => 'Corrida DEMONSTRAÇÃO']);
$orders = $requests = [];

try {
    $config = Schema::validate([
        'status' => 'open', 'officialEnabled' => true, 'appaiEnabled' => true, 'shirtEnabled' => true, 'numberEnabled' => true,
        'requireRegistration' => true, 'requireMembership' => true,
        'officialCents' => 2400, 'shirtCents' => 3000, 'numberCents' => 1800, 'sizes' => ['M', 'G'], 'shirtImageId' => 0,
        'distances' => [
            ['id' => 'demo-o', 'label' => '5 km', 'modality' => 'oficial'],
            ['id' => 'demo-a', 'label' => '10 km', 'modality' => 'appai'],
        ],
    ]);
    if (is_wp_error($config)) throw new RuntimeException($config->get_error_message());
    Repository::save($race, $config);
    $people = $lines = [];
    foreach (['oficial', 'appai'] as $index => $modality) {
        $person = ['name' => 'Participante DEMONSTRAÇÃO ' . ($index + 1), 'cpf' => demoCpf('00000000' . ($index + 1)),
            'email' => 'demo@example.invalid', 'phone' => '21900000000', 'birthDate' => '1991-03-01'];
        $item = ['raceId' => (string) $race, 'modality' => $modality, 'registration' => $index ? '' : '00007',
            'membership' => $index ? '00009' : '', 'distance' => $index ? '10 km' : '5 km',
            'kit' => $index ? 'camiseta' : '', 'size' => $index ? 'M' : '', 'documents' => []];
        $people[] = ['directoryId' => $index + 1, 'person' => $person, 'items' => [$item]];
        $lines[] = ['participantId' => $index + 1, 'participant' => $person['name'], 'cpf' => $person['cpf'],
            'race' => 'Corrida DEMONSTRAÇÃO', 'cents' => $index ? 3000 : 2400, 'documentStatus' => 'not_required',
            'pickupStatus' => 'pending', 'bib' => '0003'] + array_diff_key($item, ['membership' => true, 'documents' => true]);
    }
    $seed = static function (array $people, array $lines) use ($admin, $race, &$orders, &$requests): array {
        $order = wc_create_order(['customer_id' => $admin]);
        $orders[] = $order;
        $order->set_total(54);
        $order->set_status('processing');
        $order->set_date_paid(time());
        $order->set_transaction_id('DEMONSTRACAO-TRANSACAO');
        $order->set_payment_method('bacs');
        $order->set_billing_address_1('Endereço de cobrança DEMONSTRAÇÃO');
        $order->set_customer_note('Observação DEMONSTRAÇÃO');
        $order->save();
        $snapshot = ['responsible' => ['name' => 'Titular do pedido DEMONSTRAÇÃO'], 'paymentMethod' => 'pix',
            'lines' => $lines, 'draft' => ['participants' => $people,
                'acceptedConditions' => [$race => [wp_json_encode(['demo', 2, 'Condição aceita DEMONSTRAÇÃO'])]]]];
        $id = KitOrderRepository::reserve($admin, wp_generate_uuid4(), $snapshot);
        $requests[] = $id;
        if (!$id || !KitOrderRepository::attach($id, $order->get_id())) throw new RuntimeException('Falha no vínculo.');
        return [KitOrderRepository::get($id), $order];
    };
    [$row, $order] = $seed($people, $lines);
    $queue = static fn() => iterator_to_array(RequestQueue::entries(RequestQueue::filters(['request' => (string) $row->id])));
    verify(array_column($queue(), 'registration') === ['00007', '00009'], 'inscrição e matrícula em pedidos legados');
    verify(RequestQueue::registration(['modality' => 'appai', 'registration' => '999'], []) === '', 'ausência mantém identificador vazio');
    $edit = $people[0]['person'] + ['modality' => 'appai', 'appai_membership' => '00008', 'appai_distance' => '10 km',
        'appai_kit' => 'camiseta', 'appai_size' => 'G', 'justification' => 'Correção DEMONSTRAÇÃO'];
    wp_set_current_user($staff);
    $error = RequestEdit::save($row, 0, 0, $edit);
    verify(is_wp_error($error) && $error->get_error_data()['status'] === 403, 'colaboradora mantém acesso operacional, com edição restrita');
    wp_set_current_user($admin);
    verify(is_wp_error(RequestEdit::save($row, 0, 0, $edit)), 'alteração de valor exige confirmação');
    $edit['confirmDifference'] = 'yes';
    verify(is_wp_error(RequestEdit::save($row, 0, 0, array_replace($edit, ['appai_membership' => '']))), 'matrícula exigida na nova modalidade');
    verify(is_wp_error(RequestEdit::save($row, 0, 0, array_replace($edit, ['appai_size' => 'Inexistente']))), 'grade de tamanhos validada');
    verify(is_wp_error(RequestEdit::save($row, 0, 0, array_replace($edit, ['cpf' => $people[1]['person']['cpf']]))), 'CPF e corrida únicos dentro do pedido');
    $edit['name'] = 'Participante corrigido DEMONSTRAÇÃO';
    $edit['cpf'] = demoCpf('000000003');
    $result = RequestEdit::save($row, 0, 0, $edit);
    verify($result === true, is_wp_error($result) ? $result->get_error_message() : 'conversão Kit Oficial → Kit APPAI em pedido pago');
    $entries = $queue();
    $export = new ReflectionMethod(RequestExport::class, 'values');
    $values = $export->invoke(null, $entries[0], false);
    verify(count($values) === 15 && $values[2] === '00008' && $values[6] === 'G' && $values[10] === 'Kit APPAI' &&
        $entries[1]['registration'] === '00009', 'fila e exportação refletem só a linha editada');
    $view = new ReflectionMethod(VoucherPickup::class, 'payload');
    $payload = $view->invoke(null, VoucherRepository::get((int) $row->id, 0));
    verify($payload['participant'] === $edit['name'] && $payload['modality'] === 'APPAI', 'conferência usa participante e modalidade atualizados');
    $pair = ['raceId' => (string) $race, 'cpf' => $edit['cpf']];
    verify(RaceRegistrations::conflicts([$pair], false) === [$pair] &&
        !RaceRegistrations::conflicts([array_replace($pair, ['cpf' => $people[0]['person']['cpf']])], false),
        'CPF corrigido reservado para novas solicitações e CPF anterior liberado');
    $back = array_intersect_key($edit, RequestEdit::PERSON) + ['modality' => 'oficial', 'oficial_registration' => '00010',
        'oficial_distance' => '5 km', 'justification' => 'Revisão DEMONSTRAÇÃO'];
    verify(is_wp_error(RequestEdit::save($row, 0, 1, $back)), 'conversão de volta também exige confirmar diferença');
    $back['confirmDifference'] = 'yes';
    verify(is_wp_error(RequestEdit::save($row, 0, 0, $back)), 'versão desatualizada recusada');
    verify(RequestEdit::save($row, 0, 1, $back) === true, 'conversão Kit APPAI → Kit Oficial em pedido pago');
    $entries = $queue();
    $state = RequestOperations::read($row);
    verify($entries[0]['registration'] === '00010' && $entries[0]['line']['bib'] === '0003' &&
        $state['audit'][0]['actor'] === $admin && $state['audit'][0]['before']['modality'] === 'oficial' &&
        $state['audit'][0]['after']['modality'] === 'appai' && $state['audit'][0]['reason'] === $edit['justification'],
        'histórico da alteração, inscrição e número de peito preservados');
    $current = wc_get_order($order->get_id());
    verify($current->get_total() === $order->get_total() && $current->get_transaction_id() === $order->get_transaction_id() &&
        $current->get_status() === $order->get_status() && $current->get_date_paid()->getTimestamp() === $order->get_date_paid()->getTimestamp() &&
        KitOrderRepository::get((int) $row->id)->snapshot === $row->snapshot, 'pagamento original e snapshot financeiro intactos');
    [$single, $singleOrder] = $seed([$people[1]], [$lines[1]]);
    foreach ([[$row, $current, 'Coletivo'], [$single, $singleOrder, 'Individual']] as [$request, $wc, $type]) {
        $snapshot = json_decode($request->snapshot, true);
        ob_start();
        RequestView::order($request, $snapshot, RequestOperations::lines($request, $snapshot), $wc, static function (): void {});
        $html = ob_get_clean();
        verify(str_contains($html, $type) && str_contains($html, 'Titular do pedido DEMONSTRAÇÃO') &&
            str_contains($html, 'Participante DEMONSTRAÇÃO 2') && str_contains($html, '00009') &&
            str_contains($html, 'Condição aceita DEMONSTRAÇÃO') && str_contains($html, 'DEMONSTRACAO-TRANSACAO') &&
            str_contains($html, 'Endereço de cobrança DEMONSTRAÇÃO') && str_contains($html, 'Observação DEMONSTRAÇÃO') &&
            ($type === 'Individual' || str_contains($html, '00010')), "visualização histórica de pedido $type");
    }
} finally {
    foreach ($requests as $id) {
        $wpdb->delete(Accounts::table('notifications'), ['request_id' => $id]);
        $wpdb->delete(Accounts::table('vouchers'), ['request_id' => $id]);
        $wpdb->delete(Accounts::table('requests'), ['id' => $id]);
        delete_user_meta($admin, '_rak_request_ops_' . $id);
    }
    foreach ($orders as $order) $order->delete(true);
    wp_delete_post($race, true);
    wp_delete_user($staff);
}
