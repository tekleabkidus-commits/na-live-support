<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer;

use App\Domain\Branding\Assets\BrandAssets;
use App\Domain\Branding\ThemePayload;
use App\Domain\Branding\ThemeStore;
use App\Domain\Modules\ModuleCatalog;
use App\Domain\Settings\CompanyName;
use App\Domain\Settings\SettingsCatalog;
use App\Domain\Translations\Languages;
use App\Support\Flags\FeatureRegistry;
use App\Support\Settings\SettingsRegistry;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;

/**
 * The configuration of this company as it is now, in the shape of a file (Doc 16 FR-13). An import
 * is compared with the same thing, so what counts as configuration is decided here and nowhere else.
 *
 * Left out on purpose: secrets (ConfigFile refuses them), what a person chose for themselves, limits
 * that only the platform sets, and the stops: a stop is something that happens on a bad day, and a
 * file from that day must not bring it back.
 *
 * Something of this company that a setting points at, a calendar or an SMS connection, goes by its
 * name: its number means nothing anywhere else.
 *
 * @phpstan-import-type Content from ConfigFile
 */
final class Configuration
{
    /** Settings that are a stop, not a setting. */
    private const STOPS = ['messaging.hold_all_sends', 'sms.hold_all_sends'];

    /** control of a setting => the table its value points into */
    public const POINTS_AT = ['calendar' => 'business_calendars', 'gateway' => 'sms_gateways'];

    private const PICTURES = ['logo_light', 'logo_dark', 'favicon', 'login.image'];

    public function __construct(
        private readonly SettingsRegistry $registry,
        private readonly SettingsCatalog $catalog,
        private readonly SettingsRepository $settings,
        private readonly ConfigFile $file,
        private readonly ModuleCatalog $modules,
        private readonly FeatureRegistry $flags,
        private readonly Languages $languages,
        private readonly ThemeStore $themes,
        private readonly BrandAssets $pictures,
        private readonly CompanyName $company,
        private readonly TenantContext $context,
    ) {}

    /** @return Content */
    public function now(): array
    {
        return [
            'format' => ConfigFile::FORMAT, 'schema' => ConfigFile::SCHEMA, 'platform' => ConfigFile::version(),
            'made_at' => Scalar::text(DB::scalar('SELECT clock_timestamp()::timestamptz(0)::text')),
            'workspace' => $this->company->now(), 'workspace_id' => $this->context->tenantId(),
            'settings' => $this->settings(), 'flags' => $this->flags(), 'languages' => $this->languages(), 'texts' => $this->texts(),
            'calendars' => $this->calendars(), 'notifications' => $this->notifications(), 'look' => $this->look(),
        ];
    }

    /** May this key travel in a file at all? */
    public function travels(string $key): bool
    {
        $row = $this->catalog->find($key);

        return $row['editable'] && $row['type'] !== 'encrypted-string' && ! in_array($key, self::STOPS, true);
    }

    /** What stands here for a key that does not travel: the list still says it. */
    public function held(string $key): mixed
    {
        return $this->registry->has($key) && ! $this->registry->type($key)->isSecret() ? $this->settings->get($key) : null;
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        $all = [];
        foreach ($this->catalog->all() as $row) {
            if (! $this->travels($row['key'])) {
                continue;
            }
            $value = $this->file->setting($row['key'], $this->settings->get($row['key']));
            $table = self::POINTS_AT[$row['control']] ?? null;
            if ($table !== null && is_string($value) && $value !== '') {
                $value = ['named' => Scalar::text(DB::table($table)->where('id', $value)->value('name'))];
            }
            $all[$row['key']] = $value;
        }

        return $all;
    }

    /** @return array<string, bool> a module before what needs it, so a list worked through from the top never waits for itself */
    private function flags(): array
    {
        $flags = [];
        $put = function (string $key) use (&$put, &$flags): void {
            if (isset($flags[$key])) {
                return;
            }
            foreach ($this->modules->requires($key) as $needed) {
                $put($needed);
            }
            $entry = $this->modules->entry($key);
            if ($entry !== null && $entry['tenant_toggleable'] && ($entry['kind'] ?? null) !== 'stop') {
                $flags[$key] = $this->flags->active($key);
            }
        };
        foreach ($this->modules->modules() as $module) {
            $put($module);
            foreach ($this->modules->partsOf($module) as $part) {
                $put($part);
            }
        }
        foreach ($this->modules->partsOf('') as $part) {
            $put($part);
        }

        return $flags;
    }

    /** @return array<string, array{on: bool, customers: bool}> */
    private function languages(): array
    {
        return array_map(static fn (array $row): array => ['on' => $row['on'], 'customers' => $row['customers']], $this->languages->all());
    }

    /** @return array<string, array<string, string>> language => key => the company's own words */
    private function texts(): array
    {
        $texts = [];
        foreach (DB::table('translation_overrides')->orderBy('language_code')->orderBy('key')->get(['language_code', 'key', 'value']) as $row) {
            $texts[Scalar::text($row->language_code)][Scalar::text($row->key)] = Scalar::text($row->value);
        }

        return $texts;
    }

    /** @return list<array<string, mixed>> */
    private function calendars(): array
    {
        $calendars = [];
        foreach (DB::table('business_calendars as c')->leftJoin('departments as d', 'd.id', '=', 'c.department_id')->where('c.active', true)->orderBy('c.name')
            ->get(['c.id', 'c.name', 'c.timezone', 'c.weekdays', 'c.is_tenant_default', 'd.name as department']) as $row) {
            $holidays = [];
            foreach (DB::table('business_calendar_holidays')->where('calendar_id', $row->id)->orderBy('date')->orderBy('name')->get([DB::raw('date::text AS date'), 'name', 'recurring_yearly']) as $day) {
                $holidays[] = ['date' => Scalar::text($day->date), 'name' => Scalar::text($day->name), 'yearly' => $day->recurring_yearly === true];
            }
            $calendars[] = [
                'name' => Scalar::text($row->name), 'timezone' => Scalar::text($row->timezone), 'weekdays' => json_decode(Scalar::text($row->weekdays), true, 8, JSON_THROW_ON_ERROR),
                'default' => $row->is_tenant_default === true, 'department' => is_string($row->department) ? $row->department : null, 'holidays' => $holidays,
            ];
        }

        return $calendars;
    }

    /** @return array<string, array<string, array<string, array{on: ?bool, locked: bool, reason: ?string}>>> role => kind => way */
    private function notifications(): array
    {
        $defaults = [];
        foreach (DB::table('notification_role_defaults as n')->join('roles as r', 'r.id', '=', 'n.role_id')->whereNull('r.deleted_at')->orderBy('r.name')->orderBy('n.family')->orderBy('n.channel')
            ->get(['r.name', 'n.family', 'n.channel', 'n.is_on', 'n.is_mandated', 'n.mandate_reason']) as $row) {
            if ($row->is_on !== null || $row->is_mandated === true) {
                $defaults[Scalar::text($row->name)][Scalar::text($row->family)][Scalar::text($row->channel)] = [
                    'on' => is_bool($row->is_on) ? $row->is_on : null, 'locked' => $row->is_mandated === true, 'reason' => is_string($row->mandate_reason) ? $row->mandate_reason : null,
                ];
            }
        }

        return $defaults;
    }

    /** @return array{version: int, fields: array<string, mixed>} the published look, its pictures inside; the company's name is a setting */
    private function look(): array
    {
        $live = $this->themes->live();
        $fields = [];
        foreach (ThemePayload::fields($live['payload']) as $path => $value) {
            if ($path === 'company_name') {
                continue;
            }
            if (in_array($path, self::PICTURES, true)) {
                $value = is_string($value) ? $this->picture($value) : null;
            }
            $fields[$path] = $value;
        }

        return ['version' => $live['version'], 'fields' => $fields];
    }

    /** @return array{name: string, sha256: string, data: string, pixels?: string}|null */
    private function picture(string $id): ?array
    {
        $bytes = $this->pictures->read($id)['bytes'] ?? null;
        if ($bytes === null) {
            return null;
        }

        // A drawing has a second form for mail programs, which only the browser of whoever sent it could make.
        $pixels = $this->pictures->read($id, 'png');

        return ['name' => Scalar::text(DB::table('brand_assets')->where('id', $id)->value('original_name')), 'sha256' => hash('sha256', $bytes), 'data' => base64_encode($bytes)]
            + ($pixels === null || $pixels['bytes'] === $bytes ? [] : ['pixels' => base64_encode($pixels['bytes'])]);
    }
}
