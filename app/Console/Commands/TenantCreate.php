<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Auth\Login\StaffLoginResolver;
use App\Domain\Auth\Password\TokenPurpose;
use App\Domain\Auth\Staff\StaffEmailTaken;
use App\Domain\Auth\Staff\StaffInviter;
use App\Domain\Foundation\Provisioning\TenantProvisioner;
use App\Domain\Foundation\Tenancy\TenantState;
use App\Domain\Rbac\RoleTemplates;
use App\Models\AuthActionToken;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use App\Support\Tenancy\RunsWithinTenant;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Creates a real company and invites its first admin (owner ruling, ADR 0022).
 *
 * SAFE TO RUN TWICE. The slug is the company's identity: the same slug never creates a
 * second tenant, an unfinished one is resumed (Doc 01 EC-05), and an owner who is already
 * there is left alone. It never adds a second owner to an existing company, because then a
 * mistyped slug would hand one operator's workspace to another operator's admin.
 *
 * NO PASSWORD OPTION EXISTS, and none is printed (Doc 02 BR-02). The admin sets their own
 * from the emailed link, and the link itself is not printed either: it is a credential
 * (C-13), and terminals keep history.
 */
final class TenantCreate extends Command
{
    use RunsWithinTenant;

    protected $signature = 'tenant:create
        {--name= : Company name}
        {--slug= : Short company id, a-z 0-9 and dashes (made from the name when left out)}
        {--admin-name= : Full name of the first admin}
        {--admin-email= : Email address of the first admin}
        {--admin-language= : Language of the first admin, en or am (default: the company language)}
        {--language=en : Default company language, en or am}
        {--timezone=Africa/Addis_Ababa : Company timezone}
        {--currency=ETB : Company currency}
        {--resend : Send the invitation again when the admin has not set a password yet}';

    protected $description = 'Create a company, its first admin (owner role), and email the admin an invitation';

    public function handle(TenantProvisioner $provisioner, StaffInviter $inviter, StaffLoginResolver $emails): int
    {
        $input = $this->validatedInput($emails);

        if ($input === null || ! $this->environmentCanInvite()) {
            return self::FAILURE;
        }

        $existing = $this->findBySlug($input['slug']);

        if ($existing !== null && $existing->name !== $input['name']) {
            return $this->refuse('slug_taken', ['slug' => $input['slug'], 'name' => $existing->name]);
        }

        if ($existing !== null && ! in_array($existing->state, [TenantState::Provisioning->value, TenantState::Active->value], true)) {
            return $this->refuse('not_active', ['state' => $existing->state]);
        }

        $tenantId = $existing?->id;

        if ($existing === null || $existing->state === TenantState::Provisioning->value) {
            try {
                $tenantId = $provisioner->provision([
                    'name' => $input['name'],
                    'slug' => $input['slug'],
                    'default_language_code' => $input['language'],
                    'timezone_name' => $input['timezone'],
                    'currency_code' => $input['currency'],
                ], $tenantId);
            } catch (Throwable $e) {
                report($e);

                return $this->refuse('setup_failed');
            }
        }

        assert(is_string($tenantId));

        return $this->withinTenant($tenantId, function () use ($existing, $tenantId, $input, $inviter): int {
            if (Tenant::query()->findOrFail($tenantId)->state() !== TenantState::Active) {
                return $this->refuse('setup_unfinished');
            }

            $this->info($this->copy($existing === null ? 'company_created' : 'company_exists', ['name' => $input['name'], 'slug' => $input['slug']]));
            $this->line($this->copy('company_id', ['id' => $tenantId]));

            return $this->ensureOwner($input, $inviter);
        });
    }

    /**
     * @param  array{admin_name: string, admin_email: string, admin_language: string, ...<string, string>}  $input
     */
    private function ensureOwner(array $input, StaffInviter $inviter): int
    {
        $email = $input['admin_email'];

        try {
            [$owner, $created] = DB::transaction(function () use ($input, $email, $inviter): array {
                // Two copies of this command at once: the second waits here, then finds the owner.
                Tenant::query()->lockForUpdate()->firstOrFail();

                $role = Role::query()->where('name', RoleTemplates::SUPER_ADMIN)->firstOrFail();
                $owners = User::query()->where('role_id', $role->identifier())->whereNull('service_account_at')->get();

                if ($owners->isNotEmpty()) {
                    return [$owners->first(fn (User $user): bool => $user->getAttribute('email') === $email), false];
                }

                return [$inviter->create(null, $input['admin_name'], $email, $input['admin_language'], $role), true];
            });
        } catch (StaffEmailTaken) {
            return $this->refuse('email_taken', ['email' => $email]);
        }

        if (! $owner instanceof User) {
            return $this->refuse('other_owner');
        }

        if ($owner->isDisabled()) {
            return $this->refuse('owner_disabled', ['email' => $email]);
        }

        if ($owner->getAttribute('password_set_at') !== null) {
            $this->info($this->copy('owner_ready', ['email' => $email]));

            return self::SUCCESS;
        }

        $now = CarbonImmutable::now();

        if (! $created && $this->option('resend') !== true && $this->hasLiveInvitation($owner, $now)) {
            $this->info($this->copy('already_invited', ['email' => $email]));

            return self::SUCCESS;
        }

        $appUrl = config('app.url');
        $request = Request::create(is_string($appUrl) ? $appUrl : 'https://localhost');

        if (! $inviter->send($owner, $now, $request, null, resend: ! $created)) {
            return $this->refuse('mail_failed');
        }

        $this->info($this->copy('invited', ['email' => $email]));
        $this->line($this->copy('next'));

        return self::SUCCESS;
    }

    private function hasLiveInvitation(User $user, CarbonImmutable $now): bool
    {
        return AuthActionToken::query()
            ->where('user_id', $user->identifier())
            ->where('purpose', TokenPurpose::Invitation->value)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', $now)
            ->exists();
    }

    /**
     * A tenant cannot see that a slug exists (RLS), so this one read goes through the
     * platform console's own door (Doc 01 SEC-02), which logs it.
     *
     * @return object{id: string, name: string, state: string}|null
     */
    private function findBySlug(string $slug): ?object
    {
        return PlatformConnection::run(
            PlatformActor::PlatformConsole,
            'tenant:create slug lookup',
            static function () use ($slug): ?object {
                /** @var object{id: string, name: string, state: string}|null $row */
                $row = DB::connection(PlatformConnection::NAME)->table('tenants')->where('slug', $slug)->first(['id', 'name', 'state']);

                return $row;
            },
        );
    }

    /** @return array{name: string, slug: string, admin_name: string, admin_email: string, admin_language: string, language: string, timezone: string, currency: string}|null */
    private function validatedInput(StaffLoginResolver $emails): ?array
    {
        $name = $this->textOption('name', ask: true);
        $slug = $this->textOption('slug');
        $language = $this->textOption('language');

        $validator = Validator::make([
            'name' => $name,
            'slug' => $slug !== '' ? $slug : Str::slug($name),
            'admin_name' => $this->textOption('admin-name', ask: true),
            'admin_email' => $emails->normalise($this->textOption('admin-email', ask: true)),
            'admin_language' => $this->textOption('admin-language') ?: $language,
            'language' => $language,
            'timezone' => $this->textOption('timezone'),
            'currency' => $this->textOption('currency'),
        ], [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
            'admin_name' => ['required', 'string', 'max:255'],
            'admin_email' => ['required', 'email:rfc', 'max:255'],
            'admin_language' => ['required', Rule::in(StaffInviter::LANGUAGES)],
            'language' => ['required', Rule::in(StaffInviter::LANGUAGES)],
            'timezone' => ['required', Rule::exists('ref_timezones', 'code')],
            'currency' => ['required', Rule::exists('ref_currencies', 'code')],
        ]);

        if ($validator->fails()) {
            foreach (array_keys($validator->errors()->messages()) as $field) {
                $this->error($this->copy('invalid.'.$field));
            }

            return null;
        }

        /** @var array{name: string, slug: string, admin_name: string, admin_email: string, admin_language: string, language: string, timezone: string, currency: string} $valid */
        $valid = $validator->validated();

        return $valid;
    }

    /** In production, an invitation that points at localhost or goes to a log file is not an invitation. */
    private function environmentCanInvite(): bool
    {
        if (! app()->isProduction()) {
            return true;
        }

        $url = config('app.url');
        $url = is_string($url) ? $url : '';
        $host = parse_url($url, PHP_URL_HOST);

        if (! str_starts_with($url, 'https://') || ! is_string($host) || in_array($host, ['localhost', '127.0.0.1'], true)) {
            $this->error($this->copy('app_url'));

            return false;
        }

        if (in_array(config('mail.default'), ['log', 'array', null], true)) {
            $this->error($this->copy('mailer'));

            return false;
        }

        return true;
    }

    private function textOption(string $key, bool $ask = false): string
    {
        $value = $this->option($key);

        if ($ask && ($value === null || $value === '')) {
            $value = $this->ask($this->copy('ask.'.str_replace('-', '_', $key)));
        }

        return is_string($value) ? trim($value) : '';
    }

    /** @param  array<string, string>  $replace */
    private function refuse(string $key, array $replace = []): int
    {
        $this->error($this->copy($key, $replace));

        return self::FAILURE;
    }

    /** @param  array<string, string>  $replace */
    private function copy(string $key, array $replace = []): string
    {
        return (string) __('staff.command.'.$key, $replace);
    }
}
