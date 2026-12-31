<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer\Areas;

use App\Domain\Settings\Transfer\Area;
use App\Domain\Settings\Transfer\RowRefused;
use App\Domain\Settings\Transfer\Say;
use App\Domain\Translations\LanguageRefused;
use App\Domain\Translations\Languages;
use App\Domain\Translations\Readiness;
use App\Models\User;

/** Which languages the team and the customers have. */
final class LanguagesArea implements Area
{
    use Say;

    public function __construct(private readonly Languages $languages, private readonly Readiness $readiness) {}

    public function right(): string
    {
        return 'languages.manage';
    }

    public function items(array $content): array
    {
        return $content['languages'];
    }

    public function look(string $key, mixed $now, mixed $incoming, array $file): array
    {
        if (! isset($this->languages->all()[$key]) || ! is_array($incoming)) {
            return self::blocked('unknown');
        }
        if ($key === 'en') {
            return self::blocked('invalid', ['sentence' => (string) __('translations.languages.refusal.english')]);
        }
        $customers = ($incoming['customers'] ?? false) === true;
        if ($customers && ! $this->languages->all()[$key]['customers'] && ! $this->readiness->of($key)['ready']) {
            return self::warn('language_not_ready');
        }

        return ! $customers && $this->languages->all()[$key]['customers'] ? self::warn('language_away') : self::ready();
    }

    public function apply(string $key, mixed $value, array $facts, User $by): void
    {
        $value = is_array($value) ? $value : [];
        try {
            $this->languages->change($key, ($value['on'] ?? false) === true, ($value['customers'] ?? false) === true, $by->identifier());
        } catch (LanguageRefused $refused) {
            throw new RowRefused((string) __('translations.languages.refusal.'.$refused->reason, ['language' => $this->label($key)]), previous: $refused);
        }
    }

    public function group(string $key): string
    {
        return 'languages';
    }

    public function label(string $key): string
    {
        return trans()->has('ref.language.'.$key) ? (string) __('ref.language.'.$key) : $key;
    }

    public function say(string $key, mixed $value): string
    {
        $value = is_array($value) ? $value : [];

        return (string) __('transfer.language.'.(($value['customers'] ?? false) === true ? 'customers' : (($value['on'] ?? false) === true ? 'team' : 'off')));
    }
}
