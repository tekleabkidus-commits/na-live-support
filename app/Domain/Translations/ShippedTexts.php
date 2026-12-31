<?php

declare(strict_types=1);

namespace App\Domain\Translations;

/**
 * The texts that ship with the platform (Doc 16 FR-06a, Doc 01 FR-09): lang/en is the list of
 * everything there is, every other language is measured against it. Read from the files, never
 * through the translator, so a company's own wording can never hide what was shipped.
 */
final class ShippedTexts
{
    /** The manager never edits itself: a bad wording there could take away the way back (B6-S14 N12). */
    public const OWN_NAMESPACE = 'translations';

    /** @var array<string, array<string, string>> per language, held for the life of the process: files change with a release only */
    private static array $texts = [];

    /** @return array<string, string> key => text */
    public function in(string $language): array
    {
        if (isset(self::$texts[$language])) {
            return self::$texts[$language];
        }
        $texts = [];
        if (preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', $language) === 1) {
            foreach (glob(lang_path($language.'/*.php')) ?: [] as $file) {
                $namespace = basename($file, '.php');
                if ($namespace !== self::OWN_NAMESPACE) {
                    /** @var array<array-key, mixed> $lines */
                    $lines = require $file;
                    self::flatten($lines, $namespace, $texts);
                }
            }
        }

        return self::$texts[$language] = $texts;
    }

    public function exists(string $key): bool
    {
        return isset($this->in('en')[$key]);
    }

    public function missingIn(string $language): int
    {
        return count(array_diff_key($this->in('en'), $this->in($language)));
    }

    /** @return list<string> */
    public function namespaces(): array
    {
        $names = [];
        foreach (array_keys($this->in('en')) as $key) {
            $names[strtok($key, '.')] = true;
        }
        ksort($names);

        return array_map(strval(...), array_keys($names));
    }

    /** What a customer can read. The rest is only seen by the team. */
    public static function forCustomers(string $key): bool
    {
        foreach (['widget.staff.', 'widget.designer.', 'widget.feature.'] as $staff) {
            if (str_starts_with($key, $staff)) {
                return false;
            }
        }
        foreach (['widget.', 'workflow.csat.', 'workflow.flow.', 'ai.rg.', 'ai.disclosure', 'emails.', 'telegram.bot.', 'telegram.seed.', 'sms.seed.'] as $customer) {
            if (str_starts_with($key, $customer)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $lines
     * @param  array<string, string>  $into
     */
    private static function flatten(array $lines, string $path, array &$into): void
    {
        foreach ($lines as $name => $line) {
            $key = $path.'.'.$name;
            if (is_array($line)) {
                self::flatten($line, $key, $into);
            } elseif (is_string($line) && $line !== '') {
                $into[$key] = $line;
            }
        }
    }
}
