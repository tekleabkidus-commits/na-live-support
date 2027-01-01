<?php

declare(strict_types=1);

namespace App\Domain\Translations;

use RuntimeException;

/** Why a language stays as it is: a key of `translations.languages.refusal`. */
final class LanguageRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('the language cannot be changed: '.$reason);
    }
}
