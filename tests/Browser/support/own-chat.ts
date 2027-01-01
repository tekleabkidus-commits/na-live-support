import { artisan } from './sms-screens';

/**
 * A chat of its own for a file that sends many replies: they would push the seeded messages, which
 * other files look for, off the first page of a shared one. It is the agent's while they run, through
 * the program's own door, and nobody's again after them.
 */
export function ownChat(customer: string, mine: boolean): void {
    artisan(
        'tinker',
        '--execute',
        `$row = DB::connection("pgsql_platform")->table("tickets")
             ->join("customers", "customers.id", "=", "tickets.customer_id")
             ->where("customers.display_name", "${customer}")->first(["tickets.id", "tickets.tenant_id"]);
         app(App\\Support\\Tenancy\\TenantContext::class)->bind($row->tenant_id, App\\Support\\Tenancy\\ResolutionSource::Console);
         app(App\\Support\\Tenancy\\RlsSession::class)->set($row->tenant_id);
         $agent = App\\Models\\User::query()->where("email", "agent@fixture.example")->firstOrFail();
         $ticket = App\\Models\\Ticket::query()->findOrFail($row->id);
         $doors = app(App\\Domain\\Tickets\\Assignment\\AssignTicket::class);
         if (${mine ? '$ticket->assignee_id === null' : 'false'}) { $doors->assign($ticket, $agent, $agent); }
         if (${mine ? 'false' : '$ticket->assignee_id !== null'}) { $doors->unassign($ticket, $agent); }
         app(App\\Domain\\Inbox\\ReadModels\\ListProjector::class)->recomputeTicket($row->id);`,
    );
}
