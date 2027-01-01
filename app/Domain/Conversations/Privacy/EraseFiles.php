<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Privacy;

use App\Domain\Privacy\Erasure\ErasureHook;
use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Webchat\Media\WidgetIntake;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The files of the conversations, with their thumbnails, transcripts and recognised text (those
 * two stand in the message's own list of files).
 *
 * The object goes first and the reference after it: a run that dies in between finds the
 * reference and deletes an object that is already gone, which is no error.
 *
 * What staff chose in the reply box has a row of its own (`message_uploads`) with the name of the
 * file. Once it is sent, the file belongs to the message; before that, to this row alone.
 */
final class EraseFiles implements ErasureHook
{
    /** Tables with a list of files in a column. */
    private const PLACES = [['messages', 'media', 'x.created_at'], ['message_revisions', 'prior_media', 'x.message_created_at'], ['legal_hold_messages', 'media', 'x.message_created_at']];

    public function stage(): string
    {
        return 'files';
    }

    public function count(ErasureScope $scope): array
    {
        $files = 0;
        foreach (self::PLACES as [$table, $column, $time]) {
            $count = $scope->db->scalar("SELECT coalesce(sum(jsonb_array_length(x.{$column})), 0) FROM {$table} x WHERE {$this->left($scope, $column, $time)}");
            $files += is_numeric($count) ? (int) $count : 0;
        }

        $uploads = $scope->db->scalar("SELECT count(*) FROM message_uploads x WHERE {$this->uploads($scope)}");

        return ['files' => $files, 'upload_records' => is_numeric($uploads) ? (int) $uploads : 0];
    }

    public function erase(ErasureScope $scope, int $limit): int
    {
        $disk = Storage::disk(config()->string('media.disk'));
        foreach (self::PLACES as [$table, $column, $time]) {
            /** @var list<object{id: string, media: string}> $rows */
            $rows = $scope->db->select("SELECT x.id, x.{$column}::text AS media FROM {$table} x WHERE {$this->left($scope, $column, $time)} LIMIT ".min($limit, 100));
            if ($rows === []) {
                continue;
            }
            $files = 0;
            foreach ($rows as $row) {
                /** @var list<array<string, mixed>> $items */
                $items = json_decode($row->media, true);
                $files += count($items);
                foreach ($items as $item) {
                    $this->delete($disk, $scope, [$item['storage_key'] ?? null, ...(is_array($item['thumbs'] ?? null) ? array_values($item['thumbs']) : [])]);
                }
            }
            $scope->db->update("UPDATE {$table} SET {$column} = '[]' WHERE tenant_id = '{$scope->tenantId}' AND id = ANY(?::uuid[])", ['{'.implode(',', array_column($rows, 'id')).'}']);

            return $files;
        }

        /** @var list<object{id: string, storage_key: string, used_at: string|null}> $uploads */
        $uploads = $scope->db->select("SELECT x.id, x.storage_key, x.used_at::text AS used_at FROM message_uploads x WHERE {$this->uploads($scope)} LIMIT ".min($limit, 100));
        if ($uploads !== []) {
            $this->delete($disk, $scope, array_column(array_filter($uploads, static fn (object $upload): bool => $upload->used_at === null), 'storage_key'));

            return $scope->db->delete("DELETE FROM message_uploads WHERE tenant_id = '{$scope->tenantId}' AND id = ANY(?::uuid[])", ['{'.implode(',', array_column($uploads, 'id')).'}']);
        }

        return $scope->full() ? $this->strays($disk, $scope) : 0;
    }

    /** A file that was sent counts from the day it was sent: its message may be younger than the erasure reaches. */
    private function uploads(ErasureScope $scope): string
    {
        return "{$scope->tenant('x')} AND {$scope->conversations('x.conversation_id')} AND {$scope->until('coalesce(x.used_at, x.created_at)')}";
    }

    /** What no message points at any more: an upload that was never sent, a thumbnail of a lost row. */
    private function strays(Filesystem $disk, ErasureScope $scope): int
    {
        $folders = [
            ...array_map(static fn (string $id): string => "t/{$scope->tenantId}/conversations/{$id}", $scope->plan['conversations']),
            ...WidgetIntake::foldersOf($scope),
        ];
        $gone = 0;
        foreach ($folders as $folder) {
            /** @var list<string> $files */
            $files = $disk->allFiles($folder);
            $this->delete($disk, $scope, $files);
            $gone += count($files);
        }

        return $gone;
    }

    /** @param list<mixed> $keys */
    private function delete(Filesystem $disk, ErasureScope $scope, array $keys): void
    {
        // Only inside this company's own folder, whatever a row says.
        $keys = array_values(array_filter($keys, static fn (mixed $key): bool => is_string($key) && str_starts_with($key, "t/{$scope->tenantId}/")));
        if ($keys !== [] && ! $disk->delete($keys)) {
            throw new RuntimeException('the file store refused to delete a file.');
        }
    }

    private function left(ErasureScope $scope, string $column, string $time): string
    {
        return "{$scope->tenant('x')} AND {$scope->conversations('x.conversation_id')} AND {$scope->until($time)} AND jsonb_typeof(x.{$column}) = 'array' AND x.{$column} <> '[]'";
    }
}
