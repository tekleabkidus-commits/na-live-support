<?php

declare(strict_types=1);

namespace App\Domain\Ai\Media;

use App\Domain\Ai\Prompt\InstructionStripper;

/**
 * What a model says a receipt shows, as the five fields of Doc 09 FR-05. The picture is the customer's content, so
 * nothing that does not LOOK like such a field gets through: a sentence, an instruction or a made-up key is dropped.
 */
final class ReceiptFields
{
    /** Below this the reading is passed on as unclear. */
    public const CLEAR_FROM = 0.6;

    public const NAMES = ['amount', 'currency', 'reference', 'timestamp', 'method'];

    private const SHAPES = [
        'amount' => '/^\d{1,3}(?:[, ]?\d{3})*(?:\.\d{1,2})?$/',
        'currency' => '/^(?:[A-Z]{3}|ብር|Birr)$/u',
        'reference' => '/^(?=.*\d)[A-Za-z0-9][A-Za-z0-9\-\/._]{2,39}$/',
        'timestamp' => '/^(?=.*\d)[0-9A-Za-z:.,\/\-+ ]{4,32}$/',
        'method' => '/^[\p{L}\p{M}0-9 .&\-]{2,30}$/u',
    ];

    /**
     * @param  array<array-key, mixed>  $decoded
     * @return array<string, array{value: string, confidence: float}>
     */
    public static function from(array $decoded): array
    {
        $fields = [];
        foreach (self::SHAPES as $name => $shape) {
            $field = is_array($decoded[$name] ?? null) ? $decoded[$name] : [];
            $value = $field['value'] ?? null;
            $value = is_int($value) || is_float($value) ? (string) $value : (is_string($value) ? trim($value) : '');
            if (preg_match($shape, $value) !== 1 || (new InstructionStripper)->strip($value)['stripped'] > 0) {
                continue;
            }
            $confidence = $field['confidence'] ?? null;
            $fields[$name] = ['value' => $value, 'confidence' => is_numeric($confidence) ? max(0.0, min(1.0, (float) $confidence)) : 0.0];
        }

        return $fields;
    }
}
