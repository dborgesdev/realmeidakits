<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class KitReleaseAdmin {
    private const ACTION = 'rak_kit_release';
    private const WORKER = 'rak_kit_release_batch';

    public static function boot(): void {
        add_action('admin_post_' . self::ACTION, [self::class, 'post']);
        add_action(self::WORKER, [self::class, 'process']);
        add_action(self::ACTION . '_expire', static function (int $user): void {
            $key = self::option($user);
            Accounts::locked($key, static function () use ($key): void {
                $draft = get_option($key, []);
                if (!empty($draft['expires']) && $draft['expires'] <= time()) { delete_option($key); $draft = []; }
                if (!empty($draft['expires']) && $draft['expires'] <= time()) delete_option($key);
            });
        });
    }

    private static function allowed(): bool {
        return current_user_can('manage_options') && current_user_can(RequestOperations::CAPABILITY) && current_user_can(Vouchers::CAPABILITY);
    }

    private static function option(int $user): string {
        return 'rak_kit_release_' . $user;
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
                    $labels = $header;
                    $expires = time() + DAY_IN_SECONDS;
                    wp_schedule_single_event($expires, self::ACTION . '_expire', [$user]);
                    $draft = ['id' => wp_generate_uuid4(), 'header' => $labels, 'columns' => array_keys($labels + $columns),
                        'expires' => $expires, 'map' => KitRelease::mapping($header), 'edits' => [], 'rows' => $rows];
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
                    $draft['map'] = $map;
                    $draft['edits'] = [];
                } elseif ($command === 'edit') {
                    $row = absint(self::text('row'));
                    if (!isset($draft['rows'][$row]) || !self::mapped($draft['map'])) return Identity::error('Linha indisponível.');
                    $edit = $draft['edits'][$row] ?? [];
                    foreach (['cpf', 'race', 'registration'] as $field) {
                        $value = self::text($field);
                        if ($value !== '') $edit[$field] = mb_substr(sanitize_text_field($value), 0, 256);
                    }
                    $draft['edits'][$row] = array_replace($edit, ['bib' => substr(self::text('bib'), 0, 32), 'choice' => self::text('choice'),
                        'replace' => self::text('confirm_replace') === 'yes' ? self::text('existing') : '']);
                } elseif ($command === 'confirm' && self::text('confirmed') === 'yes' && self::mapped($draft['map'])) {
                    $preview = KitRelease::preview($draft);
                    if (array_filter($preview, static fn($item) => (bool) $item['issues'])) return Identity::error('A conferência encontrou pendências. Revise a prévia atualizada.');
                    if (!hash_equals(self::signature($preview), self::text('signature'))) return Identity::error('A conferência mudou. Revise o resumo e confirme novamente.');
                    $draft = ['id' => $draft['id'], 'pending' => true, 'total' => count($preview), 'results' => [],
                        'items' => array_filter($preview, static fn($item) => empty($item['unchanged']))];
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

    private static function schedule(int $user): void {
        if (!wp_next_scheduled(self::WORKER, [$user])) wp_schedule_single_event(time() + 30, self::WORKER, [$user]);
    }

    public static function process(int $user): void {
        $original = get_current_user_id();
        wp_set_current_user($user);
        try {
            if (!self::allowed()) return;
            $key = self::option($user);
            if (empty(get_option($key, [])['pending'])) return;
            self::schedule($user);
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
                $summary = ['at' => current_time('mysql'), 'actor' => $user, 'total' => $batch['total'],
                    'unchanged' => $batch['total'] - count($batch['items']), 'results' => $batch['results'], 'mail' => $batch['mail'] ?? [],
                    'retry' => array_map(static fn($items) => array_column($items, 'index'), array_filter($groups,
                        static fn($request) => empty($batch['mail'][$request]), ARRAY_FILTER_USE_KEY))];
                if (add_option($historyKey, $summary, '', false) || get_option($historyKey)) delete_option($key);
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

    private static function form(string $command, string $batch = '', bool $upload = false): void {
        printf('<form method="post" action="%s"%s><input type="hidden" name="action" value="%s"><input type="hidden" name="command" value="%s"><input type="hidden" name="batch" value="%s">',
            esc_url(admin_url('admin-post.php')), $upload ? ' enctype="multipart/form-data"' : '', self::ACTION, esc_attr($command), esc_attr($batch));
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
            if (!$draft) {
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
        foreach (KitRelease::FIELDS as $field => $label) {
            printf('<p><label>%s <select name="%s"><option value="">Selecione</option>', esc_html($label), esc_attr($field));
            foreach ($draft['columns'] as $column) {
                printf('<option value="%s"%s>%s</option>', esc_attr($column), selected($column, $draft['map'][$field] ?? '', false),
                    esc_html($column . ' — ' . ($draft['header'][$column] ?? 'Sem cabeçalho')));
            }
            echo '</select></label></p>';
        }
        echo '<button class="button">Conferir com estas colunas</button></form></details>';
        if (!self::mapped($draft['map'])) { self::actions($draft); return; }
        $preview = KitRelease::preview($draft);
        $issues = array_filter($preview, static fn($item) => (bool) $item['issues']);
        $unchanged = array_filter($preview, static fn($item) => !$item['issues'] && !empty($item['unchanged']));
        echo '<dl class="rak-release-totals">';
        foreach (['Registros encontrados' => count($preview), 'Prontos para liberar' => count($preview) - count($issues) - count($unchanged),
            'Sem alterações' => count($unchanged), 'Pendências' => count($issues)] as $label => $count) {
            printf('<div><dt>%s</dt><dd>%d</dd></div>', esc_html($label), $count);
        }
        echo '</dl>';
        printf('<p>Corridas: %s</p>', esc_html(implode(', ', array_filter(array_unique(array_column($preview, 'race'))))));
        if ($issues) {
            echo '<h3>Pendências identificadas</h3>';
            $pages = (int) ceil(count($issues) / 25);
            $page = min($pages, max(1, absint($_GET['issue_page'] ?? 1)));
            echo '<div class="rak-release-issues" role="region" aria-label="Pendências identificadas" tabindex="0"><table class="widefat striped"><thead><tr>';
            foreach (['Linha', 'Participante', 'Corrida', 'Nº de peito', 'Motivo do conflito', 'Ação corretiva'] as $heading) {
                printf('<th scope="col">%s</th>', esc_html($heading));
            }
            echo '</tr></thead><tbody>';
            foreach (array_slice($issues, ($page - 1) * 25, 25) as $item) self::issue($draft, $item);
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
        self::actions($draft, self::signature($preview), (bool) $issues);
    }

    private static function actions(array $draft, string $signature = '', bool $blocked = false): void {
        echo '<div class="rak-release-actions">';
        if ($signature !== '') {
            self::form('confirm', $draft['id']);
            printf('<input type="hidden" name="signature" value="%s"><label><input type="checkbox" name="confirmed" value="yes" required %s> Confirmo a liberação dos kits conferidos.</label><button class="button button-primary" %s>Confirmar liberação</button></form>',
                esc_attr($signature), disabled($blocked, true, false), disabled($blocked, true, false));
        }
        self::form('cancel', $draft['id']);
        echo '<button class="button">Cancelar importação</button></form></div>';
    }

    private static function issue(array $draft, array $item): void {
        printf('<tr><th scope="row">%d</th><td>%s</td><td>%s</td><td>%s', $item['row'], esc_html($item['name'] ?? '—'),
            esc_html($item['race'] ?: '—'), esc_html($item['bib'] !== '' ? $item['bib'] : '—'));
        if ($item['existing'] !== '' && $item['existing'] !== $item['bib']) printf('<small>Registrado: %s</small>', esc_html($item['existing']));
        echo '</td><td>';
        foreach ($item['issues'] as $reason) printf('<div>%s</div>', esc_html($reason));
        if (!empty($item['bibConflicts'])) {
            printf('<small>Em conflito com: %s</small>', esc_html(implode(', ', array_unique($item['bibConflicts']))));
        }
        printf('</td><td><details><summary aria-label="%s">Corrigir</summary>', esc_attr('Corrigir linha ' . $item['row']));
        if (isset($item['request'])) {
            $url = add_query_arg(['post_type' => 'corrida', 'page' => 'rak-requests', 'previous' => '1', 'request' => $item['request']], admin_url('edit.php'));
            printf('<p><a target="_blank" rel="noopener" href="%s">Consultar inscrição na Central</a></p>', esc_url($url));
        }
        self::form('edit', $draft['id']);
        printf('<input type="hidden" name="row" value="%d"><input type="hidden" name="existing" value="%s"><p><label>Número de peito <input name="bib" inputmode="numeric" maxlength="32" value="%s"></label></p>',
            $item['row'], esc_attr($item['existing']), esc_attr($item['bib']));
        echo '<details><summary>Corrigir identificação da linha</summary>';
        foreach (['cpf' => 'CPF correto', 'race' => 'Nome exato da corrida', 'registration' => 'Matrícula ou inscrição correta'] as $field => $label) {
            printf('<p><label>%s <input name="%s" maxlength="256"></label></p>', esc_html($label), esc_attr($field));
        }
        echo '</details>';
        if ($item['existing'] !== '') echo '<p><label><input type="checkbox" name="confirm_replace" value="yes"> Confirmo a substituição do número registrado.</label></p>';
        if ($item['candidates']) {
            echo '<p><label>Inscrição <select name="choice"><option value="">Selecione</option>';
            foreach ($item['candidates'] as $value => $label) printf('<option value="%s">%s</option>', esc_attr($value), esc_html(implode(' · ', $label) . ' · ' . $value));
            echo '</select></label></p>';
        } else {
            printf('<input type="hidden" name="choice" value="%s">', esc_attr($draft['edits'][$item['row']]['choice'] ?? ''));
        }
        echo '<p><button class="button">Revalidar linha</button></p></form></details></td></tr>';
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
            printf('<details><summary>%s · %d registros · %d liberados · %d sem alterações · %d falhas</summary>',
                esc_html($entry['at']), $entry['total'], $success, $entry['unchanged'], count($entry['results']) - $success);
            printf('<p>Responsável: %s</p>', esc_html(get_userdata($entry['actor'])->display_name ?? ('Usuário ' . $entry['actor'])));
            foreach ($entry['results'] as $row => $result) {
                if ($result !== true) printf('<p>Linha %d — %s</p>', $row, esc_html($result));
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
