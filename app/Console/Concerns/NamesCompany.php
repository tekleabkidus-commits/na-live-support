<?php

declare(strict_types=1);

namespace App\Console\Concerns;

use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the platform owner's commands about one company share (Doc 01 §8 as a console): the
 * company is found by its short id or its id, every change needs a reason, and a change that
 * hurts needs the company's name typed.
 */
trait NamesCompany
{
    /**
     * A company cannot see another one (RLS), so this read goes through the platform
     * console's own door, which logs it (Doc 01 SEC-02).
     *
     * @return object{id: string, name: string, slug: string}|null
     */
    private function company(): ?object
    {
        $asked = trim((string) $this->argument('company'));

        /** @var object{id: string, name: string, slug: string}|null $row */
        $row = $asked === '' ? null : PlatformConnection::run(
            PlatformActor::PlatformConsole,
            $this->getName().' company lookup',
            static fn (): ?object => DB::connection(PlatformConnection::NAME)->table('tenants')
                ->where(Str::isUuid($asked) ? 'id' : 'slug', $asked)->first(['id', 'name', 'slug']),
        );

        if ($row === null) {
            $this->error($this->copy('unknown_company', ['company' => $asked]));
        }

        return $row;
    }

    private function reason(): ?string
    {
        $reason = $this->textOption('reason', 'ask_reason');

        if ($reason === '') {
            $this->error($this->copy('reason_missing'));
        }

        return $reason === '' ? null : mb_substr($reason, 0, 500);
    }

    /** Who is at the keyboard, for the audit trail: a console has no signed-in person. */
    private function operator(): string
    {
        $by = $this->textOption('by');

        return $by === '' ? 'platform console' : mb_substr($by, 0, 200);
    }

    private function nameConfirmed(string $name): bool
    {
        if (hash_equals($name, $this->textOption('confirm-name', 'ask_name', ['name' => $name]))) {
            return true;
        }

        $this->error($this->copy('name_differs', ['name' => $name]));

        return false;
    }

    /** @param  array<string, string>  $replace */
    private function textOption(string $option, ?string $ask = null, array $replace = []): string
    {
        $value = $this->option($option);

        if (! is_string($value) && $ask !== null && $this->input->isInteractive()) {
            $value = $this->ask($this->copy($ask, $replace));
        }

        return is_string($value) ? trim($value) : '';
    }

    /** @param  array<string, string>  $replace */
    private function copy(string $key, array $replace = []): string
    {
        return (string) __('foundation.command.'.$key, $replace);
    }
}
