<?php

declare(strict_types=1);

use App\Models\Tenant;
use Faker\Generator;

it('two test companies never get the same short name, also when a test before pinned the random numbers', function (): void {
    $name = static function (): string {
        app()->forgetInstance(Generator::class); // as between two tests: Faker's own memory of used names is gone
        mt_srand(62);

        return (string) Tenant::factory()->make()->slug;
    };

    try {
        $names = [$name(), $name()];
    } finally {
        mt_srand();
    }

    expect($names[0])->not->toBe($names[1])
        ->and($names[0])->toMatch('/^fixture-[a-z0-9]{16}$/') // recognisable as test data (CLAUDE.md §8)
        ->and($names[1])->toMatch('/^fixture-[a-z0-9]{16}$/');
});
