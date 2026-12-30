<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class KitWorkbook {
    private static function xml(\ZipArchive $zip, string $path, int $limit = 4000000): \DOMXPath {
        $info = $zip->statName($path);
        if (!$info || $info['size'] > $limit) throw new \RuntimeException('Parte ausente ou acima do limite no XLSX.');
        $value = $zip->getFromName($path);
        if (!$value || stripos($value, '<!DOCTYPE') !== false || str_contains($value, "\0")) {
            throw new \RuntimeException('Estrutura XML inválida no XLSX.');
        }
        $document = new \DOMDocument();
        if (!@$document->loadXML($value, LIBXML_NONET)) throw new \RuntimeException('XML inválido no XLSX.');
        return new \DOMXPath($document);
    }

    private static function strings(\DOMXPath $xml, \DOMNode $node): string {
        $value = '';
        foreach ($xml->query('./*[local-name()="t"] | ./*[local-name()="r"]/*[local-name()="t"]', $node) as $part) {
            $value .= $part->textContent;
        }
        return trim($value);
    }

    public static function read(string $path): array {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) throw new \RuntimeException('Não foi possível abrir o XLSX.');
        try {
            $workbook = self::xml($zip, 'xl/workbook.xml', 200000);
            $sheets = $workbook->query('//*[local-name()="sheet"]');
            if ($sheets->length !== 1) throw new \RuntimeException('Envie um XLSX com uma única aba de inscrições.');
            $id = $sheets->item(0)->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            $links = self::xml($zip, 'xl/_rels/workbook.xml.rels', 200000);
            $target = '';
            foreach ($links->query('//*[local-name()="Relationship"]') as $link) {
                if ($link->getAttribute('Id') === $id && !$link->getAttribute('TargetMode')) $target = $link->getAttribute('Target');
            }
            if (!preg_match('~^(?:/xl/)?worksheets/[a-zA-Z0-9_.-]+\.xml$~D', $target)) throw new \RuntimeException('Aba de inscrições inválida.');
            $sheet = self::xml($zip, str_starts_with($target, '/') ? substr($target, 1) : 'xl/' . $target);
            $shared = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $strings = self::xml($zip, 'xl/sharedStrings.xml');
                foreach ($strings->query('//*[local-name()="si"]') as $node) $shared[] = self::strings($strings, $node);
            }
            $formats = [];
            $styles = [];
            if ($zip->locateName('xl/styles.xml') !== false) {
                $style = self::xml($zip, 'xl/styles.xml');
                foreach ($style->query('//*[local-name()="numFmt"]') as $node) {
                    $formats[$node->getAttribute('numFmtId')] = $node->getAttribute('formatCode');
                }
                foreach ($style->query('//*[local-name()="cellXfs"]/*') as $node) $styles[] = $formats[$node->getAttribute('numFmtId')] ?? '';
            }
            $rows = [];
            foreach ($sheet->query('//*[local-name()="sheetData"]/*[local-name()="row"]/*[local-name()="c"]') as $cell) {
                if (!preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,6})$/D', $cell->getAttribute('r'), $location)) continue;
                $formula = $sheet->query('./*[local-name()="f"]', $cell)->length;
                $value = trim($sheet->query('./*[local-name()="v"]', $cell)->item(0)?->textContent ?? '');
                $type = $cell->getAttribute('t');
                if ($formula || in_array($type, ['e', 'b'], true)) $value = '#CÉLULA INVÁLIDA';
                elseif ($type === 's') $value = $shared[(int) $value] ?? '';
                elseif ($type === 'inlineStr') {
                    $inline = $sheet->query('./*[local-name()="is"]', $cell)->item(0);
                    $value = $inline ? self::strings($sheet, $inline) : '';
                } elseif (($type === '' || $type === 'n') && is_numeric($value)) {
                    $numeric = (float) $value;
                    if ($numeric >= 0 && $numeric < 1e15 && floor($numeric) === $numeric) {
                        $format = $styles[(int) $cell->getAttribute('s')] ?? '';
                        $width = preg_match('/^0{1,32}$/D', $format) ? strlen($format) : 1;
                        $value = str_pad(sprintf('%.0f', $numeric), $width, '0', STR_PAD_LEFT);
                    }
                }
                if ($value !== '') $rows[(int) $location[2]][$location[1]] = mb_substr($value, 0, 256);
                if (count($rows) > 1001) throw new \RuntimeException('O XLSX excede o limite de mil inscrições.');
            }
            ksort($rows, SORT_NUMERIC);
            if (count($rows) < 2) throw new \RuntimeException('O XLSX não contém inscrições.');
            return $rows;
        } finally {
            $zip->close();
        }
    }
}
