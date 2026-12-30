<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class RequestView {
    private static function values(array $values): void {
        echo '<dl class="rak-order-values">';
        foreach ($values as $label => $value) {
            if (!is_scalar($value) || (string) $value === '') continue;
            printf('<dt>%s</dt><dd>%s</dd>', esc_html($label), nl2br(esc_html((string) $value)));
        }
        echo '</dl>';
    }

    private static function person(array $person): void {
        self::values(array_combine(RequestEdit::PERSON, array_map(static fn($key) => $person[$key] ?? '', array_keys(RequestEdit::PERSON))));
    }

    public static function order(object $row, array $snapshot, array $lines, $order, callable $documents): void {
        printf('<h2>Pedido %s</h2>', esc_html($order->get_order_number()));
        echo '<h3>Pedido</h3>';
        self::values(['Número' => $order->get_order_number(),
            'Data' => $order->get_date_created()?->date_i18n('d/m/Y H:i'),
            'Tipo' => count(array_unique(array_column($lines, 'participantId'))) > 1 ? 'Coletivo' : 'Individual']);
        echo '<h3>Responsável</h3>';
        self::person($snapshot['responsible'] ?? []);
        echo '<h3>Participantes e corridas</h3>';
        foreach ($lines as $index => $line) {
            [$person, $item] = RequestQueue::item($snapshot, $line);
            $voucher = VoucherRepository::get((int) $row->id, $index);
            printf('<section class="rak-doc"><h4>%s · %s</h4>', esc_html($line['participant']), esc_html($line['race']));
            self::person($person);
            self::values([
                'Data da corrida' => $line['raceDate'] ?? '',
                'Modalidade atual' => RequestEdit::MODES[$line['modality']] ?? $line['modality'],
                'Número de inscrição' => $item['registration'] ?? $line['registration'] ?? '',
                'Matrícula APPAI' => $item['membership'] ?? $line['membership'] ?? '',
                'Distância' => $item['distance'] ?? $line['distance'] ?? '',
                'Opção do kit' => ($line['modality'] === 'appai' ? (['camiseta' => 'Camiseta e número', 'numero' => 'Somente número'][$item['kit'] ?? ''] ?? '') :
                    ($item['kitType'] ?? $line['kitType'] ?? '')),
                'Tamanho da camiseta' => $item['size'] ?? $line['size'] ?? '',
                'Itens adicionais para retirada' => AdditionalPickup::label($line + $item),
                'Número de peito' => $line['bib'] ?? '',
                'Situação da inscrição' => RequestOperations::cancelled($line, $order) ? 'Cancelada' : '',
                'Situação da retirada' => RequestOperations::PICKUP[Vouchers::pickupStatus($line, $voucher)],
                'Local da retirada' => RequestQueue::pickupLocation(['line' => $line, 'item' => $item]), 'Endereço' => $line['pickup']['address'] ?? '',
                'Data e hora da retirada' => $line['pickup']['at'] ?? '', 'Orientações' => $line['pickup']['guidance'] ?? '',
                'Retirada confirmada em' => empty($voucher->collected_at) ? '' : get_date_from_gmt($voucher->collected_at, 'd/m/Y H:i:s'),
                'Retirada confirmada por' => PickupStaff::collectedBy($voucher),
                'Voucher' => Vouchers::STATES[$voucher->state ?? 'blocked'],
                'Situação dos documentos' => RequestOperations::DOCUMENTS[$line['documentStatus']] ?? '',
                'Motivo da pendência' => $line['documentReason'] ?? '',
            ]);
            echo '</section>';
        }
        echo '<h3>Documentos</h3>';
        foreach ($lines as $index => $line) {
            printf('<section><h4>%s · %s</h4>', esc_html($line['participant']), esc_html($line['race']));
            $documents($index, $line);
            echo '</section>';
        }
        echo '<h3>Condições aceitas</h3>';
        $races = array_column($lines, 'race', 'raceId');
        $conditions = $snapshot['draft']['acceptedConditions'] ?? [];
        if (!$conditions) echo '<p>Sem aceites registrados.</p>';
        foreach ($conditions as $race => $claims) {
            printf('<h4>%s</h4><ul>', esc_html($races[$race] ?? (string) $race));
            foreach ($claims as $claim) {
                $condition = is_string($claim) ? json_decode($claim, true) : null;
                $description = $condition[2] ?? $claim;
                printf('<li>%s%s</li>', is_scalar($description) ? nl2br(esc_html((string) $description)) : '',
                    isset($condition[1]) ? ' <small>Versão ' . esc_html($condition[1]) . '</small>' : '');
            }
            echo '</ul>';
        }
        echo '<h3>Revisão e pagamento</h3>';
        $billing = $order->get_address('billing');
        $address = array_intersect_key($billing, array_flip(['company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country']));
        if (array_filter($address)) {
            echo '<h4>Endereço de cobrança registrado</h4>';
            self::values(['Empresa' => $billing['company'] ?? '', 'Endereço' => $billing['address_1'] ?? '',
                'Complemento' => $billing['address_2'] ?? '', 'Cidade' => $billing['city'] ?? '', 'Estado' => $billing['state'] ?? '',
                'CEP' => $billing['postcode'] ?? '', 'País' => $billing['country'] ?? '']);
        }
        $money = static fn($value) => wp_strip_all_tags(wc_price($value, ['currency' => $order->get_currency()]));
        foreach ($snapshot['lines'] ?? [] as $line) {
            self::values(['Item original' => $line['participant'] . ' · ' . $line['race'],
                'Modalidade contratada' => RequestEdit::MODES[$line['modality']] ?? $line['modality'],
                'Valor do serviço' => isset($line['baseCents']) ? $money($line['baseCents'] / 100) : '',
                'Adicional' => isset($line['additionalCents']) ? $money($line['additionalCents'] / 100) : '',
                'Subtotal do item' => isset($line['cents']) ? $money($line['cents'] / 100) : '']);
        }
        self::values([
            'Situação WooCommerce' => wc_get_order_status_name($order->get_status()),
            'Forma escolhida' => ['pix' => 'Pix', 'card' => 'Cartão'][$snapshot['paymentMethod'] ?? ''] ?? '',
            'Método registrado' => $order->get_payment_method_title() ?: $order->get_payment_method(),
            'Transação' => $order->get_transaction_id(), 'Confirmação do pagamento' => $order->get_date_paid()?->date_i18n('d/m/Y H:i'),
            'Cupom' => implode(', ', $order->get_coupon_codes()), 'Desconto' => $money($order->get_discount_total()),
            'Total do pedido' => $money($order->get_total()), 'Total reembolsado' => $money($order->get_total_refunded()),
            'Observação do cliente' => $order->get_customer_note(),
        ]);
    }

    public static function edit(array $snapshot, array $line): void {
        [$person, $item] = RequestQueue::item($snapshot, $line);
        $item += array_intersect_key($line, array_flip(['registration', 'membership', 'kit', 'kitType', 'distance', 'size']));
        $item += ['pickup' => $line['pickup']['label'] ?? ''];
        $current = $line['modality'];
        $modes = array_column(RequestEdit::race($line)['modalities'] ?? [], null, 'id');
        printf('<h2>Editar participante</h2><p>%s · %s</p><form data-request-edit class="rak-edit">',
            esc_html($line['participant']), esc_html($line['race']));
        foreach (RequestEdit::PERSON as $key => $label) {
            if ($key === 'birthDate') $person[$key] = Identity::birthDate($person[$key] ?? '');
            if ($key === 'cpf') $person += ['cpf' => $line['cpf'] ?? ''];
            self::input($key, $label, $person[$key] ?? '', $key !== 'email', ['birthDate' => 'date', 'email' => 'email', 'phone' => 'tel'][$key] ?? 'text');
        }
        echo '<label>Modalidade<select name="modality">';
        foreach (RequestEdit::MODES as $id => $label) {
            if ($id === $current || isset($modes[$id])) printf('<option value="%s"%s>%s</option>', esc_attr($id), selected($current, $id, false), esc_html($label));
        }
        echo '</select></label>';
        foreach ($modes as $id => $mode) {
            $initial = $id === $current ? $item : array_intersect_key($item, array_flip(['distance', 'pickup']));
            printf('<fieldset data-modality="%s" %s><legend>%s</legend>', esc_attr($id), $id === $current ? '' : 'hidden disabled', esc_html($mode['label']));
            foreach (RequestEdit::fields($mode, $initial) as $name => [$label, $options, $required]) {
                $value = $initial[$name] ?? '';
                if ($options === [] && $value === '' && !$required) continue;
                if ($options === null) {
                    self::input($id . '_' . $name, $label, $value, $required);
                    continue;
                }
                if ($id === $current && $value !== '' && !array_key_exists($value, $options)) $options[$value] = $value;
                printf('<label%s>%s<select name="%s"%s><option value="">Selecione</option>',
                    $id === 'appai' && $name === 'size' ? ' data-shirt-size' : '', esc_html($label), esc_attr($id . '_' . $name), $required ? ' required' : '');
                foreach ($options as $key => $text) printf('<option value="%s"%s>%s</option>', esc_attr($key), selected($value, $key, false), esc_html($text));
                echo '</select></label>';
            }
            echo '</fieldset>';
        }
        $additionalAnswer = $current === 'oficial' ? ($item['additionalPickup'] ?? $line['additionalPickup'] ?? '') : '';
        printf('<label data-additional-pickup%s>Possui itens adicionais para retirada?<select name="additionalPickup"%s>',
            $current === 'oficial' ? '' : ' hidden', $current === 'oficial' ? '' : ' disabled');
        foreach (['' => 'Não informado', 'yes' => 'Sim', 'no' => 'Não'] as $key => $label) {
            printf('<option value="%s"%s>%s</option>', esc_attr($key), selected($additionalAnswer, $key, false), esc_html($label));
        }
        printf('</select></label><label data-additional-pickup-details%s>Quais itens adicionais deverão ser retirados?<textarea name="additionalPickupDetails" maxlength="%d"%s>%s</textarea></label>',
            $additionalAnswer === 'yes' ? '' : ' hidden', AdditionalPickup::LIMIT,
            $additionalAnswer === 'yes' ? ' required' : ' disabled', esc_textarea($item['additionalPickupDetails'] ?? $line['additionalPickupDetails'] ?? ''));
        echo '<p>Esta edição é operacional. A alteração não realizará ajustes financeiros automáticos.</p>';
        echo '<label>Justificativa <textarea name="justification" maxlength="500"></textarea></label>';
        echo '<p role="status" data-edit-status></p>';
        echo '<label data-confirm-difference hidden><span><input type="checkbox" name="confirmDifference" value="yes" required disabled> Confirmo a edição sem ajuste financeiro automático.</span></label>';
        echo '<p><button type="submit" class="button button-primary">Salvar edição</button></p></form>';
    }

    private static function input(string $name, string $label, string $value, bool $required, string $type = 'text'): void {
        printf('<label>%s<input type="%s" name="%s" value="%s"%s></label>', esc_html($label), esc_attr($type),
            esc_attr($name), esc_attr($value), $required ? ' required' : '');
    }
}
