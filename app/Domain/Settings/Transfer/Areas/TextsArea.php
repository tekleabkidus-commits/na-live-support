<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer\Areas;

use App\Domain\Settings\Transfer\Area;
use App\Domain\Settings\Transfer\RowRefused;
use App\Domain\Settings\Transfer\Say;
use App\Domain\Translations\Languages;
use App\Domain\Translations\ShippedTexts;
use App\Domain\Translations\TextOverrides;
use App\Domain\Translations\TextRules;
use App\Models\User;
use App\Support\Values\Scalar;

/** The company's own words for texts of the product. An item is "language:key". */
final class TextsArea implements Area
{
    use Say;

    public function __construct(private readonly TextOverrides $texts, private readonly ShippedTexts $shipped, private readonly TextRules $rules, private readonly Languages $languages) {}

    public function right(): string
    {
        return 'languages.manage';
    }

    public function items(array $content): array
    {
        $items = [];
        foreach ($content['texts'] as $language => $texts) {
            foreach ($texts as $key => $value) {
                $items[$language.':'.$key] = $value;
            }
        }

        return $items;
    }

    public function look(string $key, mixed $now, mixed $incoming, array $file): array
    {
        [$language, $text] = self::parts($key);
        $shipped = $this->shipped->in('en')[$text] ?? null;
        if ($shipped === null || ! isset($this->languages->all()[$language])) {
            return self::blocked('unknown');
        }
        $refusal = $this->rules->refusal($text, $shipped, Scalar::text($incoming));

        return $refusal === null ? self::ready() : self::blocked('invalid', ['sentence' => (string) __('translations.refusal.'.$refusal[0], $refusal[1])]);
    }

    public function apply(string $key, mixed $value, array $facts, User $by): void
    {
        [$language, $text] = self::parts($key);
        $result = $this->texts->put($text, $language, Scalar::text($value), $by->identifier());
        if (isset($result['refusal'])) {
            throw new RowRefused((string) __('translations.refusal.'.$result['refusal'][0], $result['refusal'][1]));
        }
    }

    public function group(string $key): string
    {
        return 'texts';
    }

    public function label(string $key): string
    {
        [$language, $text] = self::parts($key);

        return $text.' · '.(trans()->has('ref.language.'.$language) ? __('ref.language.'.$language) : $language);
    }

    public function say(string $key, mixed $value): string
    {
        [$language, $text] = self::parts($key);

        return self::short(Scalar::text($value ?? $this->shipped->in($language)[$text] ?? ''));
    }

    /** @return array{0: string, 1: string} */
    private static function parts(string $key): array
    {
        $parts = explode(':', $key, 2);

        return [$parts[0], $parts[1] ?? ''];
    }
}
