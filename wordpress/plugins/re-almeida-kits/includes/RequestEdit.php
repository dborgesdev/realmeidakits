<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class RequestEdit {
    public const MODES = ['oficial' => 'Kit Oficial', 'appai' => 'Kit APPAI'];
    public const PERSON = ['name' => 'Nome completo', 'cpf' => 'CPF', 'birthDate' => 'Nascimento',
        'phone' => 'Telefone', 'email' => 'E-mail'];

    public static function allowed(): bool {
        return current_user_can('manage_options') && current_user_can(RequestOperations::CAPABILITY);
    }

    public static function race(array $line): array {
        $post = get_post((int) $line['raceId']);
        return $post && $post->post_type === 'corrida' ? Rest::project($post) : [];
    }

    public static function fields(array $mode, array $item): array {
        $kits = array_column($mode['kitTypes'], 'label');
        $pickups = array_column($mode['pickups'], 'label');
        $choices = [];
        if ($mode['shirtEnabled']) $choices['camiseta'] = 'Camiseta e número';
        if ($mode['numberEnabled']) $choices['numero'] = 'Somente número';
        $labels = static fn(array $values) => array_combine($values, $values);
        $appai = $mode['id'] === 'appai';
        $fields = [
            'distance' => ['Distância', $labels($mode['distances']), true],
            'pickup' => ['Local de retirada', $labels($pickups), (bool) $pickups],
        ];
        if ($appai) {
            $fields['membership'] = ['Matrícula APPAI', null, $mode['requireMembership']];
            $fields['kit'] = ['Opção APPAI', $choices, true];
            $fields['size'] = ['Tamanho da camiseta', $labels($mode['sizes']), ($item['kit'] ?? '') === 'camiseta'];
        } else {
            $fields['registration'] = ['Número de inscrição', null, $mode['requireRegistration']];
            $fields['kitType'] = ['Opção do Kit Oficial', $labels($kits), (bool) $kits];
            $fields['size'] = ['Tamanho contratado com a organização', $labels($mode['sizes']), false];
        }
        return $fields;
    }

    public static function save(object $row, int $index, int $version, array $input) {
        if (!self::allowed()) return Identity::error('Edição restrita à administração.', 403);
        return RaceRegistrations::locked(static fn() => Accounts::locked('request_ops_' . $row->id,
            static function () use ($row, $index, $version, $input) {
                $fresh = KitOrderRepository::get((int) $row->id);
                if (!$fresh) return Identity::error('Solicitação indisponível.', 404);
                return self::saveLocked($fresh, $index, $version, $input);
            }));
    }

    private static function saveLocked(object $row, int $index, int $version, array $input) {
        $snapshot = json_decode($row->snapshot, true) ?: [];
        $original = $snapshot['lines'][$index] ?? null;
        $order = RequestQueue::order($row);
        if (!$original || !$order || (int) $order->get_customer_id() !== (int) $row->owner_id) {
            return Identity::error('Pedido vinculado indisponível.', 404);
        }
        $state = RequestOperations::read($row);
        if ($version !== $state['version']) return Identity::error('Outra pessoa editou esta solicitação. Reabra a edição.', 409);
        $line = array_replace($original, $state['lines'][$index] ?? []);
        if (RequestOperations::cancelled($line, $order)) return Identity::error('A inscrição está cancelada.', 409);
        [$oldPerson, $oldItem] = RequestQueue::item($snapshot, $line);
        $person = Identity::person(array_intersect_key($input, self::PERSON), (bool) is_email($oldPerson['email'] ?? ''));
        if (is_wp_error($person)) return $person;
        $modality = $input['modality'] ?? '';
        $changed = $modality !== $line['modality'];
        $race = self::race($line);
        $modes = array_column($race['modalities'] ?? [], null, 'id');
        $mode = $modes[$modality] ?? null;
        if (!$mode && $changed) return Identity::error('Esta modalidade não está configurada para a corrida.');
        $oldChoices = array_replace(array_intersect_key($line, array_flip(['registration', 'membership', 'distance', 'size', 'kitType', 'kit'])),
            ['pickup' => $line['pickup']['label'] ?? ''], array_diff_key($oldItem, ['documents' => true]));
        $item = ['modality' => $modality];
        foreach ($mode ? self::fields($mode, ['kit' => $input[$modality . '_kit'] ?? '']) : [] as $key => [$label, $options, $required]) {
            $value = $input[$modality . '_' . $key] ?? '';
            if ($modality === 'appai' && $key === 'size' && ($input[$modality . '_kit'] ?? '') !== 'camiseta') $value = '';
            $historic = !$changed && $value === ($oldChoices[$key] ?? '');
            if (strlen($value) > 196608 || ($required && $value === '') ||
                (!$historic && $options !== null && $value !== '' && !array_key_exists($value, $options))) {
                return Identity::error('Revise o campo ' . $label . '.');
            }
            $item[$key] = $value;
        }
        if (!$mode) $item = $oldChoices;
        $additionalPickup = $modality === 'oficial'
            ? AdditionalPickup::clean($input + ($changed ? [] : $oldItem + $line), false, true)
            : ($changed ? ['additionalPickup' => '', 'additionalPickupDetails' => ''] : []);
        if (is_wp_error($additionalPickup)) return $additionalPickup;
        $item = array_replace($item, $additionalPickup);
        if ($changed) $item += array_fill_keys(['registration', 'membership', 'kit', 'kitType', 'size'], '');
        $oldCpf = Identity::digits($line['cpf'] ?? $oldPerson['cpf'] ?? '');
        $cpfChanged = $oldCpf !== $person['cpf'];
        if ($cpfChanged) {
            foreach ($snapshot['lines'] as $otherIndex => $other) {
                if ($otherIndex === $index || (string) $other['raceId'] !== (string) $line['raceId']) continue;
                $other = array_replace($other, $state['lines'][$otherIndex] ?? []);
                [$otherPerson] = RequestQueue::item($snapshot, $other);
                if (Identity::digits($other['cpf'] ?? $otherPerson['cpf'] ?? '') === $person['cpf']) {
                    return Identity::error(RaceRegistrations::DUPLICATE, 409);
                }
            }
            if (RaceRegistrations::conflicts([['cpf' => $person['cpf'], 'raceId' => $line['raceId']]], true, (int) $row->id)) {
                return Identity::error(RaceRegistrations::DUPLICATE, 409);
            }
        }
        $reason = $input['justification'] ?? '';
        if (($changed && $reason === '') || mb_strlen($reason) > 500) return Identity::error('Informe uma justificativa de até 500 caracteres.');
        $option = $modality === 'appai' ? 'kit' : 'kitType';
        $commercial = $changed || ($item[$option] ?? '') !== ($oldChoices[$option] ?? '');
        $method = $snapshot['paymentMethod'] ?? 'pix';
        $price = $commercial ? self::price($race, $mode, $item, $method) : null;
        $originalPrice = isset($original['cents']) ? (int) $original['cents'] : null;
        $currentPrice = $commercial ? self::price($race, $modes[$line['modality']] ?? null,
            ['modality' => $line['modality']] + $oldChoices, $method) : null;
        if ($commercial && ($price === null || $price !== $originalPrice || $price !== $currentPrice) &&
            ($input['confirmDifference'] ?? '') !== 'yes') {
            $format = static fn(?int $value) => $value === null ? 'indisponível' : 'R$ ' . number_format($value / 100, 2, ',', '.');
            $message = sprintf('Valor original: %s. Referência atual: %s. Nova opção: %s.',
                $format($originalPrice), $format($currentPrice), $format($price));
            return new \WP_Error('rak_edit_difference', $message . ' Confirme a alteração sem ajuste financeiro automático.', ['status' => 409]);
        }
        $pickup = $line['pickup'] ?? null;
        if ($changed || ($item['pickup'] ?? '') !== ($oldChoices['pickup'] ?? '')) {
            $pickup = array_column($mode['pickups'] ?? [], null, 'label')[$item['pickup'] ?? ''] ?? null;
        }
        $patch = $additionalPickup + array_intersect_key($item, array_flip(['modality', 'registration', 'membership', 'kit', 'kitType', 'distance', 'size']))
            + ['participant' => $person['name'], 'cpf' => $person['cpf'], 'personEdit' => $person, 'itemEdit' => $item, 'pickup' => $pickup];
        $previousReferences = [];
        if ($changed || $cpfChanged) {
            if ($changed) $patch['documentRequirements'] = $mode['documents'];
            $requirements = RequestQueue::documents($item + ['raceId' => $line['raceId']], array_replace($line, $patch));
            $oldRequirements = RequestQueue::documents($oldItem, $line);
            $references = $oldItem['documents'] ?? [];
            $replacements = $line['replacementDocuments'] ?? [];
            foreach ($references as $id => $token) {
                $differentVersion = isset($requirements[$id]) &&
                    ($oldRequirements[$id]['version'] ?? null) !== ($requirements[$id]['version'] ?? null);
                if ($differentVersion || ($cpfChanged && $id === PersonalDocuments::ID)) {
                    $previousReferences[$id] = $token;
                    $replacements[$id] = '';
                    unset($references[$id]);
                }
            }
            $required = array_keys(array_filter($requirements, static fn($doc) => $doc['required']));
            $patch['replacementDocuments'] = $replacements;
            $patch['reviews'] = [];
            $patch['documentReason'] = '';
            $patch['documentStatus'] = array_diff($required, array_keys($references)) ? 'pending_documents' :
                ($references ? 'pending_review' : 'not_required');
        }
        $state['lines'][$index] = array_replace($state['lines'][$index] ?? [], $patch);
        $state['version']++;
        $state['audit'][] = PickupStaff::actor() + ['at' => gmdate('c'), 'line' => $index, 'type' => 'request_edit',
            'before' => array_intersect_key($line, $patch) + ['personEdit' => $oldPerson, 'itemEdit' => $oldChoices, 'references' => $previousReferences],
            'after' => $patch, 'reason' => $reason, 'originalCents' => $originalPrice, 'referenceCents' => $price];
        if (!update_user_meta((int) $row->owner_id, '_rak_request_ops_' . $row->id, wp_slash($state))) {
            return Identity::error('Não foi possível salvar a solicitação.', 503);
        }
        Vouchers::syncLocked($row);
        return true;
    }

    private static function price(array $race, ?array $mode, array $item, string $method): ?int {
        if (!$mode) return null;
        $card = $method === 'card';
        $group = $item['modality'] === 'oficial' ? 'official' : (($item['kit'] ?? '') === 'camiseta' ? 'shirt' : 'number');
        $base = $race[$card ? 'cardPrices' : 'prices'][$group] ?? null;
        $kit = array_column($mode['kitTypes'] ?? [], null, 'label')[$item['kitType'] ?? ''] ?? [];
        $extra = $kit['additionalCents'] ?? 0;
        if ($card) $extra = $kit['cardAdditionalCents'] ?? ($extra === 0 ? 0 : null);
        return $base === null || $extra === null ? null : $base + $extra;
    }
}
