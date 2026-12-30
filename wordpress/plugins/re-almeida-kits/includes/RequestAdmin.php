<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class RequestAdmin {
    private const PAGE = 'rak-requests';
    private const NONCE = 'rak_operations';
    private const PAGE_SIZES = [50, 100, 200];
    private const PAGE_SIZE_META = 'rak_requests_per_page';

    public static function boot(): void {
        add_action('admin_menu', static function (): void {
            $screen = add_submenu_page('edit.php?post_type=corrida', 'Solicitações', 'Solicitações', RequestOperations::CAPABILITY,
                self::PAGE, [self::class, 'render']);
            add_action('load-' . $screen, static function (): void {
                wp_enqueue_style('rak-operations', plugins_url('assets/requests.css', FILE), [], VERSION);
                wp_enqueue_script('rak-operations', plugins_url('assets/requests.js', FILE), [], VERSION, true);
            });
        });
        add_action('wp_ajax_rak_operations_save', [self::class, 'save']);
        add_action('wp_ajax_rak_operations_detail', [self::class, 'detail']);
        add_action('wp_ajax_rak_operations_edit', [self::class, 'edit']);
        add_action('admin_post_rak_operations_export', [self::class, 'export']);
        add_action('admin_post_rak_request_document', [self::class, 'download']);
    }

    private static function authorize(): void {
        if (!current_user_can(RequestOperations::CAPABILITY)) wp_die('Acesso restrito.', '', ['response' => 403]);
        if (!KitOrderRepository::ready()) wp_die('A central está indisponível. Confira a instalação do plugin.', '', ['response' => 503]);
        nocache_headers();
        header('Cache-Control: private, no-store');
    }

    private static function url(array $args = []): string {
        return add_query_arg($args + ['post_type' => 'corrida', 'page' => self::PAGE], admin_url('edit.php'));
    }

    private static function text(array $source, string $key): string {
        return isset($source[$key]) && is_string($source[$key]) ? sanitize_text_field(wp_unslash($source[$key])) : '';
    }

    private static function select(string $name, string $label, array $options, string $value): void {
        printf('<label>%s<select name="%s">', esc_html($label), esc_attr($name));
        foreach ($options as $key => $text) {
            printf('<option value="%s"%s>%s</option>', esc_attr($key), selected($value, $key, false), esc_html($text));
        }
        echo '</select></label>';
    }

    private static function pagination(array $args, int $page, int $pages, int $perPage, int $total, string $position): void {
        printf('<div class="rak-pagination"><span>%s</span><form method="get">', esc_html($total
            ? sprintf('%d–%d de %d registros', ($page - 1) * $perPage + 1, min($page * $perPage, $total), $total)
            : '0 registros encontrados'));
        foreach ($args + ['post_type' => 'corrida', 'page' => self::PAGE] as $key => $value) {
            printf('<input type="hidden" name="%s" value="%s">', esc_attr($key), esc_attr($value));
        }
        wp_nonce_field(self::PAGE_SIZE_META, 'rak_page_size_nonce', false);
        self::select('per_page', 'Registros por página', array_combine(self::PAGE_SIZES, self::PAGE_SIZES), (string) $perPage);
        echo '<button class="button">Aplicar</button></form>';
        printf('<nav aria-label="%s"><span>Página %d de %d</span>', esc_attr('Paginação ' . $position), $page, $pages);
        foreach (['Anterior' => $page - 1, 'Próxima' => $page + 1] as $label => $target) {
            if ($target >= 1 && $target <= $pages) {
                printf('<a class="button" href="%s">%s</a>', esc_url(self::url($args + ['paged' => $target])), esc_html($label));
            }
        }
        echo '</nav></div>';
    }

    public static function render(): void {
        self::authorize();
        $filters = RequestQueue::filters($_GET);
        $exceptions = self::text($_GET, 'view') === 'exceptions';
        $awaiting = self::text($_GET, 'view') === 'awaiting';
        $view = $exceptions ? 'exceptions' : ($awaiting ? 'awaiting' : '');
        $sortOptions = ['date_desc' => 'Solicitação — mais recentes', 'date_asc' => 'Solicitação — mais antigas',
            'name_asc' => 'Participante — A a Z', 'name_desc' => 'Participante — Z a A'];
        $sort = self::text($_GET, 'sort');
        if (!isset($sortOptions[$sort])) $sort = 'date_desc';
        $duplicatesOnly = self::text($_GET, 'duplicate_bib') === '1';
        $args = array_filter($filters, static fn($value) => $value !== '') + ['view' => $view, 'sort' => $sort];
        if ($duplicatesOnly) $args['duplicate_bib'] = '1';
        $bibs = [];
        if ($duplicatesOnly) {
            try {
                $bibs = RequestOperations::bibAssignments($filters['race']);
            } catch (\RuntimeException $failure) {
                wp_die(esc_html($failure->getMessage()), '', ['response' => 503]);
            }
        }
        $user = get_current_user_id();
        $perPage = (int) get_user_meta($user, self::PAGE_SIZE_META, true);
        $page = max(1, absint(self::text($_GET, 'paged')));
        $requested = (int) self::text($_GET, 'per_page');
        if (in_array($requested, self::PAGE_SIZES, true) &&
            wp_verify_nonce(self::text($_GET, 'rak_page_size_nonce'), self::PAGE_SIZE_META)) {
            if ($perPage !== $requested) update_user_meta($user, self::PAGE_SIZE_META, $requested);
            $perPage = $requested;
            $page = 1;
        }
        if (!in_array($perPage, self::PAGE_SIZES, true)) $perPage = self::PAGE_SIZES[0];
        $entries = $races = $locations = $requests = $orders = [];
        $pendingLabel = KitRelease::PHYSICAL_PICKUP ? 'Inscrições com retirada pendente' : 'Kits aguardando liberação';
        $readyLabel = KitRelease::PHYSICAL_PICKUP ? 'Inscrições retiradas' : 'Kits liberados';
        $counts = ['Inscrições aguardando análise' => 0, 'Inscrições com documentos rejeitados' => 0,
            $pendingLabel => 0, $readyLabel => 0];
        $period = RequestQueue::period($filters);
        $baseFilters = array_replace(RequestQueue::filters([]), array_intersect_key($filters, array_flip(['previous', 'finance_history', 'request'])));
        foreach (RequestQueue::entries($baseFilters, $exceptions, $awaiting, true) as $entry) {
            $line = $entry['line'];
            $races[$line['raceId']] = $line['race'] . (RequestQueue::past($line) ? ' (Anterior)' : ' (Atual/futura ou sem data)');
            $location = RequestQueue::pickupLocation($entry);
            if ($location !== '') $locations[$location] = $location;
            if (!RequestQueue::matches($entry, $filters, $period)) continue;
            if ($duplicatesOnly && count($bibs[$line['raceId']][RequestOperations::bibKey((string) ($line['bib'] ?? ''))] ?? []) < 2) continue;
            $requests[$entry['row']->id] = true;
            $orders[$entry['order']->get_id()] = true;
            $entries[] = $entry;
            if (RequestOperations::cancelled($line, $entry['order'])) continue;
            $counts['Inscrições aguardando análise'] += (int) ($line['documentStatus'] === 'pending_review');
            $counts['Inscrições com documentos rejeitados'] += (int) ($line['documentStatus'] === 'rejected');
            $counts[$pendingLabel] += (int) (KitRelease::PHYSICAL_PICKUP ? $line['pickupStatus'] !== 'collected' : $line['pickupStatus'] === 'pending');
            $counts[$readyLabel] += (int) (KitRelease::PHYSICAL_PICKUP ? $line['pickupStatus'] === 'collected' : $line['pickupStatus'] === 'ready');
        }
        RequestQueue::sort($entries, $sort);
        $total = count($entries);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $entries = array_slice($entries, ($page - 1) * $perPage, $perPage);
        asort($races);
        natcasesort($locations);
        printf('<div class="wrap rak-operations" data-ajax="%s" data-nonce="%s"><h1>Central de Retirada de Kits</h1>',
            esc_url(admin_url('admin-ajax.php')), esc_attr(wp_create_nonce(self::NONCE)));
        printf('<nav class="nav-tab-wrapper" aria-label="Visões"><a class="nav-tab%s" href="%s">Pagamentos confirmados</a><a class="nav-tab%s" href="%s">Exceções financeiras</a></nav>',
            $exceptions || $awaiting ? '' : ' nav-tab-active', esc_url(self::url()), $exceptions ? ' nav-tab-active' : '', esc_url(self::url(['view' => 'exceptions'])));
        printf('<nav class="rak-shortcuts" aria-label="Acessos operacionais"><a class="button" href="%s">Analisar documentos antes do pagamento</a><a class="button" href="%s">%s</a>', esc_url(self::url(['view' => 'awaiting'])), esc_url(admin_url('admin.php?page=rak-pickup')), KitRelease::PHYSICAL_PICKUP ? 'Conferir vouchers e registrar retirada' : 'Conferir e liberar kits');
        if (Coupons::allowed()) printf('<a class="button" href="%s">Cupons de desconto</a>', esc_url(Coupons::url()));
        echo '</nav>';
        NotificationQueue::renderIssues();
        if (!$exceptions) {
            echo '<div class="rak-metrics">';
            foreach (['Pedidos WooCommerce' => count($orders), 'Solicitações' => count($requests)] + $counts as $label => $count) {
                printf('<div><strong>%d</strong><span>%s</span></div>', $count, esc_html($label));
            }
            echo '</div>';
        }
        printf('<form method="get" class="rak-filters"><input type="hidden" name="post_type" value="corrida"><input type="hidden" name="page" value="%s"><input type="hidden" name="view" value="%s">',
            esc_attr(self::PAGE), esc_attr($view));
        echo '<h2>Filtros</h2><div class="rak-controls">';
        printf('<label>Nome, CPF, inscrição ou titular<input name="q" type="search" value="%s"></label>', esc_attr($filters['q']));
        self::select('race', 'Corrida', ['' => 'Todas'] + $races, $filters['race']);
        self::select('modality', 'Modalidade', ['' => 'Todas', 'oficial' => 'Kit Oficial', 'appai' => 'APPAI'], $filters['modality']);
        self::select('pickup_location', 'Local da retirada', ['' => 'Todos'] + $locations, $filters['pickup_location']);
        self::select('sort', 'Ordenar por', $sortOptions, $sort);
        printf('<label><input type="checkbox" name="duplicate_bib" value="1"%s> Números de peito duplicados</label>', checked($duplicatesOnly, true, false));
        echo '</div><fieldset><legend>Período de inscrição</legend><div class="rak-controls">';
        foreach (['from' => 'inicial', 'until' => 'final'] as $side => $label) {
            printf('<label>Data %s<input type="date" name="date_%s" value="%s"></label><label>Horário %s<input type="time" name="time_%s" value="%s"></label>',
                $label, $side, esc_attr($filters['date_' . $side]), $label, $side, esc_attr($filters['time_' . $side]));
        }
        printf('</div><p class="description">Horário do WordPress (%s). Para incluir o último minuto, informe o horário seguinte. Sem horário final, inclui o dia inteiro.</p></fieldset>', esc_html(wp_timezone_string()));
        if ($period === null) echo '<p role="alert">Confira as datas e os horários. Cada horário precisa de uma data e o fim deve ser posterior ao início.</p>';
        $advanced = array_intersect_key($args, array_flip(['documents', 'pickup', 'voucher', 'previous', 'finance_history']));
        printf('<details><summary>Filtros avançados%s</summary><div class="rak-controls">', $advanced ? ' (' . count($advanced) . ' ativos)' : '');
        self::select('documents', 'Documentos', ['' => 'Todos'] + RequestOperations::DOCUMENTS, $filters['documents']);
        self::select('pickup', 'Retirada', ['' => 'Todas'] + RequestOperations::PICKUP, $filters['pickup']);
        self::select('voucher', 'Voucher', ['' => 'Todos'] + Vouchers::STATES, $filters['voucher']);
        printf('<label><input type="checkbox" name="previous" value="1"%s> Mostrar corridas anteriores</label>', checked($filters['previous'], '1', false));
        if ($exceptions || $awaiting) printf('<label><input type="checkbox" name="finance_history" value="1"%s> Incluir tentativas fora do período de solicitações</label>', checked($filters['finance_history'], '1', false));
        if ($filters['request'] !== '') printf('<input type="hidden" name="request" value="%d">', absint($filters['request']));
        printf('</div></details><div class="rak-controls"><button class="button button-primary">Filtrar</button><a class="button" href="%s">Limpar filtros</a></div></form>',
            esc_url(self::url(['view' => $view])));
        if (!$exceptions) {
            printf('<form method="post" id="rak-export" action="%s" class="rak-action-bar"><input type="hidden" name="action" value="rak_operations_export">', esc_url(admin_url('admin-post.php')));
            wp_nonce_field(self::NONCE, '_wpnonce', false);
            printf('<input type="hidden" name="view" value="%s">', esc_attr($view));
            foreach ($filters as $key => $value) printf('<input type="hidden" name="%s" value="%s">', esc_attr($key), esc_attr($value));
            if ($duplicatesOnly) echo '<input type="hidden" name="duplicate_bib" value="1">';
            echo '<fieldset><legend>Exportação</legend><div class="rak-controls"><button class="button" name="format" value="all">Exportar filtros (.xlsx)</button><button class="button" name="format" value="selected" data-selection disabled>Exportar selecionados</button></div></fieldset>';
            echo '<fieldset><legend>Operações em lote</legend><div class="rak-controls"><button class="button" name="format" value="files" data-selection disabled>Baixar anexos selecionados (.zip)</button>';
            echo '<button type="button" class="button" data-batch="approve" data-selection disabled>Aprovar selecionados</button>';
            if (KitRelease::PHYSICAL_PICKUP) self::select('batchPickup', 'Preparação do kit em lote', array_diff_key(RequestOperations::PICKUP, ['collected' => true]), 'pending');
            if (KitRelease::PHYSICAL_PICKUP) echo '<button type="button" class="button" data-batch="pickup" data-selection disabled>Aplicar preparação</button>';
            echo '</div></fieldset><span data-selection-count role="status">0 selecionados nesta página</span></form>';
        }
        echo '<p role="status" id="rak-feedback"></p>';
        self::pagination($args, $page, $pages, $perPage, $total, 'superior');
        if (!$entries) echo '<p class="rak-empty">Nenhum participante encontrado nesta visão.</p>';
        else {
            echo '<div class="rak-table" role="region" aria-label="Tabela de solicitações" tabindex="0"><table class="widefat striped"><thead><tr>';
            if (!$exceptions) echo '<th><input type="checkbox" aria-label="Selecionar página" id="rak-select-all"></th>';
            $nameSort = $sort === 'name_asc' ? 'name_desc' : 'name_asc';
            printf('<th scope="col"%s><a href="%s">Participante e titular</a></th>',
                str_starts_with($sort, 'name_') ? ' aria-sort="' . ($sort === 'name_asc' ? 'ascending' : 'descending') . '"' : '',
                esc_url(self::url(array_replace($args, ['sort' => $nameSort]))));
            foreach (['Corrida e modalidade', 'Inscrição', 'Nº de peito', 'Documentos', 'Retirada', 'Voucher'] as $heading) printf('<th scope="col">%s</th>', esc_html($heading));
            printf('<th scope="col"%s>Pagamento<br><a href="%s">Data da solicitação</a></th><th scope="col">Ações</th>',
                str_starts_with($sort, 'date_') ? ' aria-sort="' . ($sort === 'date_asc' ? 'ascending' : 'descending') . '"' : '',
                esc_url(self::url(array_replace($args, ['sort' => $sort === 'date_desc' ? 'date_asc' : 'date_desc']))));
            echo '</tr></thead><tbody>';
            foreach ($entries as $entry) self::row($entry, $exceptions);
            echo '</tbody></table></div>';
        }
        self::pagination($args, $page, $pages, $perPage, $total, 'inferior');
        PickupStaff::history();
        echo '<dialog id="rak-detail" aria-label="Detalhes da solicitação"><button type="button" class="button" data-close>Fechar</button><p role="status" data-detail-status></p><div data-content></div></dialog></div>';
    }

    private static function row(array $entry, bool $exceptions): void {
        $line = $entry['line'];
        $id = (int) $entry['row']->id;
        $index = (int) $entry['index'];
        printf('<tr data-request="%d" data-line="%d" data-version="%d">', $id, $index, $entry['version']);
        $cancelled = RequestOperations::cancelled($line, $entry['order']);
        if (!$exceptions && $cancelled) echo '<td></td>';
        if (!$exceptions && !$cancelled) printf('<td><input type="checkbox" form="rak-export" name="selected[]" value="%d:%d" aria-label="%s"></td>', $id, $index, esc_attr('Selecionar ' . $line['participant']));
        printf('<td><strong><button type="button" class="button-link" data-view>%s</button></strong>%s</td><td>%s<small>%s</small></td><td>%s</td>', esc_html($line['participant']),
            $entry['holder'] && $entry['holder'] !== $line['participant'] ? '<small>Titular: ' . esc_html($entry['holder']) . '</small>' : '',
            esc_html($line['race']), esc_html($line['modality'] === 'appai' ? 'APPAI' : 'Kit Oficial'), esc_html($entry['registration'] !== '' ? $entry['registration'] : '—'));
        if ($exceptions || $cancelled) {
            printf('<td>%s</td><td>%s</td><td>%s</td>', esc_html($line['bib'] ?? '—'), esc_html(RequestOperations::DOCUMENTS[$line['documentStatus']]), esc_html($cancelled ? 'Cancelada' : RequestOperations::PICKUP[$line['pickupStatus']]));
        } else {
            printf('<td><input class="rak-bib" name="bib" aria-label="Número de peito" maxlength="32" value="%s"%s></td><td>',
                esc_attr($line['bib'] ?? ''), wp_readonly(!KitRelease::PHYSICAL_PICKUP && $line['pickupStatus'] === 'collected', true, false));
            self::select('documentStatus', 'Situação documental', RequestOperations::DOCUMENTS, $line['documentStatus']);
            printf('<details><summary>Motivo da pendência</summary><label>Motivo exibido ao titular<input name="documentReason" maxlength="500" value="%s"></label></details>', esc_attr($line['documentReason'] ?? ''));
            echo '</td><td>';
            if (KitRelease::PHYSICAL_PICKUP) self::select('pickupStatus', 'Situação de retirada', $line['pickupStatus'] === 'collected' ? ['collected' => 'Retirado'] : array_diff_key(RequestOperations::PICKUP, ['collected' => true]), $line['pickupStatus']);
            elseif ($line['pickupStatus'] === 'collected' || !KitReleaseAdmin::allowed()) echo esc_html(RequestOperations::PICKUP[$line['pickupStatus']]);
            else self::select('pickupStatus', 'Situação de retirada', array_intersect_key(RequestOperations::PICKUP,
                ['pending' => true, 'ready' => true]), $line['pickupStatus']);
            echo '</td>';
        }
        $voucher = $entry['voucher'] ?? null;
        printf('<td><strong class="rak-voucher" data-state="%s">%s</strong><details><summary>Detalhes</summary><small>%s</small>%s</details></td>',
            esc_attr($voucher->state ?? 'blocked'), esc_html(Vouchers::STATES[$voucher->state ?? 'blocked']), esc_html($voucher->reason ?? 'Aguardando processamento.'),
            $voucher && $voucher->state === 'used' ? '<small>' . esc_html(($voucher->collected_at ? $voucher->collected_at . ' UTC' : 'Data não registrada') . ' · ' . PickupStaff::collectedBy($voucher)) . '</small>' : '');
        printf('<td>%s<small><a href="%s">Pedido %s</a>%s</small><small>Total: %s</small><small>Criado em %s</small></td><td><div class="rak-row-actions"><button type="button" class="button" data-view>Visualizar</button>',
            esc_html($entry['order']->get_date_paid()?->date_i18n('d/m/Y H:i') ?? '—'),
            esc_url($entry['order']->get_edit_order_url()), esc_html($entry['order']->get_order_number()),
            $exceptions ? ' · ' . esc_html(wc_get_order_status_name($entry['order']->get_status())) : '',
            wp_kses_post(wc_price($entry['order']->get_total())), esc_html($entry['order']->get_date_created()?->date_i18n('d/m/Y H:i') ?? '—'));
        if (!$cancelled && RequestEdit::allowed()) echo ' <button type="button" class="button" data-edit>Editar</button>';
        if (!$exceptions && !$cancelled) echo ' <button type="button" class="button button-primary" data-save>Salvar</button>';
        echo '</div>';
        if ($exceptions && RequestFinance::payable($entry['row'], $entry['order'])) printf('<p><a href="%s">Retomar pagamento</a></p>', esc_url($entry['order']->get_checkout_payment_url()));
        echo '</td></tr>';
    }

    private static function lookup(array $input): array {
        $row = KitOrderRepository::get(absint($input['request'] ?? 0));
        $index = filter_var($input['line'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $snapshot = $row ? json_decode($row->snapshot, true) : [];
        if ($index === false || !isset($snapshot['lines'][$index])) wp_send_json_error('Inscrição não encontrada.', 404);
        return [$row, $index, $snapshot];
    }

    public static function save(): void {
        self::authorize();
        check_ajax_referer(self::NONCE);
        [$row, $index, $snapshot] = self::lookup($_POST);
        $line = RequestOperations::lines($row, $snapshot)[$index];
        $mode = self::text($_POST, 'mode');
        $bib = self::text($_POST, 'bib');
        $patch = [
            'documentReason' => $mode === '' ? self::text($_POST, 'documentReason') : ($line['documentReason'] ?? ''),
            'bib' => $mode === '' ? ($bib === '' ? null : $bib) : ($line['bib'] ?? null),
            'documentStatus' => match ($mode) { 'approve' => 'approved', 'pickup', 'review' => $line['documentStatus'], default => self::text($_POST, 'documentStatus') },
            'pickupStatus' => in_array($mode, ['approve', 'review'], true) ? $line['pickupStatus'] : self::text($_POST, 'pickupStatus'),
        ];
        if ($mode === 'review') $patch['review'] = ['id' => self::text($_POST, 'document'), 'status' => self::text($_POST, 'decision'), 'reason' => self::text($_POST, 'reason')];
        $release = false;
        if (!KitRelease::PHYSICAL_PICKUP) {
            if (!isset($_POST['bib'])) $patch['bib'] = $line['bib'] ?? null;
            $voucher = VoucherRepository::get((int) $row->id, $index);
            $pickup = Vouchers::pickupStatus($line, $voucher);
            $patch['pickupStatus'] = $line['pickupStatus'];
            if ($mode === '' && isset($_POST['pickupStatus'])) {
                $requested = self::text($_POST, 'pickupStatus');
                if (!in_array($requested, ['pending', 'ready'], true) || $pickup === 'collected') {
                    wp_send_json_error('Situação de retirada inválida.', 400);
                }
                if ($requested !== $pickup && !KitReleaseAdmin::allowed()) wp_send_json_error('Edição da retirada restrita à administração.', 403);
                $release = $requested === 'ready' && $pickup !== 'ready';
                if ($release && self::text($_POST, 'confirmed') !== 'yes') wp_send_json_error('Confirme a liberação do kit.', 400);
                if ($release && !KitRelease::validBib($bib ?: (string) ($patch['bib'] ?? ''))) {
                    wp_send_json_error('Informe um número de peito válido antes de liberar.', 400);
                }
                if ($requested === 'pending' && $pickup === 'ready') {
                    $patch['pickupStatus'] = 'pending';
                    $patch['kitReleasePaused'] = true;
                }
            }
        }
        if (strlen($patch['bib'] ?? '') > 32 || strlen($patch['review']['reason'] ?? '') > 500) wp_send_json_error('Texto acima do limite.', 400);
        $result = RequestOperations::update($row, $index, (int) ($_POST['version'] ?? -1), $patch);
        if (is_wp_error($result)) wp_send_json_error($result->get_error_message(), $result->get_error_data()['status']);
        $releaseMessage = '';
        if ($release) {
            $version = RequestOperations::read($row)['version'];
            $voucher = VoucherRepository::get((int) $row->id, $index);
            $result = ($voucher->state ?? '') === 'released' ? true
                : KitReleaseAdmin::manual($row, $index, $snapshot, $version, (string) ($patch['bib'] ?? ''));
            $releaseMessage = is_wp_error($result) ? 'Alterações salvas. Liberação pendente: ' . $result->get_error_message()
                : ($result === true ? 'Alterações salvas. Kit liberado.' : 'Alterações salvas. Liberação enfileirada.');
        }
        $state = RequestOperations::read($row);
        $line = RequestOperations::lines($row, $snapshot)[$index];
        $voucher = VoucherRepository::get((int) $row->id, $index);
        wp_send_json_success(['version' => $state['version'], 'documentStatus' => $line['documentStatus'],
            'pickupStatus' => Vouchers::pickupStatus($line, $voucher), 'releaseMessage' => $releaseMessage,
            'voucherState' => $voucher->state ?? 'blocked', 'voucherLabel' => Vouchers::STATES[$voucher->state ?? 'blocked'],
            'voucherReason' => $voucher->reason ?? 'Aguardando processamento.']);
    }

    public static function edit(): void {
        self::authorize();
        check_ajax_referer(self::NONCE);
        if (!RequestEdit::allowed()) wp_send_json_error('Edição restrita à administração.', 403);
        [$row, $index, $snapshot] = self::lookup($_POST);
        $input = [];
        foreach ($_POST as $key => $value) {
            if (is_string($value)) $input[$key] = $key === 'additionalPickupDetails'
                ? sanitize_textarea_field(wp_unslash($value)) : self::text($_POST, $key);
        }
        $result = RequestEdit::save($row, $index, (int) ($_POST['version'] ?? -1), $input);
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message(),
                'confirmDifference' => $result->get_error_code() === 'rak_edit_difference'], $result->get_error_data()['status']);
        }
        wp_send_json_success();
    }

    public static function detail(): void {
        self::authorize();
        check_ajax_referer(self::NONCE);
        [$row, $index, $snapshot] = self::lookup($_POST);
        $state = RequestOperations::read($row);
        $line = array_replace($snapshot['lines'][$index], $state['lines'][$index] ?? []);
        $order = RequestQueue::order($row);
        if (!$order || (int) $order->get_customer_id() !== (int) $row->owner_id) wp_send_json_error('Pedido vinculado indisponível.', 404);
        $mode = self::text($_POST, 'mode');
        if ($mode === 'edit') {
            if (!RequestEdit::allowed()) wp_send_json_error('Edição restrita à administração.', 403);
            ob_start();
            RequestView::edit($snapshot, $line);
            wp_send_json_success(['html' => ob_get_clean(), 'version' => $state['version']]);
        }
        $canReview = !$order->has_status(['cancelled', 'refunded', 'failed']) && !RequestQueue::fullyRefunded($order);
        Vouchers::sync($row);
        $lines = RequestOperations::lines($row, $snapshot);
        ob_start();
        RequestView::order($row, $snapshot, $lines, $order,
            static fn($index, $line) => self::renderDocuments($row, $snapshot, $index, $line, $canReview));
        self::history($row, $lines, $state, $order);
        wp_send_json_success(['html' => ob_get_clean(), 'version' => $state['version']]);
    }

    private static function renderDocuments(object $row, array $snapshot, int $index, array $line, bool $canReview): void {
        [, $item] = RequestQueue::item($snapshot, $line);
        $requirements = RequestQueue::documents($item, $line);
        foreach ($requirements + array_fill_keys(array_keys($item['documents'] ?? []), []) as $id => $requirement) {
            $token = $item['documents'][$id] ?? '';
            $grant = PersonalDocuments::grant((int) $row->owner_id, $token);
            $record = $grant ? PrivateDocumentStore::record((int) $grant['owner'], $grant['token']) : PrivateDocumentStore::record((int) $row->owner_id, $token);
            $review = $line['reviews'][$id] ?? [];
            printf('<section class="rak-doc"><h5>%s</h5><p>%s</p>', esc_html($requirement['label'] ?? (string) $id),
                esc_html(!$record ? 'Sem arquivo disponível' : (RequestOperations::DOCUMENTS[$review['status'] ?? 'pending_review'] ?? 'Aguardando análise')));
            if ($record) {
                if ($grant) printf('<p>Identificação reutilizada · confirmação %s</p>', esc_html($grant['at']));
                $url = self::documentUrl((int) $row->id, $token);
                printf('<p>%s · %s</p><p><a href="%s" target="_blank" rel="noopener">Visualizar</a> · <a href="%s">Baixar</a></p>',
                    esc_html($record['name'] ?? 'Documento protegido'), esc_html($record['uploadedAt'] ?? 'Data de envio indisponível'),
                    esc_url(add_query_arg('inline', '1', $url)), esc_url($url));
                if (!empty($review['reason'])) printf('<p>Motivo da rejeição: %s</p>', esc_html($review['reason']));
                if ($canReview && !RequestOperations::cancelled($line)) printf('<form data-review data-line="%d"><input type="hidden" name="document" value="%s"><label>Justificativa da rejeição <input name="reason" maxlength="500" value="%s"></label> <button class="button" name="decision" value="approved">Aprovar</button> <button class="button" name="decision" value="rejected">Rejeitar</button></form>',
                    $index, esc_attr($id), esc_attr($review['reason'] ?? ''));
            }
            echo '</section>';
        }
        if (!$requirements && empty($item['documents'])) echo '<p>Sem exigências ou anexos registrados.</p>';
    }

    private static function voucherHistory(object $row, int $index): void {
        $voucher = VoucherRepository::get((int) $row->id, $index);
        if ($voucher) {
            if (KitRelease::PHYSICAL_PICKUP && $voucher->state === 'released') {
                printf('<form method="post" action="%s" data-rak-confirm="Reenviar este voucher ao e-mail do titular?"><input type="hidden" name="action" value="rak_voucher_resend"><input type="hidden" name="request" value="%d"><input type="hidden" name="line" value="%d"><input type="hidden" name="operation" value="%s">', esc_url(admin_url('admin-post.php')), $row->id, $index, esc_attr(wp_generate_uuid4()));
                wp_nonce_field('rak_voucher_resend_' . $row->id . '_' . $index);
                echo '<label><input type="checkbox" name="confirmed" value="yes" required> Confirmo o reenvio ao titular.</label><button class="button">Reenviar voucher</button></form>';
            }
            printf('<h4>Voucher %d · %s</h4><p>%s</p>', $voucher->id, esc_html(Vouchers::STATES[$voucher->state]), esc_html($voucher->reason));
            if (!KitRelease::PHYSICAL_PICKUP && !empty(RequestOperations::read($row)['lines'][$index]['kitRelease'])) {
                printf('<p><a href="%s">Consultar a notificação no histórico de importações</a></p>',
                    esc_url(PickupStaff::url() . '#rak-release-history'));
            } else {
                printf('<p>Notificação: %s · %d tentativa(s) · %s</p>', esc_html($voucher->mail_state), $voucher->mail_attempts, esc_html($voucher->mail_result));
            }
            if (KitRelease::PHYSICAL_PICKUP && in_array($voucher->mail_state, ['failed', 'uncertain'], true)) {
                printf('<form method="post" action="%s"><input type="hidden" name="action" value="rak_voucher_retry"><input type="hidden" name="request" value="%d"><input type="hidden" name="line" value="%d">', esc_url(admin_url('admin-post.php')), $row->id, $index);
                wp_nonce_field('rak_voucher_retry_' . $row->id . '_' . $index);
                echo '<p>Confira primeiro no transporte se a mensagem foi entregue. Reenviar uma mensagem já aceita pode duplicar o e-mail.</p><button class="button">Conferi o transporte: tentar envio novamente</button></form>';
            }
            foreach (json_decode($voucher->audit, true) ?: [] as $event) printf('<p>%s UTC · %s · %s · %s → %s · %s · operação %s</p>', esc_html($event['at']), esc_html(PickupStaff::name($event)), esc_html($event['type'] ?? 'alteração'), esc_html(Vouchers::STATES[$event['from']] ?? $event['from']), esc_html(Vouchers::STATES[$event['to']] ?? $event['to']), esc_html($event['reason']), esc_html($event['operation']));
        }
    }

    private static function history(object $row, array $lines, array $state, $order): void {
        echo '<h3>Histórico</h3><h4>Pedido e pagamento</h4>';
        RequestFinance::form($row, $order);
        printf('<p>WooCommerce · %s · confirmação %s</p>', esc_html(wc_get_order_status_name($order->get_status())), esc_html($order->get_date_paid()?->date_i18n('d/m/Y H:i') ?? '—'));
        foreach (wc_get_order_notes(['order_id' => $order->get_id(), 'type' => 'internal']) as $note) {
            printf('<p>%s · %s · %s</p>', esc_html($note->date_created->date_i18n('d/m/Y H:i')), esc_html($note->added_by), esc_html(wp_strip_all_tags($note->content)));
        }
        if ((int) get_option('rak_schema_version') >= 6) {
            global $wpdb; $mailTable = Accounts::table('notifications');
            foreach ($wpdb->get_results($wpdb->prepare("SELECT actor,recipient,subject,status,attempts,updated_at,result FROM $mailTable WHERE request_id=%d ORDER BY id DESC", $row->id)) as $mail) printf('<p>Notificação: %s · %s · %s · %d tentativa(s) · %s UTC · operador %d · %s</p>', esc_html($mail->subject), esc_html($mail->recipient), esc_html($mail->status), $mail->attempts, esc_html($mail->updated_at), $mail->actor, esc_html($mail->result));
        }
        $byLine = [];
        foreach (array_reverse($state['audit']) as $change) $byLine[(int) $change['line']][] = $change;
        foreach ($lines as $index => $line) {
            printf('<section class="rak-doc"><h4>%s · %s</h4>', esc_html($line['participant']), esc_html($line['race']));
            self::voucherHistory($row, $index);
            self::lineHistory($row, $byLine[$index] ?? []);
            echo '</section>';
        }
    }

    private static function lineHistory(object $row, array $changes): void {
        foreach ($changes as $change) {
            $after = $change['after'];
            if (($change['type'] ?? '') === 'registration_cancelled') {
                printf('<p>%s UTC · %s · Inscrição cancelada · %s</p>', esc_html($change['at']),
                    esc_html(PickupStaff::name($change)), esc_html($change['reason']));
                continue;
            }
            if (($change['type'] ?? '') === 'request_edit') {
                $before = $change['before'];
                printf('<p>%s UTC · %s · Edição de %s · %s → %s%s</p>', esc_html($change['at']), esc_html(PickupStaff::name($change)),
                    esc_html($after['participant']), esc_html(RequestEdit::MODES[$before['modality']] ?? ''),
                    esc_html(RequestEdit::MODES[$after['modality']] ?? ''), $change['reason'] ? ' · ' . esc_html($change['reason']) : '');
                foreach ($before['references'] ?? [] as $token) {
                    printf('<p><a href="%s">Baixar documento anterior</a></p>', esc_url(self::documentUrl((int) $row->id, $token)));
                }
                continue;
            }
            $reasons = array_filter(array_column($after['reviews'] ?? [], 'reason'));
            printf('<p>%s UTC · %s · %s</p>', esc_html($change['at']), esc_html(PickupStaff::name($change)),
                esc_html(implode(' · ', array_filter([$after['bib'] ?? '', RequestOperations::DOCUMENTS[$after['documentStatus'] ?? ''] ?? '', RequestOperations::PICKUP[$after['pickupStatus'] ?? ''] ?? '', $after['documentReason'] ?? '', ...$reasons]))));
            if (!empty($after['replacement'])) {
                echo '<p>Substituição de documento registrada.</p>';
                $previous = $change['before']['reference'] ?? '';
                if ($previous) printf('<p><a href="%s">Baixar versão anterior</a></p>', esc_url(self::documentUrl((int) $row->id, $previous)));
            }
        }
    }

    public static function export(): void {
        self::authorize();
        check_admin_referer(self::NONCE);
        $format = self::text($_POST, 'format');
        if (!in_array($format, ['all', 'selected', 'files'], true)) wp_die('Formato inválido.', '', ['response' => 400]);
        $selected = [];
        foreach ((array) ($_POST['selected'] ?? []) as $value) {
            if (is_string($value) && preg_match('/^[1-9]\d*:\d+$/D', $value)) $selected[$value] = true;
        }
        if ($format !== 'all' && !$selected) wp_die('Selecione participantes.', '', ['response' => 400]);
        $filters = RequestQueue::filters($_POST);
        if (RequestQueue::period($filters) === null) wp_die('Período de inscrição inválido.', '', ['response' => 400]);
        $entries = RequestQueue::entries($filters, false, self::text($_POST, 'view') === 'awaiting');
        $duplicatesOnly = self::text($_POST, 'duplicate_bib') === '1';
        try {
            $bibs = $duplicatesOnly ? RequestOperations::bibAssignments($filters['race']) : [];
        } catch (\RuntimeException $failure) {
            wp_die(esc_html($failure->getMessage()), '', ['response' => 503]);
        }
        $matching = static function () use ($entries, $format, $selected, $duplicatesOnly, $bibs): \Generator {
            foreach ($entries as $entry) {
                $line = $entry['line'];
                if ($duplicatesOnly && count($bibs[$line['raceId']][RequestOperations::bibKey((string) ($line['bib'] ?? ''))] ?? []) < 2) continue;
                if ($format === 'all' || isset($selected[$entry['row']->id . ':' . $entry['index']])) yield $entry;
            }
        };
        RequestExport::send($matching(), $format === 'files', [
            'type' => $format, 'race' => absint($_POST['race'] ?? 0) ?: 'todas',
            'view' => self::text($_POST, 'view') === 'awaiting' ? 'aguardando' : 'confirmados',
            'selected' => $format === 'all' ? [] : array_keys($selected),
            'filters' => array_keys(array_filter($filters)),

        ]);
    }

    public static function download(): void {
        self::authorize();
        $id = absint($_GET['request'] ?? 0);
        $token = self::text($_GET, 'token');
        check_admin_referer('rak_document_' . $id . '_' . $token);
        $row = KitOrderRepository::get($id);
        $snapshot = $row ? json_decode($row->snapshot, true) : null;
        $lines = $row ? RequestOperations::lines($row, $snapshot ?: []) : [];
        $referenced = false;
        foreach ($lines as $line) {
            [, $item] = RequestQueue::item($snapshot, $line);
            if (in_array($token, $item['documents'] ?? [], true)) $referenced = true;
        }
        if ($row && !$referenced) {
            foreach (RequestOperations::read($row)['audit'] as $change) {
                if (($change['before']['reference'] ?? null) === $token || in_array($token, $change['before']['references'] ?? [], true)) $referenced = true;
            }
        }
        $file = $referenced ? PersonalDocuments::openForRequest((int) $row->owner_id, $token, true) : null;
        if ($file) {
            header('Content-Type: ' . $file['mime']);
            header('Content-Disposition: ' . (isset($_GET['inline']) ? 'inline' : 'attachment') . '; filename="documento.' . $file['extension'] . '"');
            header('X-Content-Type-Options: nosniff');
            header("Content-Security-Policy: sandbox; default-src 'none'");
            fpassthru($file['handle']);
            fclose($file['handle']);
            exit;
        }
        wp_die('Documento não encontrado.', '', ['response' => 404]);
    }

    private static function documentUrl(int $id, string $token): string {
        return wp_nonce_url(add_query_arg(['action' => 'rak_request_document', 'request' => $id, 'token' => $token],
            admin_url('admin-post.php')), 'rak_document_' . $id . '_' . $token);
    }
}
