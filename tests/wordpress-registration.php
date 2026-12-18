<?php
/** Run only against the disposable local WordPress/WooCommerce fixture. */
require $argv[1] . '/wp-load.php';
if (wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') exit(1);
use ReAlmeida\Kits\{Accounts, KitOrderRepository, PickupLibrary, RaceRegistrations, Repository, RequestFinance, Schema};
global $wpdb;
$order = wc_create_order(['customer_id' => 1]);
$request = 0;
$location = 0;
$duplicateRace = 0;
$other = null;
$otherRequest = 0;
$cpf = '00000000000'; // Synthetic storage key, deliberately invalid as a real CPF.
$line = ['cpf' => $cpf, 'raceId' => '987654123', 'participantId' => 1];
try {
    $request = KitOrderRepository::reserve(1, wp_generate_uuid4(), ['lines' => [$line]]);
    if (!$request || !KitOrderRepository::attach($request, $order->get_id())) throw new RuntimeException('Falha no vínculo sintético.');
    if (RaceRegistrations::conflicts([$line], false)) throw new RuntimeException('Pedido pendente não pode bloquear o par.');
    if (RaceRegistrations::conflicts([array_replace($line, ['raceId' => '987654124'])], false)) throw new RuntimeException('Outra corrida bloqueada.');
    if (RaceRegistrations::conflicts([array_replace($line, ['cpf' => '11111111111'])], false)) throw new RuntimeException('Outro CPF bloqueado.');
    $order->update_status('on-hold');
    if (!RequestFinance::inProgress(1, [$line]) || RequestFinance::inProgress(1, [$line], $request) ||
        RequestFinance::inProgress(1, [array_replace($line, ['raceId' => '987654124'])])) {
        throw new RuntimeException('Retomada deve distinguir pagamento em andamento e outra corrida.');
    }
    $order->update_status('cancelled');
    if (RaceRegistrations::conflicts([$line], false) || RequestFinance::inProgress(1, [$line])) throw new RuntimeException('Pedido cancelado bloqueou a vaga.');
    $order->set_status('pending');
    $order->set_date_created(time() - 7 * DAY_IN_SECONDS);
    $order->save();
    if (RaceRegistrations::conflicts([$line], true) || !wc_get_order($order->get_id())->has_status('pending')) {
        throw new RuntimeException('Pedido pendente deve liberar o par sem cancelamento automático.');
    }
    $order->set_status('pending');
    $order->save();
    $order->payment_complete();
    if (!RaceRegistrations::conflicts([$line], false)) throw new RuntimeException('Pedido pago não bloqueou o CPF.');
    $race = Schema::validate(['status' => 'open', 'officialEnabled' => true, 'priceCents' => 2600, 'sizes' => ['PP', 'XGG'], 'shirtImageId' => 0,
        'distances' => [['id' => 'distance', 'label' => '5 km', 'modality' => 'oficial']],
        'kits' => [['id' => 'kit', 'label' => 'Opção sintética', 'additionalCents' => 500]]]);
    if (is_wp_error($race)) throw new RuntimeException($race->get_error_message());
    if ($race['officialCents'] !== 2600 || $race['kits'][0]['additionalCents'] !== 500 ||
        $race['sizes'] !== ['PP', 'XGG']) throw new RuntimeException('Preços legados, adicional ou grade não preservados.');
    $location = wp_insert_post(['post_type' => 'rak_pickup', 'post_status' => 'publish', 'post_title' => 'DEMONSTRAÇÃO local']);
    $save = new ReflectionMethod(PickupLibrary::class, 'store');
    $old = $save->invoke(null, $location, 'DEMONSTRAÇÃO local', 'Endereço sintético A', true);
    $new = $save->invoke(null, $location, 'DEMONSTRAÇÃO local', 'Endereço sintético B', false);
    if ($old['id'] !== $new['id'] || $new['version'] !== 2 ||
        get_post_meta($location, '_rak_pickup_1', true)['address'] !== 'Endereço sintético A' ||
        in_array($location, array_column(PickupLibrary::available(), 'libraryId'), true)) {
        throw new RuntimeException('A biblioteca alterou o endereço histórico ou exibiu local inativo.');
    }
    $duplicateRace = wp_insert_post(['post_type' => 'corrida', 'post_title' => 'DEMONSTRAÇÃO Duplicidade', 'post_status' => 'publish']);
    Repository::save($duplicateRace, $race);
    $pair = array_replace($line, ['raceId' => (string) $duplicateRace, 'modality' => 'appai']);
    $other = wc_create_order(['customer_id' => 2]);
    $otherRequest = KitOrderRepository::reserve(2, wp_generate_uuid4(), ['lines' => [array_replace($pair, ['modality' => 'oficial'])]]);
    KitOrderRepository::attach($otherRequest, $other->get_id());
    $checked = RaceRegistrations::locked(static fn() => RaceRegistrations::conflicts([$pair], true));
    if (is_wp_error($checked) || $checked !== [$pair]) throw new RuntimeException('Pedido ativo de outra conta/modalidade deve bloquear o mesmo par.');
    if (RaceRegistrations::conflicts([$pair], true, $otherRequest)) throw new RuntimeException('Retomada do próprio pedido deve excluir somente esse pedido.');
    $other->update_status('on-hold');
    if (!RaceRegistrations::conflicts([$pair], true)) throw new RuntimeException('Pagamento em espera não deve liberar duplicidade.');
    $other->update_status('failed');
    if (RaceRegistrations::conflicts([$pair], true)) throw new RuntimeException('Pagamento recusado não deve bloquear nova tentativa.');
    $other->update_status('cancelled');
    if (RaceRegistrations::conflicts([$pair], true)) throw new RuntimeException('Pedido cancelado não deve bloquear nova tentativa.');
    echo "OK CPF e corrida entre contas e modalidades com pedido aberto, retomado, recusado ou cancelado.\n";
    echo "OK unicidade, expirados, cancelados, pagamentos, preço legado, adicional, grade e versões de locais\n";
} finally {
    if ($otherRequest) $wpdb->delete(Accounts::table('requests'), ['id' => $otherRequest]);
    if ($other) $other->delete(true);
    if ($duplicateRace) wp_delete_post($duplicateRace, true);
    if ($request) $wpdb->delete(Accounts::table('requests'), ['id' => $request]);
    if ($location) wp_delete_post($location, true);
    $order->delete(true);
}
