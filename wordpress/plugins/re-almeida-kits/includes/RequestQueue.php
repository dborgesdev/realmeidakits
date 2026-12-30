<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class RequestQueue {
    public static function paid($order): bool {
        return $order && $order->has_status(['processing', 'completed']) && $order->is_paid() &&
            $order->get_date_paid() && !self::fullyRefunded($order);
    }

    public static function fullyRefunded($order): bool {
        $refunded = (float) $order->get_total_refunded();
        return $order->has_status('refunded') || ($refunded > 0 && $refunded >= (float) $order->get_total());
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
                    if (isset($line['modality'])) $item['modality'] = $line['modality'];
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
        foreach (['q', 'race', 'modality', 'documents', 'pickup', 'voucher', 'previous', 'finance_history', 'request',
            'date_from', 'time_from', 'date_until', 'time_until', 'pickup_location'] as $key) {
            $result[$key] = is_string($input[$key] ?? null) ? sanitize_text_field(wp_unslash($input[$key])) : '';
        }
        return $result;
    }

    public static function pickupLocation(array $entry): string {
        $pickup = $entry['item']['pickup'] ?? $entry['line']['pickup'] ?? '';
        return trim((string) (is_array($pickup) ? ($pickup['label'] ?? '') : $pickup));
    }

    public static function sort(array &$entries, string $sort): void {
        $name = static fn(string $value): string => mb_strtolower(remove_accents($value, 'pt_BR'), 'UTF-8');
        $key = static function (array $entry) use ($sort, $name) {
            return match ($sort) {
                'name_asc', 'name_desc' => $name($entry['line']['participant']),
                'bib' => (string) ($entry['line']['bib'] ?? ''),
                'race' => $name($entry['line']['race']),
                default => $entry['order']->get_date_created()?->getTimestamp() ?? 0,
            };
        };
        $direction = in_array($sort, ['name_desc', 'date_desc'], true) ? -1 : 1;
        usort($entries, static function (array $a, array $b) use ($sort, $key, $direction): int {
            $left = $key($a);
            $right = $key($b);
            $comparison = $sort === 'bib' ? strnatcmp($left, $right) : $left <=> $right;
            return ($direction * $comparison) ?: ([$a['row']->id, $a['index']] <=> [$b['row']->id, $b['index']]);
        });
    }

    public static function period(array $filters): ?array {
        $bounds = [];
        foreach (['from', 'until'] as $side) {
            $date = $filters['date_' . $side] ?? '';
            $time = $filters['time_' . $side] ?? '';
            if ($date === '' && $time === '') continue;
            $value = $date . ' ' . ($time ?: '00:00');
            $boundary = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, wp_timezone());
            if (!$boundary || $boundary->format('Y-m-d H:i') !== $value) return null;
            if ($side === 'until' && $time === '') $boundary = $boundary->modify('+1 day');
            $bounds[$side] = $boundary->getTimestamp();
        }
        if (isset($bounds['from'], $bounds['until']) && $bounds['from'] >= $bounds['until']) return null;
        return $bounds;
    }

    public static function matches(array $entry, array $filters, ?array $period): bool {
        if ($period === null) return false;
        if ($period) {
            $created = $entry['order']->get_date_created()?->getTimestamp();
            if ($created === null || $created < ($period['from'] ?? PHP_INT_MIN) ||
                $created >= ($period['until'] ?? PHP_INT_MAX)) return false;
        }
        $line = $entry['line'];
        if (($filters['pickup_location'] ?? '') !== '' && $filters['pickup_location'] !== self::pickupLocation($entry)) return false;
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

    public static function intactLink(object $row, $order): bool {
        $id = (int) $row->order_id;
        $request = (int) $row->id;
        if (!$id) return false;
        $option = 'rak_link_issue_' . $request;
        if (!$order) {
            if (OrderRetention::wasDiscardedUnpaid($id, $request)) { delete_option($option); return false; }
            $kind = 'missing';
            $detail = 'pedido inexistente no WooCommerce';
        } elseif ($order->has_status('trash')) {
            if (OrderRetention::discardedUnpaid($order) && get_userdata((int) $row->owner_id) &&
                (int) $order->get_customer_id() === (int) $row->owner_id) {
                if (get_option($option)) delete_option($option);
                return false;
            }
            $kind = 'trashed';
            $detail = 'pedido na lixeira do WooCommerce com histórico ou pendência financeira';
        } elseif (!get_userdata((int) $row->owner_id)) {
            $kind = 'account-missing';
            $detail = 'conta do titular excluída ou ausente no WordPress';
        } elseif ((int) $order->get_customer_id() === (int) $row->owner_id) {
            if (get_option($option)) delete_option($option);
            return true;
        } elseif (!(int) $order->get_customer_id() && $order->get_meta('_anonymized') === 'yes') {
            if (get_option($option)) delete_option($option);
            return false;
        } else {
            $kind = 'owner-mismatch';
            $detail = 'titular do pedido divergente do titular da solicitação';
        }
        $signature = [$kind, $id, (int) $row->owner_id, $order ? (int) $order->get_customer_id() : null];
        $issue = get_option($option, []);
        if (($issue['signature'] ?? null) !== $signature || empty($issue['notification'])) {
            Accounts::locked($option, static function () use ($option, $signature, $request, $id, $detail): void {
                $current = get_option($option, []);
                if (($current['signature'] ?? null) !== $signature) {
                    $current = ['signature' => $signature, 'episode' => wp_generate_uuid4()];
                    if (!update_option($option, $current, false)) return;
                }
                if (!empty($current['notification'])) return;
                $notified = NotificationQueue::enqueue('link-issue:' . $request . ':' . $current['episode'], $request, get_option('admin_email'),
                    'Intervenção necessária — Re Almeida Kits',
                    '<p>' . esc_html("Solicitação #$request, pedido #$id: $detail. Confira o histórico antes de cobrar ou entregar.") . '</p>' .
                    TransactionalMail::button(admin_url('edit.php?post_type=corrida&page=rak-requests&view=exceptions'), 'Abrir Central Operacional'));
                if ($notified) update_option($option, $current + ['notification' => $notified], false);
            });
        }
        return false;
    }

    public static function entries(array $filters, bool $exceptions = false, bool $awaiting = false, bool $includeCancelled = false): \Generator {
        if (!function_exists('wc_get_orders')) return;
        $period = self::period($filters);
        if ($period === null) return;
        global $wpdb;
        $table = Accounts::table('requests');
        $statuses = wc_get_order_statuses();
        $before = PHP_INT_MAX;
        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE id<%d AND order_id IS NOT NULL ORDER BY id DESC LIMIT 100", $before));
            if (!$rows) break;
            $before = (int) end($rows)->id;
            // HPOS maps post__in to the order ID, and the legacy store passes it to WP_Query.
            $orders = wc_get_orders(['post__in' => array_map('intval', array_column($rows, 'order_id')),
                'type' => 'shop_order', 'status' => [...array_keys($statuses), 'trash'], 'limit' => count($rows)]);
            $orders = array_combine(array_map(static fn($order) => $order->get_id(), $orders), $orders);
            cache_users(array_unique(array_map('intval', array_column($rows, 'owner_id'))));
            $vouchers = VoucherRepository::forRequests(array_column($rows, 'id'));
            foreach ($rows as $row) {
                $order = $orders[(int) $row->order_id] ?? wc_get_order((int) $row->order_id);
                if (!self::intactLink($row, $order) || !isset($statuses['wc-' . $order->get_status()])) continue;
                $paid = self::paid($order);
                $financialException = !$paid || (bool) $order->get_meta('_rak_payment_conflict');
                if ($awaiting) {
                    if ($paid || $order->has_status(['cancelled', 'refunded', 'failed']) || (float) $order->get_total_refunded() > 0) continue;
                } elseif (!$exceptions && $financialException) continue;
                if (!$financialException && $exceptions) continue;
                $snapshot = json_decode($row->snapshot, true) ?: [];
                $operations = RequestOperations::read($row);
                foreach ($snapshot['lines'] ?? [] as $index => $original) {
                    $line = array_replace($original, $operations['lines'][$index] ?? []);
                    if (!$paid && !$order->get_date_paid() && !(float) $order->get_total_refunded() && ($filters['finance_history'] ?? '') !== '1' && !RequestFinance::open($line)) continue;
                    $voucher = $vouchers[$row->id][$index] ?? null;
                    if (!$includeCancelled && RequestOperations::cancelled($line, $order) &&
                        ($voucher->state ?? '') !== 'used' && ($line['pickupStatus'] ?? '') !== 'collected') continue;
                    $line['pickupStatus'] = Vouchers::pickupStatus($line, $voucher);
                    [$person, $item] = self::item($snapshot, $line);
                    $holder = $snapshot['responsible']['name'] ?? '';
                    $registration = self::registration($line, $item);
                    $entry = ['row' => $row, 'index' => $index, 'line' => $line, 'holder' => $holder, 'item' => $item, 'person' => $person,
                        'cpf' => $person['cpf'] ?? $line['cpf'] ?? '', 'registration' => $registration, 'version' => $operations['version'], 'order' => $order, 'voucher' => $voucher];
                    if (self::matches($entry, $filters, $period)) yield $entry;
                }
            }
        } while (count($rows) === 100);
    }
}
