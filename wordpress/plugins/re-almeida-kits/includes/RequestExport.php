<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class RequestExport {
    private const COLUMNS = [
        'Corrida' => 34, 'Data e hora do pedido' => 24, 'Matrícula / Inscrição / Pedido' => 33,
        'CPF' => 18, 'Nome completo' => 37, 'Data de nascimento' => 23, 'Camisa / Chip' => 18,
        'Quilometragem' => 19, 'Telefone de contato' => 23, 'Número de peito' => 20, 'Modalidade' => 18,
        'Documentação' => 27, 'Situação da retirada' => 24, 'Data e hora da retirada' => 27, 'Retirado por' => 36,
        'Local da retirada' => 36,
    ];

    public static function send(iterable $entries, bool $documents, array $scope = [], bool $pickupOnly = false): void {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
        $temporary = realpath(sys_get_temp_dir());
        $public = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
        $wordpress = realpath(ABSPATH);
        $normalize = static fn(string $path): string => strtolower(rtrim(str_replace('\\', '/', $path), '/') . '/');
        if (!$temporary || !$public || !$wordpress || str_starts_with($normalize($temporary), $normalize($public)) ||
            str_starts_with($normalize($temporary), $normalize($wordpress))) {
            wp_die('O PHP precisa de um diretório temporário fora da raiz pública para gerar a exportação.', '', ['response' => 503]);
        }
        $directory = $temporary . DIRECTORY_SEPARATOR . 'rak-export-' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700)) wp_die('Não foi possível preparar a exportação.');
        $files = [];
        $archive = $directory . '/export.zip';
        $error = null;
        try {
            $files = $documents ? self::documentFiles($directory, $entries, $files) : self::workbook($directory, $entries, $files, $pickupOnly);
            if (!$files) throw new \RuntimeException('Nenhum arquivo autorizado encontrado.');
            $zip = new \PclZip($archive);
            $entries = array_map(static fn($file) => is_array($file)
                ? [PCLZIP_ATT_FILE_NAME => $file['filename'], PCLZIP_ATT_FILE_NEW_FULL_NAME => $file['stored_filename']]
                : [PCLZIP_ATT_FILE_NAME => $file], $files);
            if (!$zip->create($entries, PCLZIP_OPT_REMOVE_PATH, $directory, PCLZIP_OPT_NO_COMPRESSION)) {
                throw new \RuntimeException('Não foi possível gerar o pacote.');
            }
            if ($scope && !PickupStaff::log($scope)) throw new \RuntimeException('Não foi possível registrar a exportação.');
            nocache_headers();
            header('Content-Type: ' . ($documents ? 'application/zip' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
            header('Content-Disposition: attachment; filename="retiradas.' . ($documents ? 'zip' : 'xlsx') . '"');
            header('X-Content-Type-Options: nosniff');
            readfile($archive);
        } catch (\RuntimeException $failure) {
            $error = $failure->getMessage();
        } finally {
            foreach ($files as $file) {
                $path = is_array($file) ? $file['filename'] : $file;
                if (is_file($path)) unlink($path);
            }
            if (is_file($archive)) unlink($archive);
            rmdir($directory);
        }
        if ($error) wp_die(esc_html($error), '', ['response' => 400]);
        exit;
    }

    private static function workbook(string $directory, iterable $entries, array &$files, bool $pickupOnly): array {
        $content = [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            'workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView/></bookViews><sheets><sheet name="Retiradas" sheetId="1" r:id="rId1"/></sheets></workbook>',
        ];
        $relationships = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
        $content['.rels'] = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $relationships . 'officeDocument" Target="xl/workbook.xml"/></Relationships>';
        $content['workbook.xml.rels'] = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $relationships . 'worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="' . $relationships . 'styles" Target="styles.xml"/></Relationships>';
        $content['styles.xml'] = <<<'XML'
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
    <fonts count="2">
        <font><sz val="11"/><name val="Calibri"/></font>
        <font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font>
    </fonts>
    <fills count="4">
        <fill><patternFill patternType="none"/></fill>
        <fill><patternFill patternType="gray125"/></fill>
        <fill><patternFill patternType="solid"><fgColor rgb="FF222222"/></patternFill></fill>
        <fill><patternFill patternType="solid"><fgColor rgb="FFF0F0F0"/></patternFill></fill>
    </fills>
    <borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>
    <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
    <cellXfs count="3">
        <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
        <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>
        <xf numFmtId="0" fontId="0" fillId="3" borderId="0" xfId="0" applyFill="1"/>
    </cellXfs>
    <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>
XML;
        $paths = ['[Content_Types].xml' => '[Content_Types].xml', '.rels' => '_rels/.rels',
            'workbook.xml' => 'xl/workbook.xml', 'workbook.xml.rels' => 'xl/_rels/workbook.xml.rels', 'styles.xml' => 'xl/styles.xml'];
        foreach ($content as $name => $xml) {
            $file = $directory . '/' . $name;
            $files[] = ['filename' => $file, 'stored_filename' => $paths[$name]];
            if (file_put_contents($file, $xml) === false) throw new \RuntimeException('Falha ao escrever a planilha.');
        }
        $sheet = $directory . '/sheet.xml';
        $files[] = ['filename' => $sheet, 'stored_filename' => 'xl/worksheets/sheet1.xml'];
        $handle = fopen($sheet, 'xb');
        if (!$handle) throw new \RuntimeException('Falha ao criar a planilha.');
        try {
            self::write($handle, '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
                . '<selection pane="bottomLeft" activeCell="A2" sqref="A2"/></sheetView></sheetViews><cols>');
            foreach (array_values(self::COLUMNS) as $index => $width) {
                $column = $index + 1;
                self::write($handle, sprintf('<col min="%d" max="%d" width="%d" customWidth="1"/>', $column, $column, $width));
            }
            self::write($handle, '</cols><sheetData>');
            self::row($handle, 1, array_keys(self::COLUMNS), 1);

            $rows = [];
            foreach ($entries as $entry) {
                if (!RequestQueue::paid($entry['order'])) continue;
                $line = $entry['line'];
                $rows[] = [
                    'sort' => [strtolower(remove_accents($line['race'], 'pt_BR')), (string) $line['raceId'],
                        strtolower(remove_accents($line['participant'], 'pt_BR'))],
                    'values' => self::values($entry, $pickupOnly),
                ];
            }
            usort($rows, static fn(array $left, array $right): int => $left['sort'] <=> $right['sort']);
            foreach ($rows as $index => $row) {
                self::row($handle, $index + 2, $row['values'], $index % 2 === 0 ? 2 : 0);
            }
            self::write($handle, '</sheetData><autoFilter ref="A1:P' . (count($rows) + 1) . '"/></worksheet>');
        } finally {
            fclose($handle);
        }
        return $files;
    }

    private static function values(array $entry, bool $pickupOnly): array {
        $line = $entry['line'];
        $item = $entry['item'];
        $person = $entry['person'] ?? [];
        $order = $entry['order'];
        $voucher = $entry['voucher'];
        $appai = $line['modality'] === 'appai';
        $identifier = RequestQueue::registration($line, $item + ['registration' => $entry['registration'] ?? $line['registration'] ?? '']);
        $created = $pickupOnly ? null : $order->get_date_created();
        $birth = $pickupOnly ? '' : Identity::birthDate($person['birthDate'] ?? '');
        return [
            $line['race'],
            $created ? wp_date('d/m/Y H:i', $created->getTimestamp()) : '',
            $pickupOnly ? '' : $identifier,
            $pickupOnly ? '' : ($entry['cpf'] ?: ($line['cpf'] ?? '')),
            $line['participant'],
            $birth !== '' ? implode('/', array_reverse(explode('-', $birth))) : '',
            self::shirtOrChip($entry),
            $pickupOnly ? '' : ($line['distance'] ?? $item['distance'] ?? ''),
            $pickupOnly ? '' : ($person['phone'] ?? ''),
            $line['bib'] ?? '',
            $appai ? 'Kit APPAI' : 'Kit Oficial',
            $pickupOnly ? '' : (RequestOperations::DOCUMENTS[$line['documentStatus']] ?? ''),
            RequestOperations::PICKUP[$line['pickupStatus']] ?? '',
            !empty($voucher->collected_at) ? get_date_from_gmt($voucher->collected_at, 'd/m/Y H:i:s') : '',
            PickupStaff::collectedBy($voucher),
            RequestQueue::pickupLocation($entry),
        ];
    }

    public static function shirtOrChip(array $entry): string {
        $line = $entry['line'];
        $item = $entry['item'];
        $size = $item['size'] ?? $line['size'] ?? '';
        $chip = $line['modality'] === 'appai' ? ($item['kit'] ?? '') === 'numero'
            : $size === '' && preg_match('/\bchip\b/i', $item['kitType'] ?? $line['kitType'] ?? '');
        return $chip ? 'CHIP' : $size;
    }

    private static function write($handle, string $value): void {
        if (fwrite($handle, $value) !== strlen($value)) throw new \RuntimeException('Falha ao escrever a planilha.');
    }

    private static function row($handle, int $number, array $values, int $style): void {
        $xml = '<row r="' . $number . '">';
        foreach ($values as $index => $value) {
            $text = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
            $cell = chr(ord('A') + $index) . $number;
            $xml .= '<c r="' . $cell . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . $text . '</t></is></c>';
        }
        self::write($handle, $xml . '</row>');
    }

    private static function documentFiles(string $directory, iterable $entries, array &$files): array {
        $total = 0;
        foreach ($entries as $entry) {
            foreach ($entry['item']['documents'] ?? [] as $token) {
                $document = PersonalDocuments::openForRequest((int) $entry['row']->owner_id, $token, true);
                if (!$document) continue;
                try {
                    $size = fstat($document['handle'])['size'] ?? 0;
                    if (count($files) >= 40 || $size < 1 || $total + $size > 40 * 1024 * 1024) {
                        throw new \RuntimeException('Selecione até 40 arquivos e 40 MiB por pacote.');
                    }
                    $total += $size;
                    $file = sprintf('%s/solicitacao-%d-participante-%d-documento-%d.%s', $directory, $entry['row']->id, $entry['index'] + 1, count($files) + 1, $document['extension']);
                    $handle = fopen($file, 'xb');
                    if (!$handle) throw new \RuntimeException('Falha ao preparar arquivo autorizado.');
                    $files[] = $file;
                    try {
                        if (stream_copy_to_stream($document['handle'], $handle) !== $size) throw new \RuntimeException('Falha ao copiar arquivo autorizado.');
                    } finally {
                        fclose($handle);
                    }
                } finally {
                    fclose($document['handle']);
                }
            }
        }
        return $files;
    }
}
