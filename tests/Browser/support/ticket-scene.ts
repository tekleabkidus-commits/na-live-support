import { execFileSync } from 'node:child_process';
import { expect, type Page } from '@playwright/test';
import { dismissCoachMarks } from './coach';

/*
 * The scene of the inbox's ticket buttons and ready answers: chats of this
 * file's own two customers (the canon rows of InboxBrowserSeeder are never
 * touched), two macros of the fixture agent and one of the company. What an
 * earlier run left is closed, never deleted (N-05).
 */

export const V1440 = { width: 1440, height: 900 };
export const V375 = { width: 375, height: 812 };
const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'agent@fixture.example';

export function artisan(...args: string[]): string {
    try {
        return execFileSync(
            'docker',
            [
                'compose',
                '-f',
                'docker/compose.yaml',
                '-f',
                'docker/compose.dev.yaml',
                'exec',
                '-T',
                'app',
                'php',
                'artisan',
                ...args,
            ],
            { encoding: 'utf8', stdio: 'pipe' },
        );
    } catch (e) {
        const err = e as { message: string; stdout?: unknown; stderr?: unknown };
        throw new Error(
            `${err.message}\n--- stdout ---\n${String(err.stdout ?? '')}\n--- stderr ---\n${String(err.stderr ?? '')}`,
        );
    }
}

const BIND = `
$tid = DB::connection("pgsql_platform")->table("tickets")->where("number", 4801)->value("tenant_id");
app(App\\Support\\Tenancy\\TenantContext::class)->bind($tid, App\\Support\\Tenancy\\ResolutionSource::Console);
app(App\\Support\\Tenancy\\RlsSession::class)->set($tid);
$agent = App\\Models\\User::query()->where("email", "${AGENT_EMAIL}")->firstOrFail();
`;

export type Row = { ticket: string; number: number; conversation: string };
export type Scene = {
    open: Row; // an open ticket of a customer with a name
    nameless: Row; // an open ticket of a customer without one
    ended: Row; // a chat whose only ticket is closed
};

/** Runs PHP in the fixture company and gives back what it echoes last. */
export function inTenant(php: string): string {
    const out = artisan('tinker', '--execute', BIND + php).trim();
    return out.split('\n').pop() ?? '';
}

export function seedScene(): Scene {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
    const out = inTenant(`
$proj = app(App\\Domain\\Inbox\\ReadModels\\ListProjector::class);
$customer = fn (string $username, ?string $name) => App\\Models\\Customer::query()->firstOrCreate(["username" => $username], ["display_name" => $name, "is_shell" => true, "created_source" => "telegram"]);
$named = $customer("@fixture_buttons", "Marta Buttons");
$blank = $customer("@fixture_buttons_blank", null);
$old = DB::table("tickets")->whereIn("customer_id", [$named->identifier(), $blank->identifier()])->where("status", "!=", "closed")->pluck("id")->all();
foreach ($old as $id) { DB::table("tickets")->where("id", $id)->update(["status" => "closed"]); $proj->recomputeTicket($id); }
$department = DB::table("departments")->where("slug", "fixture-routing")->value("id");
$number = (int) DB::table("tickets")->where("number", "<", 900000)->max("number");
$row = function ($who, string $status) use (&$number, $tid, $agent, $department, $proj) {
    $conversation = (string) Illuminate\\Support\\Str::uuid7();
    DB::table("conversations")->insert(["id" => $conversation, "tenant_id" => $tid, "channel" => "telegram", "channel_ref_id" => "fixture_brand_bot", "external_chat_id" => "buttons-".Illuminate\\Support\\Str::random(10), "customer_id" => $who->identifier(), "state" => "active"]);
    $ticket = (string) Illuminate\\Support\\Str::uuid7();
    DB::table("tickets")->insert(["id" => $ticket, "tenant_id" => $tid, "conversation_id" => $conversation, "customer_id" => $who->identifier(), "number" => ++$number, "status" => $status, "priority" => "normal", "source" => "agent", "assignee_id" => $status === "open" ? $agent->identifier() : null, "department_id" => $department]);
    DB::table("messages")->insert(["id" => (string) Illuminate\\Support\\Str::uuid7(), "tenant_id" => $tid, "conversation_id" => $conversation, "direction" => "in", "author_type" => "customer", "kind" => "text", "body" => "[FIXTURE] hello", "is_internal" => false, "language" => "en"]);
    if ($status === "open") { DB::table("conversations")->where("id", $conversation)->update(["open_ticket_id" => $ticket]); }
    $proj->recomputeTicket($ticket);
    return ["ticket" => $ticket, "number" => $number, "conversation" => $conversation];
};
$scene = ["open" => $row($named, "open"), "nameless" => $row($blank, "open"), "ended" => $row($named, "closed")];
DB::table("macros")->where("name", "like", "ZQ %")->update(["active" => false]);
$writer = app(App\\Domain\\Macros\\MacroWriter::class);
$me = $agent->identifier();
$writer->create(["name" => "ZQ Bonus terms", "scope" => "personal", "owner_id" => $me, "body" => "Hello {{customer.name}}, the terms for {{ticket.number}} are here."], $me);
$writer->create(["name" => "ZQ Withdrawal pending", "scope" => "tenant", "body" => "We are looking at {{ticket.number}} now.", "bundled_actions" => [["type" => "set_priority", "value" => "high"]]], $me);
echo PHP_EOL.json_encode($scene);`);
    return JSON.parse(out) as Scene;
}

/** The specs that run later find the lists as they were. */
export function clearScene(): void {
    inTenant(`
$proj = app(App\\Domain\\Inbox\\ReadModels\\ListProjector::class);
$who = DB::table("customers")->whereIn("username", ["@fixture_buttons", "@fixture_buttons_blank"])->pluck("id")->all();
foreach (DB::table("tickets")->whereIn("customer_id", $who)->where("status", "!=", "closed")->pluck("id")->all() as $id) { DB::table("tickets")->where("id", $id)->update(["status" => "closed"]); $proj->recomputeTicket($id); }
DB::table("macros")->where("name", "like", "ZQ %")->update(["active" => false]);
echo PHP_EOL."cleared";`);
}

export async function login(page: Page): Promise<void> {
    artisan('auth:session-inspect', 'clear-throttle');
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

export async function openTicket(page: Page, row: Row, viewport = V1440): Promise<void> {
    await login(page);
    await page.setViewportSize(viewport);
    await page.goto(`/inbox/t/${row.ticket}`);
    await dismissCoachMarks(page);
    await expect(page.getByTestId('thread-pane')).toBeVisible();
}

export const ticketColumn = (ticket: string, column: string): string =>
    inTenant(
        `echo PHP_EOL.DB::table("tickets")->where("id", "${ticket}")->value("${column}");`,
    ).trim();
