<?php
namespace ReAlmeida\Kits;
defined('ABSPATH') || exit;

final class AdditionalPickup {
    public const LIMIT = 500;

    public static function clean(array $input, bool $requireAnswer = false, bool $requireDetails = false) {
        $answer = $input['additionalPickup'] ?? '';
        if (!in_array($answer, ['', 'yes', 'no'], true) || ($requireAnswer && $answer === '')) {
            return Identity::error('Informe se há itens adicionais para retirada.');
        }
        $details = $answer === 'yes' ? ($input['additionalPickupDetails'] ?? '') : '';
        if (!is_string($details) || mb_strlen($details) > self::LIMIT) {
            return Identity::error('Descreva os itens adicionais em até 500 caracteres.');
        }
        $details = trim(sanitize_textarea_field($details));
        if ($requireDetails && $answer === 'yes' && $details === '') {
            return Identity::error('Descreva os itens adicionais para retirada.');
        }
        return ['additionalPickup' => $answer, 'additionalPickupDetails' => $details];
    }

    public static function label(array $item): ?string {
        if (($item['modality'] ?? '') !== 'oficial') return null;
        return match ($item['additionalPickup'] ?? '') {
            'yes' => 'Sim — ' . ($item['additionalPickupDetails'] ?? ''),
            'no' => 'Não',
            default => 'Não informado',
        };
    }
}
