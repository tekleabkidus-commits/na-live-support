<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Search;

use App\Support\Tenancy\TenantContext;
use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\ApiException;

/**
 * T-04's index layer — Meilisearch's FIRST real consumer (running substrate
 * since S0; nothing ever indexed into it until this step).
 *
 * TENANCY IS TWO LAYERS, THE N-01 SHAPE, AND BOTH ARE CODE THIS MODULE
 * PROVES (RLS does not reach a search index):
 *   1. PHYSICAL per-tenant indexes — t{tenant}_tickets / t{tenant}_messages;
 *      the index NAME derives from server-controlled TenantContext, never
 *      from input. Sabotage #2 collapses this layer and the scoped-search
 *      test goes red.
 *   2. Server-injected Doc 03 scope FILTERS (SearchProxy) over the
 *      filterable attributes below — the client never sends scope (SEC-02).
 *
 * Filterable attributes (T-04's own list): department_id, assignee_id
 * (+ team ids when Doc 11 supplies membership — the signature grammar
 * already carries them). The message index also has ticket_id, so that the
 * indexer can ask for the messages of one ticket.
 */
final class SearchIndex
{
    public function __construct(private readonly TenantContext $context) {}

    public function client(): Client
    {
        /** @var string $host */
        $host = config('services.meilisearch.host');
        /** @var string $key */
        $key = config('services.meilisearch.key');

        return new Client($host, $key, app(\App\Support\Egress\EgressGuard::class)->searchClient());
    }

    public function ticketsIndexName(): string
    {
        return 't'.str_replace('-', '', $this->context->tenantId()).'_tickets';
    }

    public function messagesIndexName(): string
    {
        return 't'.str_replace('-', '', $this->context->tenantId()).'_messages';
    }

    public function ensureTickets(): Indexes
    {
        return $this->ensure(
            $this->ticketsIndexName(),
            ['number', 'subject', 'tags', 'customer_display_name', 'customer_username', 'customer_phone'],
            ['assignee_id', 'department_id'],
        );
    }

    /** The message index as it is. Writing to it needs no settings; asking it with a filter does: ensureMessages(). */
    public function messages(): Indexes
    {
        return $this->client()->index($this->messagesIndexName());
    }

    public function ensureMessages(): Indexes
    {
        return $this->ensure($this->messagesIndexName(), ['body'], ['assignee_id', 'department_id', 'ticket_id']);
    }

    /**
     * Create-if-missing with the T-04 settings. An index that has them already is only read:
     * creating and setting it again are two server tasks to wait for, and IndexSearchDocuments
     * comes through here for every ticket event, one after another (ADR 0034).
     *
     * @param  list<string>  $searchable
     * @param  list<string>  $filterable  in alphabetical order, as the server answers them
     */
    private function ensure(string $name, array $searchable, array $filterable): Indexes
    {
        $client = $this->client();
        $index = $client->index($name);

        try {
            if ($index->getFilterableAttributes() === $filterable && $index->getSearchableAttributes() === $searchable) {
                return $index;
            }
        } catch (ApiException $e) {
            if ($e->errorCode !== 'index_not_found') {
                throw $e;
            }
            $client->waitForTask($client->createIndex($name, ['primaryKey' => 'id'])['taskUid']);
        }

        $settings = $index->updateSettings(['filterableAttributes' => $filterable, 'searchableAttributes' => $searchable]);
        $client->waitForTask($settings['taskUid'], 30_000); // a large index is read again in full

        return $index;
    }
}
