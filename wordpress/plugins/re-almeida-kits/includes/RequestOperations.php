<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class RequestOperations {
    public const CAPABILITY = 'manage_rak_requests';
    public const DOCUMENTS = ['not_required' => 'Sem arquivo exigido', 'pending_review' => 'Aguardando análise',
        'pending_documents' => 'Documentos pendentes', 'rejected' => 'Documentos rejeitados', 'approved' => 'Documentos aprovados'];
    public const PICKUP = ['pending' => 'Pendente', 'ready' => 'Kit liberado', 'collected' => 'Retirado'];

    public static function read(object $row): array {
        $stored = get_user_meta((int) $row->owner_id, '_rak_request_ops_' . $row->id, true);
        return is_array($stored) ? $stored : ['version' => 0, 'lines' => [], 'audit' => []];
    }

    public static function cancelled(array $line, $order = null): bool {
        return !empty($line['cancelled']) || ($order && $order->has_status('cancelled'));
    }

    public static function cancelLocked(object $row, int $index, string $reason) {
        $state = self::read($row);
        $state['version']++;
        $state['lines'][$index]['cancelled'] = true;
        $state['audit'][] = PickupStaff::actor() + ['at' => gmdate('c'), 'line' => $index,
            'type' => 'registration_cancelled', 'reason' => $reason, 'before' => ['cancelled' => false],
            'after' => ['cancelled' => true]];
        return update_user_meta((int) $row->owner_id, '_rak_request_ops_' . $row->id, wp_slash($state))
            ? true : Identity::error('Não foi possível cancelar a inscrição.', 503);
    }

    public static function lines(object $row, array $snapshot): array {
        $operations = self::read($row);
        return array_map(static function ($line, $index) use ($operations, $row) {
            $line = array_replace($line, $operations['lines'][$index] ?? []);
            $voucher = VoucherRepository::get((int) $row->id, $index);
            if ($voucher && $voucher->state === 'used') $line['pickupStatus'] = 'collected';
            return $line;
        }, $snapshot['lines'] ?? [], array_keys($snapshot['lines'] ?? []));
    }

    public static function line(object $row, array $snapshot, int $index): ?array {
        if (!isset($snapshot['lines'][$index])) return null;
        return array_replace($snapshot['lines'][$index], self::read($row)['lines'][$index] ?? []);
    }

    public static function editedRequests(array $terms): array {
        if (!$terms) return [];
        global $wpdb;
        $prefix = '_rak_request_ops_';
        $clauses = implode(' OR ', array_fill(0, count($terms), 'meta_value LIKE %s'));
        $values = array_map(static fn($term) => '%' . $wpdb->esc_like($term) . '%', $terms);
        $keys = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM $wpdb->usermeta WHERE meta_key LIKE %s AND ($clauses)",
            $wpdb->esc_like($prefix) . '%', ...$values));
        return array_values(array_filter(array_map(static fn($key) => (int) substr($key, strlen($prefix)), $keys)));
    }

    public static function bibAssignments(string $race = ''): array {
        global $wpdb;
        $table = Accounts::table('requests');
        $matches = [];
        $before = PHP_INT_MAX;
        do {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, owner_id, snapshot FROM $table WHERE order_id IS NOT NULL AND id<%d ORDER BY id DESC LIMIT 100", $before));
            if ($rows === null || $wpdb->last_error) throw new \RuntimeException('Não foi possível verificar os números de peito.');
            if (!$rows) break;
            $before = (int) end($rows)->id;
            update_meta_cache('user', array_unique(array_map('intval', array_column($rows, 'owner_id'))));
            foreach ($rows as $row) {
                $snapshot = json_decode($row->snapshot, true) ?: [];
                $operational = self::read($row)['lines'];
                foreach ($snapshot['lines'] ?? [] as $index => $line) {
                    $raceId = (string) $line['raceId'];
                    if ($race !== '' && $raceId !== $race) continue;
                    $line = array_replace($line, $operational[$index] ?? []);
                    $number = self::bibKey((string) ($line['bib'] ?? ''));
                    if ($number !== '') $matches[$raceId][$number][] = ['request' => (int) $row->id, 'line' => (int) $index];
                }
            }
        } while (count($rows) === 100);
        return $matches;
    }

    public static function bibKey(string $value): string {
        $value = trim($value);
        return ctype_digit($value) ? (ltrim($value, '0') ?: '0') : mb_strtolower($value, 'UTF-8');
    }

    public static function update(object $row, int $index, int $version, array $patch) {
        $update = static fn() => Accounts::locked('request_ops_' . $row->id, static function () use ($row, $index, $version, $patch) {
            $snapshot = json_decode($row->snapshot, true);
            $order = RequestQueue::order($row);
            if (!$order || $order->has_status(['cancelled', 'refunded', 'failed']) || RequestQueue::fullyRefunded($order)) {
                return Identity::error('Pedido indisponível para análise documental.', 409);
            }
            $current = self::read($row);
            if ($version !== $current['version']) return Identity::error('Outra pessoa editou esta solicitação. Recarregue.', 409);
            $line = $snapshot['lines'][$index] ?? null;
            if (!$line || !isset(self::DOCUMENTS[$patch['documentStatus']], self::PICKUP[$patch['pickupStatus']])) {
                return Identity::error('Estado operacional inválido.');
            }
            $previous = array_replace($line, $current['lines'][$index] ?? []);
            if (self::cancelled($previous, $order)) return Identity::error('A inscrição está cancelada.', 409);
            $bib = (string) ($patch['bib'] ?? '');
            if (!KitRelease::PHYSICAL_PICKUP && $bib !== (string) ($previous['bib'] ?? '')) {
                $voucher = VoucherRepository::get((int) $row->id, $index);
                if (($previous['pickupStatus'] ?? '') === 'collected' || ($voucher->state ?? '') === 'used') {
                    return Identity::error('O número de uma entrega histórica não pode ser alterado.', 409);
                }
                if ($bib === '' && (!empty($previous['kitRelease']) || !empty($voucher->released_at))) {
                    return Identity::error('Informe um número de peito para o kit já liberado.');
                }
                if ($bib !== '' && !KitRelease::validBib($bib)) return Identity::error('Informe um número de peito válido.');
            }
            if ($bib !== '' && $bib !== (string) ($previous['bib'] ?? '')) {
                try {
                    $race = (string) $line['raceId'];
                    $assigned = self::bibAssignments($race)[$race][self::bibKey($bib)] ?? [];
                } catch (\RuntimeException $failure) {
                    return Identity::error($failure->getMessage(), 503);
                }
                foreach ($assigned as $other) {
                    if ($other['request'] === (int) $row->id && $other['line'] === $index) continue;
                    return Identity::error(sprintf('O número de peito %s já está atribuído nesta corrida (solicitação %d).', $bib, $other['request']), 409);
                }
            }
            if (($patch['documentStatus'] ?? '') === 'pending_documents' && ($previous['documentStatus'] ?? '') !== 'pending_documents' && empty($patch['documentReason'])) return Identity::error('Informe o motivo da pendência para orientar o titular.');
            $voucher = VoucherRepository::get((int) $row->id, $index);
            if ($voucher && $voucher->state === 'used') $previous['pickupStatus'] = 'collected';
            if (($voucher && $voucher->state === 'used' && $patch['pickupStatus'] !== 'collected') ||
                ($patch['pickupStatus'] === 'collected' && (!$voucher || $voucher->state !== 'used'))) {
                return Identity::error('Confirme a retirada na conferência de vouchers. Retiradas concluídas não podem ser apagadas.', 409);
            }
            [, $item] = RequestQueue::item($snapshot, $previous);
            if (isset($patch['review'])) {
                $review = $patch['review'];
                unset($patch['review']);
                $token = $item['documents'][$review['id']] ?? '';
                $file = PersonalDocuments::openForRequest((int) $row->owner_id, $token, true);
                if (!$file) return Identity::error('O arquivo não está disponível para análise.');
                fclose($file['handle']);
                if (!in_array($review['status'], ['approved', 'rejected'], true) ||
                    ($review['status'] === 'rejected' && $review['reason'] === '')) {
                    return Identity::error('Informe o resultado e a justificativa da rejeição.');
                }
                $patch['reviews'] = array_replace($previous['reviews'] ?? [], [$review['id'] => [
                    'status' => $review['status'], 'reason' => $review['reason'], 'token' => $token,
                ]]);
                $patch['documentStatus'] = in_array('rejected', array_column($patch['reviews'], 'status'), true)
                    ? 'rejected' : 'pending_review';
                if ($patch['documentStatus'] !== 'rejected') {
                    $required = array_keys(array_filter(RequestQueue::documents($item, $previous), static fn($requirement) => $requirement['required']));
                    $pending = array_diff(array_unique(array_merge($required, array_keys($item['documents']))),
                        array_keys(array_filter($patch['reviews'], static fn($decision) => $decision['status'] === 'approved')));
                    if (!$pending) $patch['documentStatus'] = 'approved';
                }
            }
            if ($patch['documentStatus'] === 'rejected' && empty($patch['reviews']) &&
                ($previous['documentStatus'] ?? '') !== 'rejected') {
                return Identity::error('Registre a rejeição no documento e informe a justificativa.');
            }
            if ($patch['documentStatus'] === 'approved') {
                $requirements = RequestQueue::documents($item, $previous);
                if (!$item || !get_post((int) $line['raceId'])) return Identity::error('A configuração documental não está disponível.');
                foreach ($requirements as $id => $requirement) {
                    if (!$requirement['required']) continue;
                    $file = PersonalDocuments::openForRequest((int) $row->owner_id, $item['documents'][$id] ?? '', true);
                    if (!$file) return Identity::error('Há documento obrigatório ausente ou inacessível.');
                    fclose($file['handle']);
                }
                $reviews = $patch['reviews'] ?? $previous['reviews'] ?? [];
                if (in_array('rejected', array_column($reviews, 'status'), true)) {
                    return Identity::error('Reveja os documentos rejeitados antes de aprovar a inscrição.');
                }
                foreach ($item['documents'] ?? [] as $id => $token) {
                    if (($reviews[$id]['token'] ?? '') === $token) continue;
                    $file = PersonalDocuments::openForRequest((int) $row->owner_id, $token, true);
                    if (!$file) return Identity::error('Há um documento anexado inacessível.');
                    fclose($file['handle']);
                    $reviews[$id] = ['status' => 'approved', 'reason' => '', 'token' => $token];
                }
                if ($reviews) $patch['reviews'] = $reviews;
            }
            $before = array_intersect_key($previous, $patch);
            if ($before === $patch) { Vouchers::syncLocked($row); return true; }
            $current['version']++;
            $current['lines'][$index] = array_replace($current['lines'][$index] ?? [], $patch);
            $current['audit'][] = PickupStaff::actor() + ['at' => gmdate('c'), 'line' => $index, 'before' => $before, 'after' => $patch];
            if (!update_user_meta((int) $row->owner_id, '_rak_request_ops_' . $row->id, wp_slash($current))) {
                return Identity::error('Não foi possível salvar o estado.', 503);
            }
            if (($review['status'] ?? '') === 'rejected' && $review['id'] === PersonalDocuments::ID) {
                PersonalDocuments::rejectSource((int) $row->owner_id, $item['documents'][PersonalDocuments::ID] ?? '');
            }
            Vouchers::syncLocked($row);
            NotificationQueue::operations($row, $index, $previous, array_replace($previous, $patch), $current['version']);
            return true;
        });
        $race = (json_decode($row->snapshot, true)['lines'][$index]['raceId'] ?? '');
        return ($patch['bib'] ?? '') !== '' && $race !== '' ? Accounts::locked('race_bib_' . $race, $update) : $update();
    }
}
