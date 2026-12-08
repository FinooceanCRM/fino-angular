<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Hierarchy traversal over connectors.referred_by_connector_id using
 * recursive CTEs (MySQL 8, MariaDB 10.2+, SQLite 3.8+). One query per
 * traversal regardless of depth, so unlimited generations never means N+1.
 *
 * All ids are users.id (the project's connector key).
 */
class ConnectorTree
{
    /** Hard stop so corrupt (cyclic) data can never recurse forever. */
    private const MAX_RECURSION = 100000;

    private static bool $prepared = false;

    private static function prepare(): void
    {
        if (self::$prepared) {
            return;
        }

        self::$prepared = true;

        if (DB::getDriverName() === 'mysql') {
            $version = (string) (DB::selectOne('select version() as v')->v ?? '');
            if (! str_contains(strtolower($version), 'mariadb')) {
                // MySQL caps recursion at 1000 by default; the network is unbounded.
                DB::statement('SET SESSION cte_max_recursion_depth = '.self::MAX_RECURSION);
            }
        }
    }

    /**
     * Ancestors of $userId, nearest first. `dist` = generations between the
     * ancestor and $userId (parent = 1).
     *
     * @return array<int, object{user_id: int, dist: int, network_depth: int, designation_level: int}>
     */
    public static function ancestors(int $userId): array
    {
        self::prepare();

        return DB::select(
            'WITH RECURSIVE up(user_id, parent_id, dist) AS (
                SELECT c.user_id, c.referred_by_connector_id, 1
                  FROM connectors c
                 WHERE c.user_id = (SELECT referred_by_connector_id FROM connectors WHERE user_id = ?)
                UNION ALL
                SELECT c.user_id, c.referred_by_connector_id, up.dist + 1
                  FROM connectors c JOIN up ON c.user_id = up.parent_id
                 WHERE up.dist < '.self::MAX_RECURSION.'
             )
             SELECT up.user_id, up.dist, c.network_depth, c.designation_level
               FROM up JOIN connectors c ON c.user_id = up.user_id
              ORDER BY up.dist',
            [$userId],
        );
    }

    /**
     * Ancestor ids (nearest first) of a *prospective* parent chain, i.e.
     * $parentId itself followed by its own ancestors. Used to detect cycles.
     *
     * @return array<int, int>
     */
    public static function chainFrom(int $parentId): array
    {
        self::prepare();

        $rows = DB::select(
            'WITH RECURSIVE up(user_id, parent_id, dist) AS (
                SELECT user_id, referred_by_connector_id, 0 FROM connectors WHERE user_id = ?
                UNION ALL
                SELECT c.user_id, c.referred_by_connector_id, up.dist + 1
                  FROM connectors c JOIN up ON c.user_id = up.parent_id
                 WHERE up.dist < '.self::MAX_RECURSION.'
             )
             SELECT user_id FROM up ORDER BY dist',
            [$parentId],
        );

        return array_map(static fn ($r): int => (int) $r->user_id, $rows);
    }

    /** Is $descendantId somewhere below $rootId (not equal to it)? */
    public static function isDescendant(int $rootId, int $descendantId): bool
    {
        if ($rootId === $descendantId) {
            return false;
        }

        $parent = DB::table('connectors')->where('user_id', $descendantId)->value('referred_by_connector_id');

        if ($parent === null) {
            return false;
        }

        return in_array($rootId, self::chainFrom((int) $parent), true);
    }

    /**
     * SQL fragment + bindings that define a CTE `downline(user_id, depth)` of
     * every descendant of $rootId, depth 1 = direct. Callers append their own
     * SELECT, e.g. `self::downlineCte($id)['sql'].' SELECT ... FROM downline d ...'`.
     *
     * @return array{sql: string, bindings: array<int, int>}
     */
    public static function downlineCte(int $rootId): array
    {
        self::prepare();

        return [
            'sql' => 'WITH RECURSIVE downline(user_id, depth) AS (
                SELECT c.user_id, 1 FROM connectors c WHERE c.referred_by_connector_id = ?
                UNION ALL
                SELECT c.user_id, d.depth + 1
                  FROM connectors c JOIN downline d ON c.referred_by_connector_id = d.user_id
                 WHERE d.depth < '.self::MAX_RECURSION.'
             )',
            'bindings' => [$rootId],
        ];
    }

    /** Descendant user ids of $rootId, optionally capped to a generation range. */
    public static function downlineIds(int $rootId): array
    {
        $cte = self::downlineCte($rootId);

        return array_map(
            static fn ($r): int => (int) $r->user_id,
            DB::select($cte['sql'].' SELECT user_id FROM downline', $cte['bindings']),
        );
    }
}
