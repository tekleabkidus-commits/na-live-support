<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

/** A hook that is a list of tables, worked off one after the other. */
abstract class TableErasure implements ErasureHook
{
    /** @return list<TableStep> children before the rows they point at */
    abstract protected function steps(ErasureScope $scope): array;

    public function count(ErasureScope $scope): array
    {
        $counts = [];
        foreach ($this->steps($scope) as $step) {
            $count = $scope->db->scalar("SELECT count(*) FROM {$step->table} x WHERE {$scope->tenant('x')} AND ({$step->left})");
            $counts[$step->class] = ($counts[$step->class] ?? 0) + (is_numeric($count) ? (int) $count : 0);
        }

        return $counts;
    }

    public function erase(ErasureScope $scope, int $limit): int
    {
        foreach ($this->steps($scope) as $step) {
            $rows = "SELECT x.{$step->key} FROM {$step->table} x WHERE {$scope->tenant('x')} AND ({$step->left}) LIMIT {$limit}";
            $act = $step->set === null ? "DELETE FROM {$step->table} y" : "UPDATE {$step->table} y SET {$step->set}";
            $done = $scope->db->affectingStatement("{$act} WHERE {$scope->tenant('y')} AND y.{$step->key} IN ({$rows})");
            if ($done > 0) {
                return $done;
            }
        }

        return 0;
    }
}
