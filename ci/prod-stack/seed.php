<?php

/**
 * TEST ONLY: one fixture company, one person, one bot, one file — written through the
 * app's own code, so the bot token is encrypted exactly as the Bots screen encrypts it.
 * Piped into `php` inside the production container by run.sh; the image does not hold it.
 */

declare(strict_types=1);

use App\Domain\Foundation\Provisioning\TenantProvisioner;
use App\Domain\Rbac\RoleSeeder;
use App\Models\Role;
use App\Models\TelegramBot;
use App\Models\User;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require getcwd().'/vendor/autoload.php';
require getcwd().'/bootstrap/app.php';
app(Kernel::class)->bootstrap();

$tenant = app(TenantProvisioner::class)->provision([
    'name' => 'Fixture Production Proof', 'slug' => 'fixture-production-proof', 'region' => 'ET',
    'language' => 'en', 'timezone' => 'Africa/Addis_Ababa', 'currency' => 'ETB',
]);

app(TenantContext::class)->clear();
app(TenantContext::class)->bind($tenant, ResolutionSource::Console);
app(RlsSession::class)->set($tenant);
app(RoleSeeder::class)->seed();

$user = User::query()->create([
    'id' => (string) Str::uuid7(),
    'tenant_id' => $tenant,
    'name' => 'Fixture Agent',
    'email' => 'agent@fixture.example',
    'password' => Hash::make((string) getenv('PROOF_PASSWORD')),
    'password_set_at' => now(),
]);
$user->setAttribute('role_id', Role::query()->where('name', 'Super Admin')->firstOrFail()->getKey());
$user->save();

TelegramBot::query()->create([
    'telegram_bot_id' => 8_144_038_600,
    'username' => 'fixture_bot',
    'display_name' => 'Fixture Bot',
    'mode' => 'business',
    'bot_token' => '8144038600:FAKECREDproductionstackproof',
]);

Storage::disk('media')->put('proof/hello.txt', 'fixture file contents');

Mail::raw('fixture mail body', static function (Message $mail): void {
    $mail->to('person@fixture.example')->subject('Fixture mail');
});

echo Storage::disk('media')->temporaryUrl('proof/hello.txt', now()->addMinutes(10)), PHP_EOL;
