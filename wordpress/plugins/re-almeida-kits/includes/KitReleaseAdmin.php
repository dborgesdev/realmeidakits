<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class KitReleaseAdmin {
    private const ACTION = 'rak_kit_release';
    private const WORKER = 'rak_kit_release_batch';

    public static function boot(): void {
        add_action('admin_post_' . self::ACTION, [self::class, 'post']);
        add_action(self::WORKER, [self::class, 'process'], 10, 2);
        add_action(self::ACTION . '_expire', static function (int $user): void {
            $key = self::option($user);
            Accounts::locked($key, static function () use ($key): void {
                $draft = get_option($key, []);
                if (!empty($draft['expires']) && $draft['expires'] <= time()) delete_option($key);
            });
        });
    }

    public static function allowed(): bool {
        return current_user_can('manage_options') && current_user_can(RequestOperations::CAPABILITY) && current_user_can(Vouchers::CAPABILITY);
    }

    private static function option(int $user, bool $manual = false): string {
        return 'rak_kit_release_' . $user . ($manual ? '_manual' : '');
    }

    private static function text(string $key): string {
        return is_string($_POST[$key] ?? null) ? trim(wp_unslash($_POST[$key])) : '';
    }

    public static function post(): void {
        if (!self::allowed()) wp_die('Acesso restrito.', '', ['response' => 403]);
        check_admin_referer(self::ACTION);
        $user = get_current_user_id();
        $command = self::text('command');
        try {
            if ($command === 'retry-mail') {
                self::retryMail(self::text('batch'), absint(self::text('request')));
                wp_safe_redirect(PickupStaff::url() . '#rak-release-history');
                exit;
            }
            $result = Accounts::locked(self::option($user), static function () use ($user, $command) {
                $key = self::option($user);
                $draft = get_option($key, []);
                if (!empty($draft['pending'])) {
                    if ($command === 'continue') return true;
                    return Identity::error('Existe uma importação em processamento.');
                }
                if (!empty($draft['expires']) && $draft['expires'] <= time()) { delete_option($key); $draft = []; }
                if ($command === 'upload') {
                    if ($draft) return Identity::error('Cancele a preparação existente antes de enviar outro arquivo.');
                    $file = $_FILES['workbook'] ?? [];
                    if (!class_exists(\ZipArchive::class) || !class_exists(\DOMDocument::class)) return Identity::error('A hospedagem precisa disponibilizar ZIP e DOM.');
                    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) ||
                        $file['size'] > 5000000 || strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
                        return Identity::error('Selecione um arquivo XLSX de até 5 MB.');
                    }
                    $rows = KitWorkbook::read($file['tmp_name']);
                    $header = reset($rows);
                    unset($rows[array_key_first($rows)]);
                    $columns = [];
                    foreach ($rows as $cells) $columns += $cells;
                    $map = KitRelease::mapping($header);
                    if (!isset($map['name']) && !isset($header['E']) && isset($columns['E']) &&
                        ($map['race'] ?? '') === 'A' && ($map['cpf'] ?? '') === 'D' && ($map['bib'] ?? '') === 'I' &&
                        KitRelease::key($header['G'] ?? '') === 'km' && KitRelease::key($header['H'] ?? '') === 'contato') {
                        $map['name'] = 'E';
                    }
                    $expires = time() + DAY_IN_SECONDS;
                    wp_schedule_single_event($expires, self::ACTION . '_expire', [$user]);
                    $draft = ['id' => wp_generate_uuid4(), 'header' => $header, 'columns' => array_keys($header + $columns),
                        'expires' => $expires, 'map' => $map, 'edits' => [], 'rows' => $rows];
                } elseif (!$draft || self::text('batch') !== $draft['id']) {
                    return Identity::error('A preparação mudou. Recarregue a página.');
                } elseif ($command === 'cancel') {
                    delete_option($key);
                    return true;
                } elseif ($command === 'map') {
                    $map = [];
                    foreach (KitRelease::FIELDS as $field => $label) {
                        $column = self::text($field);
                        if ($column !== '' && in_array($column, $draft['columns'], true)) $map[$field] = $column;
                    }
                    if (!self::mapped($map) || count($map) !== count(array_unique($map))) return Identity::error('Selecione colunas distintas para corrida, CPF e número de peito.');
                    if (array_diff_key($map, ['name' => true]) != array_diff_key($draft['map'], ['name' => true])) {
                        $draft['edits'] = [];
                        unset($draft['ignored']);
                    }
                    $draft['map'] = $map;
                } elseif ($command === 'ignore' && self::text('confirmed') === 'yes' && self::mapped($draft['map'])) {
                    $selection = self::text('row') !== '' ? [self::text('row')] : ($_POST['external_rows'] ?? []);
                    if (!is_array($selection) || !$selection || count($selection) > 1000) return Identity::error('Selecione os registros externos.');
                    $preview = KitRelease::preview($draft);
                    foreach ($selection as $number) {
                        if (!is_string($number) || !ctype_digit($number) || empty($preview[(int) $number]['canIgnore'])) {
                            return Identity::error('A seleção mudou. Confira as inscrições não localizadas.');
                        }
                        $draft['ignored'][(int) $number] = true;
                    }
                } elseif ($command === 'undo-ignore') {
                    unset($draft['ignored'][absint(self::text('row'))]);
                } elseif ($command === 'edit') {
                    $row = absint(self::text('row'));
                    if (!isset($draft['rows'][$row]) || !self::mapped($draft['map']) || !empty($draft['ignored'][$row])) return Identity::error('Linha indisponível.');
                    $edit = $draft['edits'][$row] ?? [];
                    foreach (['cpf', 'registration', 'bib', 'choice'] as $field) {
                        if (isset($_POST[$field])) $edit[$field] = mb_substr(sanitize_text_field(self::text($field)), 0, $field === 'bib' ? 32 : 256);
                    }
                    if (self::text('race_id') !== '') {
                        $race = self::text('race_id');
                        if (!ctype_digit($race) || !in_array((int) $race, array_map('intval', wp_list_pluck(KitRelease::races(), 'ID')), true)) {
                            return Identity::error('Selecione uma corrida cadastrada.');
                        }
                        $edit['raceId'] = $race;
                    }
                    if (isset($_POST['existing'])) $edit['replace'] = self::text('confirm_replace') === 'yes' ? self::text('existing') : '';
                    $draft['edits'][$row] = $edit;
                } elseif ($command === 'confirm' && self::text('confirmed') === 'yes' && self::mapped($draft['map'])) {
                    $preview = KitRelease::preview($draft);
                    if (!hash_equals(self::signature($preview), self::text('signature'))) return Identity::error('A conferência mudou. Revise o resumo e confirme novamente.');
                    $items = array_filter($preview, static fn($item) => !$item['ignored'] && !$item['issues'] && empty($item['unchanged']));
                    $ignored = array_filter($preview, static fn($item) => $item['ignored']);
                    if (!$items && !$ignored) return Identity::error('A conferência não tem registros prontos para confirmar.');
                    $held = array_filter($preview, static fn($item) => (bool) $item['issues']);
                    $draft['rows'] = array_intersect_key($draft['rows'], $items + $held);
                    $draft['edits'] = array_intersect_key($draft['edits'], $draft['rows']);
                    unset($draft['ignored']);
                    $draft = ['id' => wp_generate_uuid4(), 'pending' => true, 'total' => count($preview), 'results' => [],
                        'items' => $items, 'held' => count($held), 'ignored' => array_keys($ignored), 'resume' => $draft];
                } else {
                    return Identity::error('Confirme a operação na tela de conferência.');
                }
                if (!update_option($key, $draft, false) && get_option($key) !== $draft) return Identity::error('Não foi possível salvar a preparação.', 503);
                return true;
            });
            if (is_wp_error($result)) throw new \RuntimeException($result->get_error_message());
            if (in_array($command, ['confirm', 'continue'], true)) {
                self::schedule($user);
                self::process($user);
            }
        } catch (\RuntimeException $exception) {
            set_transient(self::option($user) . '_notice', $exception->getMessage(), 120);
        }
        wp_safe_redirect(PickupStaff::url());
        exit;
    }

    private static function signature(array $preview): string {
        return hash('sha256', wp_json_encode($preview));
    }

    private static function mapped(array $map): bool {
        return isset($map['race'], $map['cpf'], $map['bib']);
    }

    public static function manual(object $row, int $index, array $snapshot, int $version, string $bib) {
        if (!self::allowed() || KitRelease::PHYSICAL_PICKUP) return Identity::error('Liberação restrita à administração.', 403);
        $user = get_current_user_id();
        $key = self::option($user, true);
        $batch = Accounts::locked($key, static function () use ($key, $row, $index, $snapshot, $version, $bib) {
            if (get_option($key)) return Identity::error('Já existe uma liberação individual em processamento.', 409);
            $item = KitRelease::manualItem($row, $index, $snapshot, $version, $bib);
            if (is_wp_error($item)) return $item;
            $id = wp_generate_uuid4();
            if (!add_option($key, ['id' => $id, 'pending' => true, 'manual' => true, 'total' => 1,
                'results' => [], 'items' => [$index => $item]], '', false)) return Identity::error('Não foi possível enfileirar a liberação.', 503);
            return $id;
        });
        if (is_wp_error($batch)) return $batch;
        self::schedule($user, true);
        self::process($user, true);
        $result = get_option(self::ACTION . '_history_' . $batch, [])['results'][$index] ?? null;
        return is_string($result) ? Identity::error($result) : $result;
    }

    private static function schedule(int $user, bool $manual = false): void {
        $args = $manual ? [$user, true] : [$user];
        if (!wp_next_scheduled(self::WORKER, $args)) wp_schedule_single_event(time() + 30, self::WORKER, $args);
    }

    public static function process(int $user, bool $manual = false): void {
        $original = get_current_user_id();
        wp_set_current_user($user);
        try {
            if (!self::allowed()) return;
            $key = self::option($user, $manual);
            if (empty(get_option($key, [])['pending'])) return;
            self::schedule($user, $manual);
            Accounts::locked($key, static function () use ($key, $user) {
                $batch = get_option($key, []);
                if (empty($batch['pending'])) return;
                $start = microtime(true);
                foreach ($batch['items'] as $number => $item) {
                    if (isset($batch['results'][$number])) continue;
                    try {
                        $result = KitRelease::apply($item, $batch['id']);
                    } catch (\RuntimeException $failure) {
                        $result = Identity::error($failure->getMessage(), 503);
                    }
                    if (is_wp_error($result) && in_array((int) ($result->get_error_data()['status'] ?? 0), [409, 503], true)) {
                        $batch['attempts'][$number] = ($batch['attempts'][$number] ?? 0) + 1;
                        if ($batch['attempts'][$number] < 5) { update_option($key, $batch, false); return; }
                    }
                    $batch['results'][$number] = is_wp_error($result) ? $result->get_error_message() : true;
                    if (!update_option($key, $batch, false)) return;
                    if (microtime(true) - $start > 4) return;
                }
                $groups = [];
                foreach ($batch['items'] as $number => $item) {
                    if (($batch['results'][$number] ?? null) === true && $item['notify']) $groups[$item['request']][] = $item;
                }
                foreach ($groups as $request => $items) {
                    if (isset($batch['mail'][$request])) continue;
                    $batch['mail'][$request] = self::enqueueMail($batch['id'], $request, array_column($items, 'index'));
                    if (!update_option($key, $batch, false)) return;
                    if (microtime(true) - $start > 4) return;
                }
                $historyKey = self::ACTION . '_history_' . $batch['id'];
                $summary = ['at' => current_time('mysql'), 'actor' => $user, 'total' => $batch['total'], 'manual' => !empty($batch['manual']),
                    'unchanged' => $batch['total'] - count($batch['items']) - ($batch['held'] ?? 0) - count($batch['ignored'] ?? []),
                    'ignored' => $batch['ignored'] ?? [], 'held' => $batch['held'] ?? 0, 'results' => $batch['results'], 'mail' => $batch['mail'] ?? [],
                    'retry' => array_map(static fn($items) => array_column($items, 'index'), array_filter($groups,
                        static fn($request) => empty($batch['mail'][$request]), ARRAY_FILTER_USE_KEY))];
                if (!add_option($historyKey, $summary, '', false) && !get_option($historyKey)) return;
                $resume = $batch['resume'] ?? [];
                $resume['rows'] = array_diff_key($resume['rows'] ?? [], array_filter($batch['results'], static fn($result) => $result === true));
                if (!$resume['rows']) { delete_option($key); return; }
                $resume['id'] = wp_generate_uuid4();
                $resume['edits'] = array_intersect_key($resume['edits'], $resume['rows']);
                $resume['expires'] = time() + DAY_IN_SECONDS;
                if (update_option($key, $resume, false)) {
                    wp_schedule_single_event($resume['expires'], self::ACTION . '_expire', [$user]);
                }
            });
        } finally {
            wp_set_current_user($original);
        }
    }

    private static function enqueueMail(string $batch, int $request, array $indices): int {
        $row = KitOrderRepository::get($request);
        $order = $row ? RequestQueue::order($row) : null;
        if (!$order) return 0;
        [$subject, $body] = self::message($row, $order, $indices, $batch);
        if ($body === '') return 0;
        return NotificationQueue::enqueue('kit-release:' . $batch . ':' . $request, $request, $order->get_billing_email(),
            $subject, $body, ['kitRelease' => $batch, 'lines' => $indices]);
    }

    private static function retryMail(string $batch, int $request): void {
        if (!wp_is_uuid($batch, 4)) throw new \RuntimeException('Histórico de importação inválido.');
        $key = self::ACTION . '_history_' . $batch;
        $result = Accounts::locked($key, static function () use ($key, $batch, $request) {
            $history = get_option($key, []);
            $indices = $history['retry'][$request] ?? [];
            if (!$indices || !empty($history['mail'][$request])) return Identity::error('A notificação não precisa ser enfileirada novamente.');
            $id = self::enqueueMail($batch, $request, $indices);
            if (!$id) return Identity::error('Confira o endereço do pedido e a situação dos vouchers antes de tentar novamente.');
            $history['mail'][$request] = $id;
            unset($history['retry'][$request]);
            update_option($key, $history, false);
            return true;
        });
        if (is_wp_error($result)) throw new \RuntimeException($result->get_error_message());
    }

    public static function message(object $row, $order, array $indices, string $batch): array {
        $request = (int) $row->id;
        $destination = PublicPages::url('/conta') . '?pedido=' . $request . '#pedido-' . $request;
        $body = '<p>Olá, ' . esc_html($order->get_billing_first_name()) . '.</p>';
        $body .= '<p>Seu kit já foi retirado pela nossa equipe e estará disponível no local e horário selecionados na sua solicitação.</p>';
        $races = $lines = [];
        $snapshot = json_decode($row->snapshot, true) ?: [];
        foreach ($indices as $index) {
            $line = RequestOperations::line($row, $snapshot, (int) $index);
            $voucher = VoucherRepository::get($request, (int) $index);
            if (!$line || ($line['kitNotice'] ?? '') !== $batch || ($voucher->state ?? '') !== 'released') continue;
            $races[$line['race']] = true;
            $lines[] = $index;
            [$date, $time, $place] = KitRelease::pickupDetails($line);
            $body .= '<p>Participante: ' . esc_html($line['participant']) . '<br>Número de peito: ' . esc_html($line['bib'])
                . '<br>Corrida: ' . esc_html($line['race'])
                . ($date ? '<br>Data: ' . esc_html($date) : '')
                . ($time ? '<br>Horário: ' . esc_html($time) : '')
                . '<br>Local: ' . esc_html($place) . '</p>';
        }
        if (!$lines) return ['', ''];
        $body .= TransactionalMail::button($destination, 'Consultar meus vouchers');
        $body .= '<p>Re Almeida Kits — Você corre. A gente facilita.</p>';
        return ['Seu kit está disponível para retirada — ' . mb_substr(implode(', ', array_keys($races)), 0, 192), $body];
    }

    private static function form(string $command, string $batch = '', bool $upload = false, string $id = ''): void {
        printf('<form method="post" action="%s"%s%s><input type="hidden" name="action" value="%s"><input type="hidden" name="command" value="%s"><input type="hidden" name="batch" value="%s">',
            esc_url(admin_url('admin-post.php')), $upload ? ' enctype="multipart/form-data"' : '', $id ? ' id="' . esc_attr($id) . '"' : '', self::ACTION, esc_attr($command), esc_attr($batch));
        wp_nonce_field(self::ACTION);
    }

    public static function render(): void {
        echo '<div class="wrap rak-pickup"><h1>Conferência de kits</h1>';
        if (self::allowed()) {
            $key = self::option(get_current_user_id());
            $notice = get_transient($key . '_notice');
            if ($notice) {
                delete_transient($key . '_notice');
                printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($notice));
            }
            $draft = get_option($key, []);
            if (!$draft || (!empty($draft['expires']) && $draft['expires'] <= time())) {
                echo '<p>Importe a planilha devolvida pela organização para registrar os números de peito e liberar os kits.</p>';
                echo '<div class="card"><h2>Importar planilha de conferência</h2>';
                self::form('upload', '', true);
                echo '<p><label>Planilha XLSX <input type="file" name="workbook" accept=".xlsx" required></label></p><button class="button button-primary">Conferir planilha</button></form></div>';
            } elseif (!empty($draft['pending'])) {
                printf('<h2>Processando importação</h2><p>%d de %d linhas processadas.</p>', count($draft['results']), count($draft['items']));
                self::form('continue', $draft['id']);
                echo '<button class="button">Continuar ou atualizar</button></form>';
            } else {
                try {
                    self::prepare($draft);
                } catch (\RuntimeException $failure) {
                    printf('<p role="alert">%s</p>', esc_html($failure->getMessage()));
                    self::actions($draft);
                }
            }
            self::history();
        }
        PickupList::render();
        echo '</div>';
    }

    private static function prepare(array $draft): void {
        echo '<h2>Resultado da conferência</h2><details' . (self::mapped($draft['map']) ? '' : ' open') . '><summary>Selecionar colunas</summary>';
        self::form('map', $draft['id']);
        $samples = [];
        foreach ($draft['rows'] as $cells) $samples += $cells;
        foreach (KitRelease::FIELDS as $field => $label) {
            printf('<p><label>%s <select name="%s"><option value="">Selecione</option>', esc_html($label), esc_attr($field));
            foreach ($draft['columns'] as $column) {
                printf('<option value="%s"%s>%s</option>', esc_attr($column), selected($column, $draft['map'][$field] ?? '', false),
                    esc_html($column . ' — ' . ($draft['header'][$column] ?? 'Sem cabeçalho') .
                        (!isset($draft['header'][$column]) && isset($samples[$column]) ? ' · Ex.: ' . mb_strimwidth($samples[$column], 0, 50, '…') : '')));
            }
            echo '</select></label></p>';
        }
        echo '<button class="button">Conferir com estas colunas</button></form></details>';
        if (!self::mapped($draft['map'])) { self::actions($draft); return; }
        $preview = KitRelease::preview($draft);
        $issues = array_filter($preview, static fn($item) => (bool) $item['issues']);
        $unchanged = array_filter($preview, static fn($item) => !$item['issues'] && !empty($item['unchanged']));
        $ignored = array_filter($preview, static fn($item) => $item['ignored']);
        $ready = count($preview) - count($issues) - count($unchanged) - count($ignored);
        echo '<dl class="rak-release-totals">';
        foreach (['Registros encontrados' => count($preview), 'Prontos para liberar' => $ready,
            'Sem alterações' => count($unchanged), 'Pendências' => count($issues)] as $label => $count) {
            printf('<div><dt>%s</dt><dd>%d</dd></div>', esc_html($label), $count);
        }
        echo '</dl>';
        printf('<p>Corridas: %s</p>', esc_html(implode(', ', array_filter(array_unique(array_column($preview, 'race'))))));
        if ($issues) {
            echo '<h3>Pendências identificadas</h3>';
            $pages = (int) ceil(count($issues) / 25);
            $page = min($pages, max(1, absint($_GET['issue_page'] ?? 1)));
            $visible = array_slice($issues, ($page - 1) * 25, 25);
            $bulk = (bool) array_filter($visible, static fn($item) => !empty($item['canIgnore']));
            if ($bulk) {
                echo '<div class="rak-release-actions">';
                self::form('ignore', $draft['id'], false, 'rak-release-bulk');
                echo '<label><input type="checkbox" name="confirmed" value="yes" required> Confirmo que os selecionados são registros externos.</label><button class="button">Ignorar selecionados</button></form></div>';
            }
            echo '<div class="rak-release-issues" role="region" aria-label="Pendências identificadas" tabindex="0"><table class="widefat striped"><thead><tr>';
            if ($bulk) echo '<th scope="col">Selecionar</th>';
            foreach (['Linha', 'Participante', 'Corrida', 'Nº de peito', 'Motivo do conflito', 'Ação corretiva'] as $heading) {
                printf('<th scope="col">%s</th>', esc_html($heading));
            }
            echo '</tr></thead><tbody>';
            $races = KitRelease::races();
            foreach ($visible as $item) self::issue($draft, $item, $races, $bulk);
            echo '</tbody></table></div>';
            if ($pages > 1) {
                echo '<nav class="rak-release-pagination" aria-label="Páginas de pendências">';
                for ($index = 1; $index <= $pages; $index++) {
                    printf('<a class="button" %s href="%s">%d</a> ', $page === $index ? 'aria-current="page"' : '',
                        esc_url(add_query_arg('issue_page', $index, PickupStaff::url())), $index);
                }
                echo '</nav>';
            }
        }
        if ($ignored) {
            echo '<details><summary>Registros externos ignorados</summary>';
            foreach ($ignored as $item) {
                self::form('undo-ignore', $draft['id']);
                printf('<p>Linha %d · %s · %s <button class="button button-small" name="row" value="%d">Desfazer</button></p></form>',
                    $item['row'], esc_html($item['importedName'] ?: '—'), esc_html($item['race'] ?: '—'), $item['row']);
            }
            echo '</details>';
        }
        self::actions($draft, self::signature($preview), $ready, count($issues), count($ignored), count($unchanged));
    }

    private static function actions(array $draft, string $signature = '', int $ready = 0, int $pending = 0, int $ignored = 0, int $unchanged = 0): void {
        echo '<div class="rak-release-actions">';
        if ($signature !== '') {
            self::form('confirm', $draft['id']);
            $blocked = $ready === 0 && $ignored === 0;
            printf('<input type="hidden" name="signature" value="%s"><label><input type="checkbox" name="confirmed" value="yes" required %s> Confirmo: %d para liberar, %d pendente(s), %d ignorado(s) e %d sem alterações.</label><button class="button button-primary" %s>%s</button></form>',
                esc_attr($signature), disabled($blocked, true, false), $ready, $pending, $ignored, $unchanged,
                disabled($blocked, true, false), ($ready || !$ignored) ? 'Confirmar liberação' : 'Confirmar registros ignorados');
        }
        self::form('cancel', $draft['id']);
        echo '<button class="button">Cancelar importação</button></form></div>';
    }

    private static function issue(array $draft, array $item, array $races, bool $bulk): void {
        $row = $item['row'];
        $editor = 'rak-release-edit-' . $row;
        $external = !empty($item['canIgnore']);
        echo '<tr>';
        if ($bulk) {
            echo '<td>';
            if ($external) printf('<input type="checkbox" form="rak-release-bulk" name="external_rows[]" value="%d" aria-label="%s">',
                $row, esc_attr('Selecionar registro externo da linha ' . $row));
            echo '</td>';
        }
        printf('<th scope="row">%d</th><td>%s</td><td>%s</td><td>%s</td><td>', $row, esc_html($item['importedName'] ?: ($item['name'] ?? '—')),
            esc_html($item['race'] ?: '—'), esc_html($item['bib'] !== '' ? $item['bib'] : '—'));
        foreach ($item['issues'] as $reason) printf('<div>%s</div>', esc_html($reason));
        if (!empty($item['bibConflicts'])) printf('<small>Em conflito com: %s</small>', esc_html(implode(', ', array_unique($item['bibConflicts']))));
        printf('</td><td><button type="button" class="button" data-rak-release-editor aria-expanded="false" aria-controls="%s" aria-label="%s">Corrigir</button></td></tr>',
            esc_attr($editor), esc_attr('Corrigir linha ' . $row));
        printf('<tr id="%s" class="rak-release-editor-row" hidden><td colspan="%d"><div class="rak-release-editor"><h4>Dados recebidos da planilha</h4><dl class="rak-release-fields">',
            esc_attr($editor), $bulk ? 7 : 6);
        foreach (['Participante' => 'importedName', 'CPF' => 'importedCpf', 'Corrida' => 'importedRace',
            'Matrícula ou inscrição' => 'importedRegistration', 'Número de peito' => 'importedBib'] as $label => $field) {
            printf('<div><dt>%s</dt><dd>%s</dd></div>', esc_html($label), esc_html($item[$field] !== '' ? $item[$field] : '—'));
        }
        echo '</dl>';
        $identity = !empty($item['fixIdentity']);
        $bib = !empty($item['fixBib']) || $external;
        $candidates = $item['candidates'];
        if ($identity || $bib) {
            echo '<h4>' . ($candidates ? 'Selecionar inscrição' : ($identity ? 'Corrigir identificação' : 'Corrigir número de peito')) . '</h4>';
            self::form('edit', $draft['id']);
            printf('<input type="hidden" name="row" value="%d"><div class="rak-release-fields">', $row);
            if ($candidates) {
                echo '<label class="rak-release-wide">Inscrição <select name="choice" required><option value="">Selecione</option>';
                foreach ($candidates as $value => $label) printf('<option value="%s">%s</option>', esc_attr($value), esc_html(implode(' · ', $label)));
                echo '</select></label>';
            } elseif ($identity) {
                printf('<label>CPF <input name="cpf" inputmode="numeric" maxlength="16" value="%s"></label>', esc_attr($item['cpfInput']));
                self::raceSelect($item, $races);
                printf('<label>Matrícula ou inscrição <input name="registration" maxlength="256" value="%s"></label>', esc_attr($item['registrationInput']));
            }
            if ($bib) {
                if (!empty($item['replaceBib'])) printf('<label>Número registrado <input value="%s" readonly></label><label>Número importado <input value="%s" readonly></label><input type="hidden" name="existing" value="%s">',
                    esc_attr($item['existing']), esc_attr($item['importedBib']), esc_attr($item['existing']));
                printf('<label>Número de peito <input name="bib" inputmode="numeric" maxlength="32" value="%s"></label>', esc_attr($item['bib']));
            }
            echo '</div>';
            if (!empty($item['replaceBib'])) {
                printf('<p><label><input type="checkbox" name="confirm_replace" value="yes"> Confirmo a substituição do número registrado. Número importado: %s.</label></p>',
                    esc_html($item['importedBib'] !== '' ? $item['importedBib'] : '—'));
            }
            echo '<div class="rak-release-editor-actions"><button class="button button-primary">Revalidar linha</button>';
            if ($external) printf('<button class="button" form="rak-release-ignore-%d">Ignorar registro externo</button>', $row);
            echo '</div></form>';
            if ($external) {
                self::form('ignore', $draft['id'], false, 'rak-release-ignore-' . $row);
                printf('<input type="hidden" name="row" value="%d"><input type="hidden" name="confirmed" value="yes"></form>', $row);
            }
        }
        if (isset($item['request']) && ((!$identity && !$bib) || !empty($item['eligibilityIssue']))) {
            $url = add_query_arg(['post_type' => 'corrida', 'page' => 'rak-requests', 'previous' => '1', 'request' => $item['request']], admin_url('edit.php'));
            printf('<p><a target="_blank" rel="noopener" href="%s">Consultar inscrição na Central</a></p>', esc_url($url));
        }
        echo '</div></td></tr>';
    }

    private static function raceSelect(array $item, array $races): void {
        $selection = $item['raceSelection'];
        if ($selection === '') {
            $matches = array_filter($races, static fn($race) => KitRelease::key($race->post_title) === KitRelease::key($item['race']));
            if (count($matches) === 1) $selection = (string) reset($matches)->ID;
        }
        echo '<label>Corrida <select name="race_id"><option value="">Selecione uma corrida</option>';
        foreach ($races as $race) printf('<option value="%d"%s>%s</option>', $race->ID, selected($selection, (string) $race->ID, false),
            esc_html($race->post_title . ' (#' . $race->ID . ')'));
        echo '</select></label>';
    }

    private static function history(): void {
        global $wpdb;
        $page = min(10000, max(1, absint($_GET['history_page'] ?? 1)));
        $prefix = $wpdb->esc_like(self::ACTION . '_history_') . '%';
        $keys = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 21 OFFSET %d",
            $prefix, ($page - 1) * 20));
        if (!$keys && $page === 1) return;
        echo '<section id="rak-release-history"><h2>Histórico das importações</h2>';
        $table = Accounts::table('notifications');
        foreach (array_slice($keys, 0, 20) as $key) {
            $entry = get_option($key, []);
            if (!$entry) continue;
            $success = count(array_filter($entry['results'], static fn($result) => $result === true));
            printf('<details><summary>%s%s · %d registros · %d liberados · %d sem alterações · %d pendentes · %d ignorados · %d falhas</summary>',
                !empty($entry['manual']) ? 'Liberação manual · ' : '', esc_html($entry['at']), $entry['total'], $success, $entry['unchanged'], $entry['held'] ?? 0, count($entry['ignored'] ?? []), count($entry['results']) - $success);
            if (!empty($entry['ignored'])) printf('<p>Linhas ignoradas: %s</p>', esc_html(implode(', ', $entry['ignored'])));
            printf('<p>Responsável: %s</p>', esc_html(get_userdata($entry['actor'])->display_name ?? ('Usuário ' . $entry['actor'])));
            foreach ($entry['results'] as $row => $result) {
                if ($result !== true) printf('<p>%s — %s</p>', !empty($entry['manual']) ? 'Inscrição' : 'Linha ' . (int) $row, esc_html($result));
            }
            foreach ($entry['mail'] as $request => $id) {
                $mail = $id ? $wpdb->get_row($wpdb->prepare("SELECT status,result FROM $table WHERE id=%d", $id)) : null;
                $status = ['pending' => 'Pendente', 'sending' => 'Enviando', 'sent' => 'Aceita pelo transporte', 'failed' => 'Falhou',
                    'uncertain' => 'Resultado incerto', 'suppressed' => 'Suprimida'][$mail->status ?? ''] ?? 'Indisponível';
                printf('<p>Solicitação %d — %s</p>', $request, esc_html($status));
                if (!$id && !empty($entry['retry'][$request])) {
                    self::form('retry-mail', substr($key, strlen(self::ACTION . '_history_')));
                    printf('<input type="hidden" name="request" value="%d"><button class="button">Tentar enfileirar</button></form>', $request);
                }
            }
            echo '</details>';
        }
        if ($page > 1) printf('<a class="button" href="%s">Anterior</a> ', esc_url(add_query_arg('history_page', $page - 1, PickupStaff::url()) . '#rak-release-history'));
        if (count($keys) > 20) printf('<a class="button" href="%s">Próxima</a>', esc_url(add_query_arg('history_page', $page + 1, PickupStaff::url()) . '#rak-release-history'));
        echo '</section>';
    }
}
