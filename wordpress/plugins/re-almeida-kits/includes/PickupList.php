<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class PickupList {
    public const ACTION = 'rak_pickup_list';
    private const PAGE_SIZE = '_rak_pickup_page_size';
    private const FILTERS = ['kit_q', 'kit_state', 'kit_race', 'kit_mode', 'kit_distance', 'kit_location'];

    public static function released(array $entry): bool {
        if (!KitRelease::PHYSICAL_PICKUP && empty($entry['line']['bib'])) return false;
        if (($entry['voucher']->state ?? '') !== 'released' || ($entry['line']['pickupStatus'] ?? '') === 'collected') return false;
        $snapshot = json_decode($entry['row']->snapshot, true) ?: [];
        return Vouchers::decision($entry['order'], $snapshot, $entry['line'], 'released')[0] === 'released';
    }

    private static function candidates(array $filters, string $state): \Generator {
        yield from RequestQueue::entries($filters);
        if ($state === 'used') yield from RequestQueue::entries($filters, true);
    }

    private static function text(string $key, ?array $input = null): string {
        $input ??= $_GET;
        return is_string($input[$key] ?? null) ? sanitize_text_field(wp_unslash($input[$key])) : '';
    }

    private static function criteria(array $input): array {
        $criteria = [];
        foreach (self::FILTERS as $key) $criteria[$key] = self::text($key, $input);
        $criteria['kit_state'] = KitRelease::PHYSICAL_PICKUP && $criteria['kit_state'] === 'used' ? 'used' : 'released';
        return $criteria;
    }

    private static function matching(array $criteria, array &$races, array &$distances, array &$locations): \Generator {
        $filters = RequestQueue::filters(['previous' => '1', 'finance_history' => '1']);
        $state = $criteria['kit_state'];
        $query = mb_strtolower(remove_accents($criteria['kit_q']), 'UTF-8');
        $digits = preg_match('/^[0-9. -]+$/D', $query) ? Identity::digits($query) : '';
        foreach (self::candidates($filters, $state) as $entry) {
            $line = $entry['line'];
            if (($entry['voucher']->state ?? '') !== $state || ($state === 'released' && !self::released($entry))) continue;
            $races[$line['raceId']] = $line['race'];
            $point = RequestQueue::pickupLocation($entry);
            $km = (string) ($line['distance'] ?? $entry['item']['distance'] ?? '');
            if ($point !== '') $locations[$point] = $point;
            if ($km !== '') $distances[$km] = $km;
            $values = ['kit_race' => (string) $line['raceId'], 'kit_mode' => $line['modality'], 'kit_distance' => $km, 'kit_location' => $point];
            foreach ($values as $key => $value) {
                if ($criteria[$key] !== '' && $criteria[$key] !== $value) continue 2;
            }
            $searchable = implode(' ', [$line['participant'], $entry['registration'], $line['bib'] ?? '', $entry['cpf']]);
            if ($query !== '' && !str_contains(mb_strtolower(remove_accents($searchable), 'UTF-8'), $query)
                && ($digits === '' || !str_contains($entry['cpf'], $digits))) continue;
            yield $entry;
        }
    }

    public static function export(): void {
        if (!current_user_can(Vouchers::CAPABILITY) || !current_user_can(PickupStaff::EXPORT)) wp_die('Acesso restrito.', '', ['response' => 403]);
        check_admin_referer(self::ACTION);
        $criteria = self::criteria($_POST);
        $format = self::text('kit_export');
        if (!in_array($format, ['all', 'selected'], true)) wp_die('Formato inválido.', '', ['response' => 400]);
        $selectedOnly = $format === 'selected';
        $keys = $_POST['rak_pickup_selected'] ?? [];
        if (!is_array($keys) || count($keys) > 200) wp_die('Confira a seleção de kits.', '', ['response' => 400]);
        $selected = array_filter($keys, static fn($key) => is_string($key) && preg_match('/^[1-9][0-9]{0,17}:[0-9]{1,8}$/D', $key));
        if ($selectedOnly && !$selected) wp_die('Selecione os kits desta página.', '', ['response' => 400]);
        $entries = static function () use ($criteria, $selectedOnly, $selected): \Generator {
            $races = $distances = $locations = [];
            foreach (self::matching($criteria, $races, $distances, $locations) as $entry) {
                if (!$selectedOnly || in_array($entry['row']->id . ':' . $entry['index'], $selected, true)) yield $entry;
            }
        };
        RequestExport::send($entries(), false, ['type' => 'conferência', 'race' => absint($criteria['kit_race']) ?: 'todas',
            'selected' => $selectedOnly ? array_values($selected) : [], 'filters' => array_keys(array_filter($criteria))], true);
    }

    private static function select(string $field, string $label, array $options, string $value): void {
        printf('<label>%s<select name="%s">', esc_html($label), esc_attr($field));
        foreach ($options as $id => $option) {
            printf('<option value="%s"%s>%s</option>', esc_attr($id), selected($value, (string) $id, false), esc_html($option));
        }
        echo '</select></label>';
    }

    private static function record(): void {
        if (!isset($_POST['rak_pickup_submit'])) return;
        if (!current_user_can(Vouchers::CAPABILITY)) wp_die('Acesso restrito.', '', ['response' => 403]);
        check_admin_referer(self::ACTION);
        $submit = $_POST['rak_pickup_submit'];
        $keys = $submit === 'batch' ? ($_POST['rak_pickup_selected'] ?? []) : [$submit];
        if (!is_array($keys) || !$keys || count($keys) > 200) {
            echo '<p role="alert">Confira a seleção de kits e tente novamente.</p>';
            return;
        }
        $successes = 0;
        $errors = [];
        $invalid = count($keys) - count(array_filter($keys, 'is_string'));
        if ($invalid) $errors[] = 'A seleção contém referências inválidas.';
        foreach (array_unique(array_filter($keys, 'is_string')) as $key) {
            if (!preg_match('/^([1-9][0-9]{0,17}):([0-9]{1,8})$/D', $key, $match)) {
                $errors[] = 'Referência de kit inválida.';
                continue;
            }
            $voucher = VoucherRepository::get((int) $match[1], (int) $match[2]);
            $result = $voucher ? Vouchers::confirm($voucher) : Identity::error('Voucher não encontrado.', 404);
            if (is_wp_error($result)) {
                $errors[] = sprintf('Solicitação %d, participante %d. %s', (int) $match[1], (int) $match[2] + 1, $result->get_error_message());
            } else {
                $successes++;
            }
        }
        printf('<p role="status">%d retirada(s) registrada(s). %d registro(s) não atualizado(s).</p>', $successes, count($errors));
        if ($errors) {
            echo '<ul class="ul-disc">';
            foreach ($errors as $error) printf('<li>%s</li>', esc_html($error));
            echo '</ul>';
        }
    }

    public static function render(): void {
        echo '<section class="rak-pickup-list" aria-labelledby="rak-pickup-list-title"><h2 id="rak-pickup-list-title">Kits liberados para retirada</h2>';
        if (KitRelease::PHYSICAL_PICKUP) self::record();
        $criteria = self::criteria($_GET);
        $state = $criteria['kit_state'];
        $size = (int) get_user_meta(get_current_user_id(), self::PAGE_SIZE, true);
        $requested = (int) self::text('kit_limit');
        if (in_array($requested, [50, 100, 200], true) && wp_verify_nonce(self::text('kit_limit_nonce'), self::PAGE_SIZE)) {
            if ($size !== $requested) update_user_meta(get_current_user_id(), self::PAGE_SIZE, $requested);
            $size = $requested;
        }
        if (!in_array($size, [50, 100, 200], true)) $size = 50;
        $sortOptions = ['name_asc' => 'Participante — A a Z', 'name_desc' => 'Participante — Z a A',
            'date_desc' => 'Solicitação — mais recentes', 'date_asc' => 'Solicitação — mais antigas', 'bib' => 'Número de peito', 'race' => 'Corrida'];
        $sort = self::text('kit_sort');
        if (!isset($sortOptions[$sort])) $sort = 'name_asc';
        $races = $locations = $distances = [];
        $entries = iterator_to_array(self::matching($criteria, $races, $distances, $locations), false);
        natcasesort($races);
        natcasesort($distances);
        natcasesort($locations);
        RequestQueue::sort($entries, $sort);
        $total = count($entries);
        $pages = max(1, (int) ceil($total / $size));
        $page = min($pages, max(1, absint(self::text('kit_page'))));
        $offset = ($page - 1) * $size;
        $entries = array_slice($entries, $offset, $size);
        $url = add_query_arg($criteria + ['page' => 'rak-pickup', 'kit_sort' => $sort], admin_url('admin.php'));
        echo '<form method="get" class="rak-pickup-filters" action="#rak-pickup-list-title"><input type="hidden" name="page" value="rak-pickup">';
        wp_nonce_field(self::PAGE_SIZE, 'kit_limit_nonce', false);
        printf('<label>Nome, CPF, inscrição ou número de peito<input type="search" name="kit_q" value="%s"></label>', esc_attr($criteria['kit_q']));
        self::select('kit_race', 'Corrida', ['' => 'Todas'] + $races, $criteria['kit_race']);
        self::select('kit_mode', 'Modalidade', ['' => 'Todas', 'oficial' => 'Kit Oficial', 'appai' => 'APPAI'], $criteria['kit_mode']);
        self::select('kit_distance', 'Quilometragem', ['' => 'Todas'] + $distances, $criteria['kit_distance']);
        self::select('kit_location', 'Local da retirada', ['' => 'Todos'] + $locations, $criteria['kit_location']);
        if (KitRelease::PHYSICAL_PICKUP) self::select('kit_state', 'Situação', ['released' => 'Pendentes de retirada', 'used' => 'Retirados'], $state);
        self::select('kit_sort', 'Ordenar por', $sortOptions, $sort);
        self::select('kit_limit', 'Registros por página', [50 => '50', 100 => '100', 200 => '200'], (string) $size);
        printf('<div class="rak-pickup-filter-actions"><button class="button button-primary">Filtrar</button> <a class="button" href="%s">Limpar filtros</a></div></form>',
            esc_url(PickupStaff::url() . '#rak-pickup-list-title'));
        printf('<p>%d registro(s). Exibindo %d a %d.</p>', $total, $total ? $offset + 1 : 0, $offset + count($entries));
        self::table($entries, KitRelease::PHYSICAL_PICKUP && $state === 'released' && (bool) $entries, add_query_arg('kit_page', $page, $url), $criteria);
        if ($pages > 1) {
            echo '<nav aria-label="Páginas dos kits">';
            foreach (['Anterior' => $page - 1, 'Próxima' => $page + 1] as $label => $target) {
                if ($target >= 1 && $target <= $pages) printf('<a class="button" href="%s">%s</a> ',
                    esc_url(add_query_arg('kit_page', $target, $url) . '#rak-pickup-list-title'), esc_html($label));
            }
            printf('<span>Página %d de %d</span></nav>', $page, $pages);
        }
        echo '</section>';
    }

    private static function table(array $entries, bool $pending, string $url, array $criteria): void {
        $canExport = current_user_can(PickupStaff::EXPORT);
        $export = admin_url('admin-post.php');
        if ($canExport) {
            printf('<form id="rak-pickup-race-export" method="post" action="%s" hidden><input type="hidden" name="action" value="rak_pickup_export">', esc_url($export));
            wp_nonce_field('rak_pickup_export', '_wpnonce', false);
            echo '</form>';
        }
        printf('<form class="rak-pickup-selection" method="post" action="%s">', esc_url($url . '#rak-pickup-list-title'));
        wp_nonce_field(self::ACTION, '_wpnonce', false);
        if ($pending || $canExport) echo '<div class="rak-pickup-actions" role="group" aria-label="Exportação e retiradas">';
        if ($canExport) {
            foreach ($criteria as $key => $value) printf('<input type="hidden" name="%s" value="%s">', esc_attr($key), esc_attr($value));
            echo '<label>Corrida para exportar <select name="race" form="rak-pickup-race-export"><option value="">Todas as corridas</option>';
            foreach (get_posts(['post_type' => 'corrida', 'post_status' => 'publish', 'numberposts' => -1]) as $race) {
                printf('<option value="%d">%s</option>', $race->ID, esc_html(get_the_title($race)));
            }
            echo '</select></label><button class="button" form="rak-pickup-race-export">Exportar planilha de conferência</button>';
            printf('<button class="button" name="action" value="rak_pickup_export" formaction="%s">Exportar kits filtrados (.xlsx)</button>',
                esc_url(add_query_arg('kit_export', 'all', $export)));
            if ($pending) printf('<button class="button" name="action" value="rak_pickup_export" data-kit-export-selected formaction="%s" disabled>Exportar selecionados (.xlsx)</button>',
                esc_url(add_query_arg('kit_export', 'selected', $export)));
        }
        if ($pending) echo '<span role="status" data-kit-count>0 selecionados</span> <button class="button button-primary" name="rak_pickup_submit" value="batch" disabled>Registrar retiradas selecionadas</button>';
        if ($pending || $canExport) echo '</div>';
        if (!$entries) {
            echo '</form>';
            return;
        }
        echo '<div class="rak-pickup-table" role="region" aria-label="Tabela de kits" tabindex="0"><table class="widefat striped"><thead><tr>';
        if ($pending) echo '<th scope="col"><input type="checkbox" data-kit-all aria-label="Selecionar kits desta página"></th>';
        foreach (['person' => 'Participante', 'race' => 'Corrida', 'mode' => 'Modalidade', 'registration' => 'Inscrição / Matrícula',
            'bib' => 'Nº de peito', 'shirt' => 'Camisa / Chip', 'distance' => 'Quilometragem', 'location' => 'Local da retirada',
            'additional' => 'Itens adicionais', 'status' => 'Situação'] as $column => $label) {
            printf('<th scope="col" class="rak-kit-%s">%s</th>', esc_attr($column), esc_html($label));
        }
        if ($pending) echo '<th scope="col">Ação</th>';
        echo '</tr></thead><tbody>';
        foreach ($entries as $entry) {
            $line = $entry['line'];
            $key = $entry['row']->id . ':' . $entry['index'];
            echo '<tr>';
            if ($pending) printf('<td><input type="checkbox" name="rak_pickup_selected[]" value="%s" aria-label="%s"></td>', esc_attr($key),
                esc_attr('Selecionar ' . $line['participant'] . ' — ' . $line['race']));
            foreach ([$line['participant'], $line['race'], $line['modality'] === 'appai' ? 'APPAI' : 'Kit Oficial',
                $entry['registration'], $line['bib'] ?? '', RequestExport::shirtOrChip($entry),
                $line['distance'] ?? $entry['item']['distance'] ?? '', RequestQueue::pickupLocation($entry)] as $value) {
                printf('<td>%s</td>', esc_html((string) $value !== '' ? $value : '—'));
            }
            printf('<td class="rak-kit-additional">%s</td><td>%s</td>', esc_html(AdditionalPickup::label($line + $entry['item']) ?? '—'),
                KitRelease::PHYSICAL_PICKUP ? ($pending ? 'Liberado' : 'Retirado') : 'Kit liberado');
            if ($pending) printf('<td><button class="button" name="rak_pickup_submit" value="%s">Registrar retirada</button></td>', esc_attr($key));
            echo '</tr>';
        }
        echo '</tbody></table></div></form>';
    }
}
