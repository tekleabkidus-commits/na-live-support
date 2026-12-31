<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use App\Domain\Reports\Registry\Dimensions;
use InvalidArgumentException;

/** The filter bar's choices: dimension → the values any of which may match. An unknown dimension is refused, never ignored. */
final readonly class ReportFilters
{
    private const MAX_VALUES = 50;

    /** @param array<string, list<string>> $chosen */
    private function __construct(public array $chosen) {}

    public static function none(): self
    {
        return new self([]);
    }

    public static function from(mixed $input): self
    {
        $chosen = [];
        foreach (is_array($input) ? $input : [] as $dimension => $values) {
            $dimension = (string) $dimension;
            if (! Dimensions::known($dimension)) {
                throw new InvalidArgumentException(sprintf('there is no filter called "%s"', $dimension));
            }
            $list = [];
            foreach (is_array($values) ? $values : [$values] as $value) {
                if (is_scalar($value) && (string) $value !== '') {
                    $list[] = is_bool($value) ? ($value ? 'true' : 'false') : mb_substr((string) $value, 0, 200);
                }
            }
            $list = array_values(array_unique($list));
            if (count($list) > self::MAX_VALUES) {
                throw new InvalidArgumentException(sprintf('"%s" takes at most %d values', $dimension, self::MAX_VALUES));
            }
            if (isset(Dimensions::COLUMNS[$dimension]) && in_array($dimension, Dimensions::NAMED, true)) {
                foreach ($list as $value) {
                    if (preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $value) !== 1) {
                        throw new InvalidArgumentException(sprintf('"%s" takes identifiers', $dimension));
                    }
                }
            }
            if ($list !== []) {
                $chosen[$dimension] = $list;
            }
        }
        ksort($chosen);

        return new self($chosen);
    }

    /** @param list<string> $values */
    public function with(string $dimension, array $values): self
    {
        return self::from([$dimension => $values] + $this->chosen);
    }

    /** Both must hold: where the two name the same dimension, only the values they share remain (possibly none). */
    public function and(self $other): self
    {
        $chosen = $this->chosen;
        foreach ($other->chosen as $dimension => $values) {
            $both = isset($chosen[$dimension]) ? array_values(array_intersect($chosen[$dimension], $values)) : $values;
            $chosen[$dimension] = $both === [] ? ['—'] : $both; // nothing fits both: an empty result, never a wider one (EC-11)
        }
        ksort($chosen);

        return new self($chosen);
    }

    /** @return array<string, list<string>> */
    public function toArray(): array
    {
        return $this->chosen;
    }
}
