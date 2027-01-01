<?php

declare(strict_types=1);

namespace App\Domain\Audit\Masking;

use App\Domain\Sms\Support\PhoneMask;
use Illuminate\Support\Str;

/**
 * What an audit payload may hold (Doc 17 FR-04, EC-06; Doc 05 FR-30 by the same rule).
 *
 *  - A phone number or e-mail address anywhere in it is masked, in the platform's drawn form,
 *    except in the fields the matrix names as identity values.
 *  - Message text never enters: a field with one of the names in TEXT_FIELDS becomes a note of
 *    its length. The conversation is its own record.
 *  - A payload larger than MAX_BYTES becomes a summary. Its entries are found by the trace.
 *
 * The same class masks an identity value again when it is SHOWN for an erased customer (BR-07).
 */
final class PayloadMasker
{
    public const MAX_BYTES = 32_768;

    public const MASK = '•••';

    private const TEXT_FIELDS = ['body', 'message_body', 'message_text', 'rendered_body', 'transcript', 'excerpt', 'note_body'];

    private const EMAIL = '/([A-Za-z0-9])[A-Za-z0-9._%+-]*@([A-Za-z0-9])[A-Za-z0-9.-]*(\.[A-Za-z]{2,})/';

    /** As in ScrubSecrets: international, then the local Ethiopian form; and the country code without its plus. */
    private const PHONES = ['/\+\d{1,3}(?:[\s-]?\d){6,12}(?!\d)/', '/(?<!\d)0[79](?:[\s-]?\d){8}(?!\d)/', '/(?<![\w-])251[79]\d{8}(?![\w-])/'];

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $identityFields
     * @return array<string, mixed>
     */
    public static function payload(array $payload, array $identityFields = []): array
    {
        /** @var array<string, mixed> $masked */
        $masked = self::walk($payload, $identityFields);

        $bytes = strlen((string) json_encode($masked, JSON_PARTIAL_OUTPUT_ON_ERROR));

        return $bytes <= self::MAX_BYTES ? $masked : self::summary($masked, $bytes);
    }

    public static function text(string $value): string
    {
        // About one random id in 1,600 has ten digits in a row that read as a phone number.
        if ($value === '' || Str::isUuid($value)) {
            return $value;
        }
        $value = preg_replace(self::EMAIL, '$1•••@$2•••$3', $value) ?? self::MASK;

        return preg_replace_callback(self::PHONES, static fn (array $m): string => self::phone($m[0]), $value) ?? self::MASK;
    }

    /** An identity value of a person whose data was erased. */
    public static function identity(string $value): string
    {
        $masked = self::text($value);

        return $masked !== $value ? $masked : Str::substr($value, 0, 1).self::MASK;
    }

    private static function phone(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';

        return PhoneMask::display(str_starts_with($digits, '0') ? '251'.substr($digits, 1) : $digits);
    }

    /** @param list<string> $identityFields */
    private static function walk(mixed $value, array $identityFields, string|int|null $field = null): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = self::walk($item, $identityFields, $key);
            }

            return $out;
        }
        if (! is_string($value)) {
            return $value;
        }
        if (is_string($field) && in_array($field, self::TEXT_FIELDS, true)) {
            return sprintf('[%d characters]', Str::length($value));
        }

        return is_string($field) && in_array($field, $identityFields, true) ? $value : self::text($value);
    }

    /**
     * EC-06: ids and counts stay, large parts become their size.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function summary(array $payload, int $bytes): array
    {
        $summary = ['summarized' => true, 'original_bytes' => $bytes];
        foreach ($payload as $key => $value) {
            $size = strlen((string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR));
            $summary[$key] = match (true) {
                $size <= 512 => $value,
                is_array($value) => ['items' => count($value), 'fields' => array_slice(array_keys($value), 0, 50)],
                default => is_string($value) ? Str::limit($value, 200) : null,
            };
        }

        return $summary;
    }
}
