<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class RequestQueue {
    public static function paid($order): bool {
        return $order && $order->has_status(['processing', 'completed']) && $order->is_paid() &&
            $order->get_date_paid() && (float) $order->get_total_refunded() === 0.0;
    }

    public static function order(object $row) {
        return $row->order_id && function_exists('wc_get_order') ? wc_get_order((int) $row->order_id) : false;
    }

    public static function item(array $snapshot, array $line): array {
        foreach ($snapshot['draft']['participants'] ?? [] as $person) {
            if ((int) ($person['directoryId'] ?? 0) !== (int) $line['participantId']) continue;
            foreach ($person['items'] as $item) {
                if ((string) $item['raceId'] === (string) $line['raceId']) {
                    $item = array_replace($item, $line['itemEdit'] ?? []);
                    $item['documents'] = array_filter(array_replace($item['documents'] ?? [], $line['replacementDocuments'] ?? []));
                    return [array_replace($person['person'] ?? [], $line['personEdit'] ?? []), $item];
                }
            }
        }
        return [$line['personEdit'] ?? [], $line['itemEdit'] ?? []];
    }

    public static function registration(array $line, array $item): string {
        $field = $line['modality'] === 'appai' ? 'membership' : 'registration';
        return trim((string) ($item[$field] ?? $line[$field] ?? ''));
    }

    public static function documents(array $item, array $line = []): array {
        if (isset($line['documentRequirements']) && is_array($line['documentRequirements'])) {
            return array_column(array_filter($line['documentRequirements'], static fn($doc) => $doc['requiresUpload'] !== false), null, 'id');
        }
        $post = get_post((int) ($item['raceId'] ?? 0));
        $race = $post && $post->post_type === 'corrida' ? Rest::project($post) : [];
        $requirements = [];
        foreach ($race['modalities'] ?? [] as $mode) {
            if ($mode['id'] === ($item['modality'] ?? '') && is_array($mode['documents'])) {
                foreach ($mode['documents'] as $document) {
                    if ($document['requiresUpload'] !== false && $document['id'] !== PersonalDocuments::ID) $requirements[$document['id']] = $document;
                }
            }
        }
        return $requirements;
    }

    public static function filters(array $input): array {
        $result = [];
        foreach (['q', 'race', 'modality', 'documents', 'pickup', 'voucher', 'previous', 'finance_history', 'request'] as $key) {
            $result[$key] = is_string($input[$key] ?? null) ? sanitize_text_field(wp_unslash($input[$key])) : '';
        }
        return $result;
    }

    public static function matches(array $entry, array $filters): bool {
        $line = $entry['line'];
        if (($filters['request'] ?? '') !== '' && (int) $filters['request'] !== (int) $entry['row']->id) return false;
        if (($filters['previous'] ?? '') !== '1' && self::past($line)) return false;
        if (($filters['voucher'] ?? '') !== '' && $filters['voucher'] !== ($entry['voucher']->state ?? 'blocked')) return false;
        foreach (['race' => 'raceId', 'modality' => 'modality', 'documents' => 'documentStatus', 'pickup' => 'pickupStatus'] as $filter => $field) {
            if ($filters[$filter] !== '' && $filters[$filter] !== (string) $line[$field]) return false;
        }
        $query = $filters['q'];
        if ($query === '') return true;
        $text = implode(' ', [$line['participant'], $entry['holder'], $entry['registration'], $entry['cpf'], $entry['item']['membership'] ?? '']);
        $digits = preg_replace('/\D/', '', $query);
        return str_contains(strtolower(remove_accents($text)), strtolower(remove_accents($query))) ||
            ($digits !== '' && preg_match('/^[\d.\s-]+$/D', $query) && str_contains($entry['cpf'], $digits));
    }

    public static function past(array $line): bool {
        $date = $line['raceDate'] ?? (Repository::get((int) $line['raceId'])['raceDate'] ?? '');
        return is_string($date) && $date !== '' && substr($date, 0, 10) < current_time('Y-m-d');
    }

    public static function entries(array $filters, bool $exceptions = false, bool $awaiting = false): \Generator {
        if (!function_exists('wc_get_orders')) return;
        global $wpdb;
        $table = Accounts::table('requests');
        $before = PHP_INT_MAX;
        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE id<%d AND order_id IS NOT NULL ORDER BY id DESC LIMIT 100", $before));
            if (!$rows) break;
            $before = (int) end($rows)->id;
            $orders = wc_get_orders(['include' => array_map('intval', array_column($rows, 'order_id')), 'limit' => count($rows)]);
            $orders = array_combine(array_map(static fn($order) => $order->get_id(), $orders), $orders);
            update_meta_cache('user', array_unique(array_map('intval', array_column($rows, 'owner_id'))));
            foreach ($rows as $row) {
                $order = $orders[(int) $row->order_id] ?? null;
                if (!$order || (int) $order->get_customer_id() !== (int) $row->owner_id) {
                    NotificationQueue::alert('order-link:' . $row->id, 'Solicitação ' . $row->id . ' apresenta vínculo WooCommerce indisponível ou titular divergente. Conferir o histórico antes de cobrar ou entregar.', (int) $row->id);
                    continue;
                }
                $paid = self::paid($order);
                $financialException = !$paid || (bool) $order->get_meta('_rak_payment_conflict');
                if ($awaiting) {
                    if ($paid || $order->has_status(['cancelled', 'refunded', 'failed']) || (float) $order->get_total_refunded() > 0) continue;
                } elseif (!$exceptions && $financialException) continue;
                if (!$financialException && $exceptions) continue;
                $snapshot = json_decode($row->snapshot, true) ?: [];
                $operations = RequestOperations::read($row);
                Vouchers::sync($row);
                foreach ($snapshot['lines'] ?? [] as $index => $original) {
                    $line = array_replace($original, $operations['lines'][$index] ?? []);
                    if (!$paid && !$order->get_date_paid() && !(float) $order->get_total_refunded() && ($filters['finance_history'] ?? '') !== '1' && !RequestFinance::open($line)) continue;
                    $voucher = VoucherRepository::get((int) $row->id, $index);
                    if ($voucher && $voucher->state === 'used') $line['pickupStatus'] = 'collected';
                    [$person, $item] = self::item($snapshot, $line);
                    $holder = $snapshot['responsible']['name'] ?? '';
                    $registration = self::registration($line, $item);
                    $entry = ['row' => $row, 'index' => $index, 'line' => $line, 'holder' => $holder, 'item' => $item, 'person' => $person,
                        'cpf' => $person['cpf'] ?? $line['cpf'] ?? '', 'registration' => $registration, 'version' => $operations['version'], 'order' => $order, 'voucher' => $voucher];
                    if (self::matches($entry, $filters)) yield $entry;
                }
            }
        } while (count($rows) === 100);
    }
}
