<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Audit\Holds\HoldService;
use App\Domain\Customers\Search\CustomerSearchDocuments;
use App\Domain\Privacy\Erasure\ErasurePlanner;
use App\Domain\Privacy\Erasure\ErasureRequests;
use App\Domain\Privacy\Erasure\ErasureRunner;
use App\Domain\Privacy\SubjectExport\SubjectExports;
use App\Jobs\Privacy\RunErasure;
use App\Models\User;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 17's privacy pages with something on them, in the company of AuditBrowserSeeder: a request
 * that can be decided, one that a hold and an open ticket stop, one that is finished, and a data
 * package. Everybody is invented (CLAUDE.md section 8). Run it again and nothing doubles.
 */
final class PrivacyBrowserSeeder extends Seeder
{
    public const CLEAR = 'Selam Fixture';

    public const STOPPED = 'Biruk Fixture';

    public const FINISHED = 'Kebede Fixture';

    public const FREE = 'Marta Fixture';

    public function run(User $officer, User $second): void
    {
        /** @var string $tenantId */
        $tenantId = $officer->getAttribute('tenant_id');
        $this->bind($tenantId);
        // The one that the browser tests erase: a new one each time the last is gone.
        if (! DB::table('customers')->where('display_name', self::FREE)->whereNotExists(static fn (Builder $q): Builder => $q->from('erasure_requests')->whereColumn('customer_id', 'customers.id'))->exists()) {
            $this->customer($tenantId, self::FREE, (string) random_int(7_700_100_000, 7_700_999_999), 3, 'closed');
        }
        if (DB::table('erasure_requests')->exists()) {
            return;
        }
        $clear = $this->customer($tenantId, self::CLEAR, '7700001001', 2, 'closed');
        $stopped = $this->customer($tenantId, self::STOPPED, '7700001002', 2, 'open');
        $finished = $this->customer($tenantId, self::FINISHED, '7700001003', 1, 'closed');

        $requests = app(ErasureRequests::class);
        $planner = app(ErasurePlanner::class);
        $ask = static fn (User $by, string $customer, string $source, string $notes): string => $requests->create($by, $customer, ['source' => $source, 'scope' => 'full', 'notes' => $notes])['id'];
        app(SubjectExports::class)->request($officer, $clear['customer']);
        $ask($second, $clear['customer'], 'customer_request', '[FIXTURE] Asked in the chat; checked by calling the number we had on file.');
        app(HoldService::class)->create($officer, ['scope' => 'object', 'object_type' => 'conversation', 'object_id' => $stopped['conversations'][0]], '[FIXTURE] A court asked for this chat.');
        $ask($second, $stopped['customer'], 'regulator', '[FIXTURE] Letter of the regulator, 14 November.');
        $done = $ask($second, $finished['customer'], 'customer_request', '[FIXTURE] Closed the account and asked for erasure.');
        $row = $requests->find($done);
        $requests->approve($officer, $done, '[FIXTURE] Checked with the payments team.', $planner->digest($row, $planner->plan($row)));

        app(TenantContext::class)->clear();
        app(RlsSession::class)->clear();
        (new RunErasure($tenantId, $done))->handle(app(ErasureRunner::class));
    }

    /** @return array{customer: string, conversations: list<string>} */
    private function customer(string $tenantId, string $name, string $chat, int $conversations, string $status): array
    {
        $first = Str::before($name, ' ');
        $add = static function (string $table, array $row) use ($tenantId): string {
            $row += ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId];
            DB::connection('pgsql_platform')->table($table)->insert($row);

            return is_string($row['id']) ? $row['id'] : '';
        };
        $phone = '+251900'.substr($chat, -6);
        $customer = $add('customers', ['display_name' => $name, 'username' => 'fixture_'.strtolower($first), 'phone' => $phone, 'is_shell' => false, 'created_source' => 'telegram', 'language' => 'en', 'language_source' => 'detected', 'created_at' => DB::raw("now() - interval '40 days'")]);
        $add('customer_identities', ['customer_id' => $customer, 'channel' => 'telegram', 'external_user_id' => $chat, 'type' => 'telegram', 'value' => $chat, 'source' => 'channel_auto', 'metadata' => json_encode(['username' => 'fixture_'.strtolower($first), 'first_name' => $first])]);
        $add('customer_identities', ['customer_id' => $customer, 'channel' => 'phone', 'external_user_id' => $phone, 'type' => 'phone', 'value' => $phone, 'source' => 'channel_auto', 'metadata' => '{}']);
        $ids = [];
        for ($n = 0; $n < $conversations; $n++) {
            $at = CarbonImmutable::now('UTC')->subDays(20 - $n * 5);
            $ids[] = $id = $add('conversations', ['channel' => 'telegram', 'channel_ref_id' => 'fixture_bot', 'external_chat_id' => $chat.$n, 'customer_id' => $customer, 'state' => 'active', 'last_customer_message_at' => $at, 'created_at' => DB::raw("now() - interval '30 days'")]);
            foreach (['in' => "Hello, this is {$first}. My deposit is missing.", 'out' => "Hello {$first}, I am looking into it."] as $direction => $body) {
                $add('messages', ['conversation_id' => $id, 'direction' => $direction, 'author_type' => $direction === 'in' ? 'customer' : 'ai', 'kind' => 'text', 'body' => $body, 'delivery_state' => $direction === 'in' ? null : 'delivered', 'created_at' => $at]);
            }
            $add('tickets', ['conversation_id' => $id, 'customer_id' => $customer, 'number' => (int) substr($chat, -6) * 10 + $n, 'status' => $n === 0 ? $status : 'closed', 'priority' => 'normal', 'source' => 'ai_handoff', 'subject' => "Deposit of {$first}", 'subject_source' => 'ai', 'form_data' => '{}', 'escalation' => '{}']);
        }

        app(CustomerSearchDocuments::class)->writeFor($customer);

        return ['customer' => $customer, 'conversations' => $ids];
    }

    private function bind(string $tenantId): void
    {
        app(TenantContext::class)->clear();
        app(TenantContext::class)->bind($tenantId, ResolutionSource::Console);
        app(RlsSession::class)->set($tenantId);
    }
}
