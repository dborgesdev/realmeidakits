<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class KitRelease {
    public const PHYSICAL_PICKUP = false;
    public const FIELDS = ['race' => 'Corrida', 'cpf' => 'CPF', 'bib' => 'Número de peito', 'registration' => 'Matrícula / Inscrição / Pedido', 'name' => 'Nome do participante'];

    public static function key(string $value): string {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(remove_accents($value))));
    }

    public static function mapping(array $header): array {
        $aliases = [
            'name' => ['nome', 'nome completo', 'nome do participante', 'participante'],
            'race' => ['corrida', 'evento', 'nome da corrida'],
            'cpf' => ['cpf', 'cpf do participante', 'cpf participante'],
            'bib' => ['numero de peito', 'n de peito', 'n peito', 'no de peito', 'numero peito', 'n do peito'],
            'registration' => ['matricula inscricao pedido', 'matricula inscricao', 'matricula', 'inscricao', 'numero de inscricao'],
        ];
        $map = [];
        foreach ($aliases as $field => $names) {
            $matches = array_filter($header, static fn($value) => in_array(self::key($value), $names, true));
            if (count($matches) === 1) $map[$field] = array_key_first($matches);
        }
        return $map;
    }

    private static function cpf(string $number): string {
        if (!preg_match('/^[0-9. -]+$/D', $number)) return '';
        return str_pad(Identity::digits($number), 11, '0', STR_PAD_LEFT);
    }

    private static function entry(object $row, array $snapshot, int $index, array $line): array {
        [$person, $item] = RequestQueue::item($snapshot, $line);
        return [
            'request' => (int) $row->id, 'index' => $index, 'line' => $line,
            'cpf' => self::cpf((string) ($person['cpf'] ?? $line['cpf'] ?? '')),
            'registration' => RequestQueue::registration($line, $item), 'owner' => (int) $row->owner_id,
            'order' => (int) $row->order_id,
        ];
    }

    public static function pickupDetails(array $line): array {
        $pickup = $line['pickup'] ?? '';
        $at = is_array($pickup) ? (string) ($pickup['at'] ?? '') : '';
        $date = preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})[T ]([0-9]{2}:[0-9]{2})/', $at, $parts)
            ? [$parts[3] . '/' . $parts[2] . '/' . $parts[1], $parts[4]] : ['', ''];
        return [...$date, is_array($pickup) ? implode(' · ', array_filter([$pickup['label'] ?? '', $pickup['address'] ?? ''])) : (string) $pickup];
    }

    private static function find(array $cpfs): array {
        global $wpdb;
        $table = Accounts::table('requests');
        $found = [];
        $cursor = 0;
        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE id>%d AND order_id IS NOT NULL ORDER BY id LIMIT 100", $cursor));
            if ($wpdb->last_error) throw new \RuntimeException('A consulta de inscrições falhou.');
            foreach ($rows as $row) {
                $cursor = (int) $row->id;
                $snapshot = json_decode($row->snapshot, true) ?: [];
                $operations = RequestOperations::read($row)['lines'];
                foreach ($snapshot['lines'] ?? [] as $index => $original) {
                    $line = array_replace($original, $operations[$index] ?? []);
                    $entry = self::entry($row, $snapshot, $index, $line);
                    if (isset($cpfs[$entry['cpf']])) $found[$entry['cpf']][] = $entry;
                }
            }
        } while (count($rows) === 100);
        return $found;
    }

    private static function reason(object $row, array $snapshot, array $line): string {
        $order = RequestQueue::order($row);
        if (!$order || !get_userdata((int) $row->owner_id) || (int) $order->get_customer_id() !== (int) $row->owner_id) return 'Vínculo com o pedido WooCommerce indisponível ou divergente.';
        unset($line['kitReleasePaused']);
        [$state, $reason] = Vouchers::decision($order, $snapshot, $line, 'released');
        return $state === 'released' ? '' : $reason;
    }

    public static function validBib(string $bib): bool {
        return preg_match('/^[0-9]{1,32}$/D', $bib) && RequestOperations::bibKey($bib) !== '0';
    }

    public static function manualItem(object $row, int $index, array $snapshot, int $version, string $bib) {
        $line = RequestOperations::line($row, $snapshot, $index);
        if (!$line || RequestOperations::read($row)['version'] !== $version || (string) ($line['bib'] ?? '') !== $bib) {
            return Identity::error('A inscrição foi alterada. Recarregue antes de liberar.', 409);
        }
        if (!self::validBib($bib)) return Identity::error('Salve um número de peito válido antes de liberar.');
        $reason = self::reason($row, $snapshot, $line);
        if ($reason !== '') return Identity::error($reason);
        $voucher = VoucherRepository::get((int) $row->id, $index);
        if (($voucher->state ?? '') === 'used' || ($line['pickupStatus'] ?? '') === 'collected') return Identity::error('Entrega histórica registrada.', 409);
        if (($voucher->state ?? '') === 'released') return Identity::error('Este kit já está liberado.', 409);
        $entry = self::entry($row, $snapshot, $index, $line);
        return ['request' => (int) $row->id, 'index' => $index, 'raceId' => (string) $line['raceId'],
            'cpf' => $entry['cpf'], 'registration' => $entry['registration'], 'bib' => $bib, 'existing' => $bib,
            'notify' => empty($line['kitRelease']) && ($voucher->mail_state ?? '') !== 'sent'];
    }

    private static function raceKey(string $name): string {
        return self::key($name);
    }

    public static function races(): array {
        return get_posts(['post_type' => 'corrida', 'post_status' => ['publish', 'draft', 'private', 'future'],
            'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC']);
    }

    public static function preview(array $draft): array {
        $map = $draft['map'];
        $inputs = $draft['rows'];
        $cpfs = [];
        foreach ($inputs as $number => $cells) {
            $cpf = self::cpf($draft['edits'][$number]['cpf'] ?? $cells[$map['cpf']] ?? '');
            if (Identity::cpf($cpf)) $cpfs[$cpf] = true;
        }
        $matches = self::find($cpfs);
        $raceIds = $raceNames = [];
        foreach (self::races() as $race) {
            $raceNames[$race->ID] = $race->post_title;
            $raceIds[self::raceKey($race->post_title)][(string) $race->ID] = true;
        }
        foreach ($matches as $entries) foreach ($entries as $entry) {
            $raceIds[self::raceKey($entry['line']['race'])][(string) $entry['line']['raceId']] = true;
        }
        $result = $registrations = $numbers = $assignments = $requests = [];
        foreach ($inputs as $number => $cells) {
            $edit = $draft['edits'][$number] ?? [];
            $cpfInput = $edit['cpf'] ?? $cells[$map['cpf']] ?? '';
            $cpf = self::cpf($cpfInput);
            $raceId = $edit['raceId'] ?? '';
            $race = $raceNames[$raceId] ?? $edit['race'] ?? $cells[$map['race']] ?? '';
            $registration = $edit['registration'] ?? $cells[$map['registration'] ?? ''] ?? '';
            $bib = $edit['bib'] ?? ($cells[$map['bib']] ?? '');
            $item = ['row' => $number, 'race' => $race, 'bib' => $bib, 'existing' => '', 'issues' => [], 'candidates' => [],
                'importedName' => $cells[$map['name'] ?? ''] ?? '', 'importedCpf' => $cells[$map['cpf']] ?? '',
                'importedRegistration' => $cells[$map['registration'] ?? ''] ?? '', 'importedRace' => $cells[$map['race']] ?? '',
                'importedBib' => $cells[$map['bib']] ?? '', 'cpfInput' => $cpfInput, 'registrationInput' => $registration,
                'raceSelection' => $raceId, 'ignored' => !empty($draft['ignored'][$number])];
            $result[$number] = &$item;
            if ($item['ignored']) { unset($item); continue; }
            $validBib = self::validBib($bib);
            if (!$validBib) {
                $item['fixBib'] = true;
                $item['issues'][] = $bib === '' ? 'Número de peito ausente.' : 'Número de peito inválido.';
            }
            try {
                if (!Identity::cpf($cpf)) { $item['fixIdentity'] = true; $item['issues'][] = 'CPF inválido ou ausente.'; continue; }
                $ids = $raceId === '' ? ($raceIds[self::raceKey($race)] ?? []) : (isset($raceNames[$raceId]) ? [$raceId => true] : []);
                if (!$ids) { $item['fixIdentity'] = true; $item['issues'][] = 'Corrida não identificada.'; continue; }
                $candidates = [];
                foreach ($matches[$cpf] ?? [] as $entry) {
                    if (!isset($ids[$entry['line']['raceId']])) continue;
                    $candidates[$entry['request'] . ':' . $entry['index']] = $entry;
                }
                if (!$candidates) { $item['fixIdentity'] = $item['canIgnore'] = true; $item['issues'][] = 'Inscrição não localizada pelo CPF e pela corrida.'; continue; }
                $confirmed = array_filter($candidates, static function ($entry) use ($registration) {
                    return $registration !== '' && ($registration === $entry['registration'] ||
                        ($entry['registration'] === '' && $registration === (string) $entry['order']));
                });
                $choice = $edit['choice'] ?? '';
                $entry = $candidates[$choice] ?? null;
                if (!$entry && count($confirmed) === 1) $entry = reset($confirmed);
                if (!$entry && count($ids) === 1 && count($candidates) === 1 && $registration === '') $entry = reset($candidates);
                if (!$entry) {
                    $item['fixIdentity'] = true;
                    foreach ($candidates as $key => $candidate) {
                        $row = $requests[$candidate['request']] ??= KitOrderRepository::get($candidate['request']);
                        if ($row && self::reason($row, json_decode($row->snapshot, true) ?: [], $candidate['line']) === '') {
                            $item['candidates'][$key] = [$candidate['line']['participant'], $candidate['line']['race'],
                                ($candidate['line']['modality'] ?? '') === 'appai' ? 'APPAI' : 'Kit Oficial',
                                'Inscrição: ' . ($candidate['registration'] ?: '—'), 'Pedido: ' . $candidate['order']];
                        }
                    }
                    $item['issues'][] = count($candidates) > 1 || count($ids) > 1 ? 'Associação ambígua. Selecione a inscrição correta.' : 'Identificador da inscrição divergente. Confira e selecione explicitamente.';
                    continue;
                }
                $line = $entry['line'];
                $key = $entry['request'] . ':' . $entry['index'];
                $raceId = (string) $line['raceId'];
                $item += ['key' => $key, 'name' => $line['participant'], 'request' => $entry['request'], 'index' => $entry['index'], 'cpf' => $cpf, 'raceId' => $raceId, 'registration' => $entry['registration']];
                $item['race'] = $line['race'];
                $item['existing'] = (string) ($line['bib'] ?? '');
                $item['unchanged'] = false;
                $registrations[$key][] = $number;
                if ($validBib) {
                    $bibKey = RequestOperations::bibKey($bib);
                    $numbers[$raceId][$bibKey][] = $number;
                    $assignments[$raceId] ??= RequestOperations::bibAssignments($raceId)[$raceId] ?? [];
                    foreach ($assignments[$raceId][$bibKey] ?? [] as $other) {
                        if ($other['request'] . ':' . $other['line'] !== $key) {
                            $item['fixBib'] = true;
                            $item['issues'][] = 'Número de peito já atribuído a outra inscrição desta corrida.';
                            $otherRow = $requests[$other['request']] ??= KitOrderRepository::get($other['request']);
                            if ($otherRow) {
                                $otherLine = RequestOperations::line($otherRow, json_decode($otherRow->snapshot, true) ?: [], $other['line']);
                                if (!empty($otherLine['participant'])) {
                                    $item['bibConflicts'][$other['request'] . ':' . $other['line']] = sprintf('%s (solicitação %d)', $otherLine['participant'], $other['request']);
                                }
                            }
                        }
                    }
                    $item['issues'] = array_values(array_unique($item['issues']));
                }
                if ($item['existing'] !== '' && $bib !== $item['existing'] && ($edit['replace'] ?? '') !== $item['existing']) {
                    $item['fixBib'] = $item['replaceBib'] = true;
                    $item['issues'][] = 'O número informado difere do registrado. Confirme a substituição.';
                }
                $row = $requests[$entry['request']] ??= KitOrderRepository::get($entry['request']);
                $reason = $row ? self::reason($row, json_decode($row->snapshot, true) ?: [], $line) : 'Solicitação indisponível.';
                if ($reason !== '') {
                    $item['eligibilityIssue'] = true;
                    $item['issues'][] = $reason;
                }
                $voucher = VoucherRepository::get($entry['request'], $entry['index']);
                $item['notify'] = empty($line['kitRelease']) && ($voucher->mail_state ?? '') !== 'sent';
                if (($voucher->state ?? '') === 'released' && $bib === $item['existing'] && $bib !== '') $item['unchanged'] = true;
                if (($voucher->state ?? '') === 'used' || ($line['pickupStatus'] ?? '') === 'collected') {
                    if ($bib === $item['existing']) $item['unchanged'] = true;
                    else $item['issues'][] = 'Inscrição com entrega histórica registrada.';
                }
            } finally {
                unset($item);
            }
        }
        foreach ($registrations as $duplicates) if (count($duplicates) > 1) {
            foreach ($duplicates as $number) {
                $result[$number]['fixIdentity'] = true;
                $result[$number]['issues'][] = 'Inscrição repetida na planilha.';
            }
        }
        foreach ($numbers as $race) foreach ($race as $duplicates) if (count($duplicates) > 1) {
            foreach ($duplicates as $number) {
                $result[$number]['fixBib'] = true;
                $result[$number]['issues'][] = 'Número de peito repetido na planilha para esta corrida.';
                foreach ($duplicates as $other) {
                    if ($other === $number) continue;
                    $result[$number]['bibConflicts'][$result[$other]['key']] = sprintf('Linha %d · %s', $other, $result[$other]['name'] ?? 'Participante a identificar');
                }
            }
        }
        return $result;
    }

    public static function apply(array $item, string $batch) {
        return Accounts::locked('race_bib_' . $item['raceId'], static function () use ($item, $batch) {
            return Accounts::locked('request_ops_' . $item['request'], static function () use ($item, $batch) {
                $row = KitOrderRepository::get($item['request']);
                $snapshot = $row ? (json_decode($row->snapshot, true) ?: []) : [];
                $line = $row ? RequestOperations::line($row, $snapshot, $item['index']) : null;
                if (!$line || (string) $line['raceId'] !== $item['raceId']) return Identity::error('A inscrição mudou desde a conferência.');
                $entry = self::entry($row, $snapshot, $item['index'], $line);
                if ($entry['cpf'] !== $item['cpf'] || $entry['registration'] !== $item['registration']) return Identity::error('A identificação da inscrição mudou.');
                $reason = self::reason($row, $snapshot, $line);
                if ($reason !== '') return Identity::error($reason);
                $existingVoucher = VoucherRepository::get($item['request'], $item['index']);
                if (($existingVoucher->state ?? '') === 'used' || ($line['pickupStatus'] ?? '') === 'collected') return Identity::error('Entrega histórica registrada.');
                $existing = (string) ($line['bib'] ?? '');
                $sameBatch = ($line['kitRelease'] ?? null) === $batch && $existing === $item['bib'];
                if (!$sameBatch) {
                    if ($existing !== $item['existing'] || ($existingVoucher->state ?? '') === 'released' && $existing === $item['bib']) return Identity::error('O número ou a liberação mudou desde a conferência.');
                    $assigned = RequestOperations::bibAssignments($item['raceId']);
                    foreach ($assigned[$item['raceId']][RequestOperations::bibKey($item['bib'])] ?? [] as $other) {
                        if ($other['request'] !== $item['request'] || $other['line'] !== $item['index']) return Identity::error('Número de peito atribuído desde a conferência.');
                    }
                    $state = RequestOperations::read($row);
                    $patch = ['bib' => $item['bib'], 'kitRelease' => $batch, 'pickupStatus' => 'ready'];
                    if (!empty($line['kitReleasePaused'])) $patch['kitReleasePaused'] = false;
                    if ($item['notify']) $patch['kitNotice'] = $batch;
                    $state['version']++;
                    $state['lines'][$item['index']] = array_replace($state['lines'][$item['index']] ?? [], $patch);
                    $state['audit'][] = PickupStaff::actor() + ['at' => gmdate('c'), 'line' => $item['index'], 'before' => array_intersect_key($line, $patch), 'after' => $patch, 'type' => 'kit_released'];
                    if (!update_user_meta((int) $row->owner_id, '_rak_request_ops_' . $row->id, wp_slash($state))) return Identity::error('Falha ao gravar a liberação.', 503);
                }
                $voucher = Vouchers::syncLocked($row, $item['index'])[$item['index']] ?? null;
                if (($voucher->state ?? '') !== 'released') return Identity::error('Número gravado. O voucher ainda precisa ser processado.', 503);
                return true;
            });
        });
    }
}
