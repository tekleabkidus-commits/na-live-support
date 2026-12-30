<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rows for the checks that look at all companies at once. They are written on the platform
 * connection, because only it may choose the age of a message, and rolled back afterwards.
 * An age is minutes before the database's now(), which stands still inside the transaction.
 */
final class PlatformScene
{
    private function __construct(public readonly string $company, public readonly string $tenantId) {}

    /** @param callable(self): void $work */
    public static function play(callable $work): void
    {
        PlatformConnection::run(PlatformActor::PlatformConsole, 'fixture', static function () use ($work): void {
            self::db()->beginTransaction();
            try {
                $work(self::company());
            } finally {
                self::db()->rollBack();
            }
        });
    }

    /** A company that is active for two days. */
    public static function company(): self
    {
        $scene = new self('Fixture '.Str::random(8), (string) Str::uuid7());
        self::db()->table('tenants')->insert([
            'id' => $scene->tenantId, 'name' => $scene->company, 'slug' => 'fixture-'.Str::lower(Str::random(10)), 'state' => 'provisioning',
            'region' => 'fixture', 'default_language_code' => 'en', 'timezone_name' => 'UTC', 'currency_code' => 'ETB',
        ]);
        $scene->become('active', 2880);

        return $scene;
    }

    public function become(string $state, int $minutesAgo = 0): void
    {
        self::db()->select("SELECT set_config('app.lifecycle_transition', 'on', true)");
        self::db()->table('tenants')->where('id', $this->tenantId)->update(['state' => $state]);
        self::db()->table('tenants')->where('id', $this->tenantId)->update(['state_changed_at' => self::ago($minutesAgo)]);
    }

    /** @param array<string, mixed> $customer */
    public function chat(array $customer = [], string $state = 'active'): string
    {
        $customerId = $this->add('customers', $customer + ['created_source' => 'staff', 'display_name' => 'Fixture Player']);

        return $this->add('conversations', [
            'channel' => 'fakechan', 'channel_ref_id' => 'bot-1', 'external_chat_id' => 'chat-'.Str::random(10), 'customer_id' => $customerId, 'state' => $state,
        ]);
    }

    /** @param array<string, mixed> $with */
    public function customerWrites(string $chat, int $minutesAgo, array $with = []): string
    {
        self::db()->table('conversations')->where('id', $chat)->update(['last_customer_message_at' => self::ago($minutesAgo)]);

        return $this->message($chat, $minutesAgo, $with + ['direction' => 'in', 'author_type' => 'customer']);
    }

    /** @param array<string, mixed> $with */
    public function reply(string $chat, int $minutesAgo, string $delivery = 'queued', array $with = []): string
    {
        return $this->message($chat, $minutesAgo, $with + ['direction' => 'out', 'author_type' => 'agent', 'delivery_state' => $delivery]);
    }

    /** @return array{channel_meta: string} */
    public static function part(string $split, int $index): array
    {
        return ['channel_meta' => json_encode(['split' => ['id' => $split, 'index' => $index]], JSON_THROW_ON_ERROR)];
    }

    /** @param array<string, mixed> $with */
    private function message(string $chat, int $minutesAgo, array $with): string
    {
        return $this->add('messages', $with + [
            'conversation_id' => $chat, 'kind' => 'text', 'body' => 'fixture', 'created_at' => self::ago($minutesAgo), 'updated_at' => self::ago($minutesAgo),
        ]);
    }

    /** @param array<string, mixed> $with */
    public function ticket(string $chat, string $status = 'open', array $with = []): string
    {
        return $this->add('tickets', $with + [
            'conversation_id' => $chat, 'customer_id' => self::db()->table('conversations')->where('id', $chat)->value('customer_id'),
            'number' => random_int(1, 2_000_000_000), 'status' => $status, 'source' => 'agent',
        ]);
    }

    public function queue(string $name = 'Payments'): string
    {
        $department = $this->add('departments', ['name' => '{"en":"Fixture"}', 'slug' => 'fixture-'.Str::lower(Str::random(8))]);

        return $this->add('queues', ['department_id' => $department, 'name' => $name]);
    }

    /** @param array<string, mixed> $with */
    public function agent(string $status = 'online', array $with = []): string
    {
        $role = $this->add('roles', ['name' => 'Fixture '.Str::random(6), 'color' => '#000000']);
        $user = $this->add('users', $with + ['name' => 'Fixture Agent', 'email' => Str::lower(Str::random(10)).'@example.et', 'password' => 'fixture', 'role_id' => $role]);
        $this->add('agent_statuses', ['user_id' => $user, 'status' => $status]);

        return $user;
    }

    /** @param array<string, mixed> $row */
    public function add(string $table, array $row): string
    {
        $id = (string) Str::uuid7();
        self::db()->table($table)->insert(['id' => $id, 'tenant_id' => $this->tenantId] + $row);

        return $id;
    }

    /** What a reply that waits for its retry carries. Below zero: the time is still to come. */
    public static function nextTry(int $minutesAgo): mixed
    {
        return DB::raw("json_build_object('reason', 'network_error', 'attempts', 5, 'next_attempt_at', now() - interval '{$minutesAgo} minutes')");
    }

    public static function ago(int $minutes): mixed
    {
        return DB::raw("now() - interval '{$minutes} minutes'");
    }

    public static function db(): Connection
    {
        return DB::connection(PlatformConnection::NAME);
    }
}
