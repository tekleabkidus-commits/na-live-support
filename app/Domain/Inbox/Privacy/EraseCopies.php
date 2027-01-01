<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Privacy;

use App\Domain\Customers\Search\CustomerSearchIndex;
use App\Domain\Inbox\Search\SearchIndex;
use App\Domain\Privacy\Erasure\CountsOutside;
use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TenantSideHook;
use App\Domain\Telegram\Health\RawUpdateLog;
use App\Support\Cache\TenantCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Exceptions\ApiException;

/**
 * The copies outside the tables: the search index, what is cached for a few minutes, and data
 * packages that were made earlier, and report files with lists of tickets. Nothing here is a source of truth, so nothing here may stay.
 */
final class EraseCopies implements CountsOutside, TenantSideHook
{
    /** Tickets in one question to the search server. */
    private const TICKETS = 200;

    public function __construct(
        private readonly SearchIndex $inbox,
        private readonly CustomerSearchIndex $customers,
        private readonly TenantCache $cache,
        private readonly RawUpdateLog $raw,
    ) {}

    public function stage(): string
    {
        return 'copies';
    }

    public function count(ErasureScope $scope): array
    {
        $found = 0;
        foreach ($this->documents($scope) as [$index, $ids]) {
            $found += count($this->present($index, $ids));
        }
        foreach (array_chunk($this->tickets($scope), self::TICKETS) as $tickets) {
            $found += $this->messages($tickets);
        }

        return ['search_entries' => $found] + $this->countInside($scope);
    }

    public function outside(): array
    {
        return ['search_entries'];
    }

    public function countInside(ErasureScope $scope): array
    {
        return [
            'packages' => $scope->full() ? count($this->packages($scope)) : 0,
            'report_files' => count($this->reportFiles($scope)),
        ];
    }

    public function erase(ErasureScope $scope, int $limit): int
    {
        $gone = 0;
        $client = $this->inbox->client();
        foreach ($this->documents($scope) as [$index, $ids]) {
            foreach (array_chunk($this->present($index, $ids), 500) as $batch) {
                $client->waitForTask($client->index($index)->deleteDocuments($batch)['taskUid'], 30_000);
                $gone += count($batch);
            }
        }
        foreach (array_chunk($this->tickets($scope), self::TICKETS) as $tickets) {
            if (($count = $this->messages($tickets)) > 0) {
                $client->waitForTask($this->inbox->messages()->deleteDocuments(['filter' => self::filter($tickets)])['taskUid'], 30_000);
                $gone += $count;
            }
        }
        $this->forget($scope);

        foreach ($scope->full() ? $this->packages($scope) : [] as $key => $id) {
            Storage::disk(config()->string('media.disk'))->delete($key);
            // A build that is still at work sees the erasure before it says "ready" (CustomerExportJob).
            DB::table('subject_exports')->where('id', $id)->update(['status' => 'expired', 'storage_key' => null, 'media' => null]);
            $gone++;
        }
        foreach ($this->reportFiles($scope) as $id => $key) {
            Storage::disk(config()->string('media.disk'))->delete($key);
            DB::table('report_exports')->where('id', $id)->update(['path' => null]);
            $gone++;
        }

        return $gone;
    }

    /** @return list<array{0: string, 1: list<string>}> index => ids of its documents */
    private function documents(ErasureScope $scope): array
    {
        return [
            [$this->inbox->ticketsIndexName(), $this->tickets($scope)],
            [$this->customers->customersIndexName(), $scope->full() ? $scope->plan['customers'] : []],
        ];
    }

    /** @return list<string> */
    private function tickets(ErasureScope $scope): array
    {
        /** @var list<object{id: string}> $rows */
        $rows = DB::select("SELECT t.id FROM tickets t WHERE {$scope->tickets('t.id')} ORDER BY t.id");

        return array_column($rows, 'id');
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> those that the index has
     */
    private function present(string $index, array $ids): array
    {
        $there = [];
        foreach ($ids as $id) {
            try {
                $this->inbox->client()->index($index)->getDocument($id, ['id']);
                $there[] = $id;
            } catch (ApiException $e) {
                if (! in_array($e->errorCode, ['document_not_found', 'index_not_found'], true)) {
                    throw $e;
                }
            }
        }

        return $there;
    }

    /** @param list<string> $tickets */
    private function messages(array $tickets): int
    {
        if ($tickets === []) {
            return 0;
        }

        return $this->inbox->ensureMessages()->getDocuments((new DocumentsQuery)->setFilter([self::filter($tickets)])->setLimit(1)->setFields(['id']))->getTotal();
    }

    /**
     * @param  list<string>  $tickets
     * @return non-empty-string
     */
    private static function filter(array $tickets): string
    {
        return 'ticket_id IN ['.implode(', ', array_map(static fn (string $id): string => "'{$id}'", $tickets)).']';
    }

    private function forget(ErasureScope $scope): void
    {
        $staff = DB::table('users')->pluck('id')->all();
        foreach ($scope->plan['conversations'] as $conversation) {
            foreach (['flow:', 'batch-candidate:', 'batch-tail:'] as $prefix) {
                $this->cache->forget($prefix.$conversation);
            }
            foreach ($staff as $user) {
                $this->cache->forget('ai:copilot:panel:'.$conversation.':'.(is_string($user) ? $user : ''));
            }
        }
        $kept = array_column(array_filter($scope->addresses(), static fn (array $chat): bool => $chat['held']), 'chat');
        $this->raw->forget(array_values(array_diff(array_unique(array_column(ErasureScope::on('telegram', $scope->chats()), 'chat')), $kept)));
    }

    /** @return array<string, string> storage key => export id */
    private function packages(ErasureScope $scope): array
    {
        /** @var array<string, string> */
        return DB::table('subject_exports')->whereIn('customer_id', $scope->plan['customers'])->whereNotNull('storage_key')->pluck('id', 'storage_key')->all();
    }

    /**
     * A list of tickets as a file (Doc 15 EC-07) carries names, subjects and numbers of customers, and
     * nobody can take one line out of it. So all lists of the company that are still there go; staff can
     * make them again in a minute, without this customer. One that is still being written starts again
     * by itself (ExportStore::done). Files of reports and dashboards hold figures only.
     *
     * @return array<string, string> export id => storage key
     */
    private function reportFiles(ErasureScope $scope): array
    {
        if ($scope->plan['conversations'] === [] && $scope->plan['customers'] === []) {
            return [];
        }

        /** @var array<string, string> */
        return DB::table('report_exports')->where('target', 'like', 'list:%')->where('state', 'done')->whereNotNull('path')->pluck('path', 'id')->all();
    }
}
