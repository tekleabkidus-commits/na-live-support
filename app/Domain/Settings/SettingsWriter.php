<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Settings\Transfer\ConfigFile;
use App\Models\User;
use App\Support\Settings\Exceptions\SettingNotEditable;
use App\Support\Settings\Exceptions\SettingWriteConflict;
use App\Support\Settings\SettingsRegistry;
use App\Support\Settings\SettingsRepository;
use App\Support\Settings\SettingType;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The settings page's way to Doc 01's engine (Doc 16 FR-10). It adds two things and changes
 * none of the engine's rules: a value from a form becomes a value of the registered type, and
 * a high-risk key waits for a second person when four eyes is on (SEC-01).
 *
 * Several keys are saved one by one. If one is refused, the others stand, and the answer says
 * which is which (B6-S11 J18).
 *
 * @phpstan-type Outcome array{key: string, state: 'saved'|'waiting'|'same'|'refused'|'conflict', message: ?string, value?: mixed}
 */
final class SettingsWriter
{
    public function __construct(
        private readonly SettingsCatalog $catalog,
        private readonly SettingsRegistry $registry,
        private readonly SettingsRepository $settings,
        private readonly PendingChanges $pending,
        private readonly SettingValue $words,
    ) {}

    /** @return Outcome for a list to which a second person, where one is needed, has agreed already (Doc 16 FR-13) */
    public function saveNow(string $key, mixed $value, User $by): array
    {
        return $this->put($key, $value, null, $by, false);
    }

    /** @return Outcome */
    public function save(string $key, mixed $value, ?int $version, User $by): array
    {
        return $this->put($key, $value, $version, $by, $this->pending->needed());
    }

    /** @return Outcome */
    private function put(string $key, mixed $value, ?int $version, User $by, bool $twoPeople): array
    {
        if (! $this->registry->has($key)) {
            return ['key' => $key, 'state' => 'refused', 'message' => (string) __('foundation.error.unregistered_setting')];
        }
        $row = $this->catalog->find($key);
        $value = $this->typed($key, $value);
        if ($row['type'] !== SettingType::EncryptedString->value && $this->settings->get($key) === $value) {
            return ['key' => $key, 'state' => 'same', 'message' => null];
        }

        try {
            if ($row['high_risk'] && $twoPeople && $row['type'] !== SettingType::EncryptedString->value) {
                $this->registry->validate($key, $value);
                if (! $row['editable']) {
                    throw SettingNotEditable::forKey($key, $this->registry->definition($key)['owning_doc']);
                }
                $this->pending->ask('setting.change', ['key' => $key, 'value' => $value, 'was' => $this->settings->get($key)], [
                    'key' => (string) __("setting.{$key}.label"), 'old' => $this->words->say($row, $this->settings->get($key)), 'new' => $this->words->say($row, $value),
                ], $by);

                return ['key' => $key, 'state' => 'waiting', 'message' => (string) __('settings.screen.waiting_approval')];
            }
            $this->settings->set($key, $value, actorId: $by->identifier(), expectedVersion: $version);
        } catch (ValidationException) {
            return ['key' => $key, 'state' => 'refused', 'message' => $this->words->refusal($row, $value)];
        } catch (SettingWriteConflict) {
            $theirs = $this->settings->get($key);

            return ['key' => $key, 'state' => 'conflict', 'message' => (string) __('settings.screen.conflict', ['value' => $this->words->say($row, $theirs)]), 'value' => $theirs];
        } catch (SettingNotEditable) {
            return ['key' => $key, 'state' => 'refused', 'message' => (string) __('settings.screen.held')];
        } catch (ChangeRefused $refused) {
            return ['key' => $key, 'state' => 'refused', 'message' => $refused->sentence()];
        } catch (RuntimeException $e) {
            // A write guard of the owning module (Doc 03 EC-08: four eyes needs two people) says why in its own words.
            return ['key' => $key, 'state' => 'refused', 'message' => $key === 'rbac.four_eyes' ? (string) __('settings.pending.no_second') : $e->getMessage()];
        }

        return ['key' => $key, 'state' => 'saved', 'message' => null];
    }

    /** @return Outcome back to the registered default; a high-risk key waits for a second person here too */
    public function reset(string $key, User $by): array
    {
        $row = $this->catalog->find($key);
        if (! $row['editable']) {
            return ['key' => $key, 'state' => 'refused', 'message' => (string) __('settings.screen.held')];
        }
        if ($row['high_risk'] && $this->pending->needed() && $row['type'] !== SettingType::EncryptedString->value) {
            return $this->save($key, $this->registry->default($key), null, $by);
        }
        if ($this->settings->version($key) === null) {
            return ['key' => $key, 'state' => 'same', 'message' => null];
        }
        try {
            $this->settings->reset($key, actorId: $by->identifier());
        } catch (RuntimeException $e) {
            return ['key' => $key, 'state' => 'refused', 'message' => $e->getMessage()];
        }

        return ['key' => $key, 'state' => 'saved', 'message' => null];
    }

    /**
     * Four eyes agreed: made in the name of the person who asked.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function applyApproved(array $payload, User $by): array
    {
        $key = is_string($payload['key'] ?? null) ? $payload['key'] : '';
        // The version first: whoever writes between these lines is noticed by the write itself.
        $version = $this->settings->version($key);
        $now = $this->settings->get($key);
        $moved = fn (mixed $value): ChangeRefused => new ChangeRefused('moved', $this->words->say($this->catalog->find($key), $value));
        if (! ConfigFile::same($now, $payload['was'] ?? null)) {
            throw $moved($now);
        }
        try {
            $this->settings->set($key, $payload['value'] ?? null, actorId: $by->identifier(), expectedVersion: $version);
        } catch (SettingWriteConflict) {
            throw $moved($this->settings->get($key));
        }

        return ['key' => $key];
    }

    /** A form sends text; the engine wants the registered type. What does not fit stays as it is and is refused by the rule. */
    public function typed(string $key, mixed $value): mixed
    {
        return match ($this->registry->type($key)) {
            SettingType::Int => is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1 ? (int) trim($value) : $value,
            SettingType::Bool => match ($value) {
                'true', '1', 1 => true, 'false', '0', 0 => false, default => $value
            },
            SettingType::String, SettingType::EncryptedString => $value === null ? '' : (is_scalar($value) ? trim((string) $value) : $value),
            SettingType::Json => $value,
        };
    }
}
