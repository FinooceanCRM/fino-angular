<?php

namespace App\Services;

use App\Enums\ConnectorDesignation;
use App\Models\Connector;
use App\Models\User;
use App\Support\ConnectorTree;
use Illuminate\Support\Facades\DB;

/**
 * Write side of the leadership network: keeps network_depth, network_size and
 * designation_level correct whenever a connector joins, records promotions
 * and sends the matching notifications.
 *
 * Concurrency / idempotency: every state change is a *conditional* UPDATE
 * (`... WHERE network_depth < ?`, `... WHERE designation_level < ?`) and the
 * affected-row count decides whether anything happened. Two simultaneous
 * registrations therefore converge on MAX(depth) without read-modify-write
 * races, and only the single request that actually moved a level inserts a
 * history row and sends a notification. The unique (connector_id, new_level)
 * key on connector_promotions is the final backstop against duplicates.
 *
 * Business decisions (see docs): every registered connector counts toward the
 * upline regardless of activity/approval status; designations never downgrade.
 */
class ConnectorLeadershipService extends BaseService
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * Call inside the registration transaction, after the new connector row
     * (with its referred_by_connector_id) exists.
     */
    public function onConnectorJoined(Connector $joined): void
    {
        $parentId = $joined->referred_by_connector_id;

        if ($parentId === null) {
            return;
        }

        $joinedName = (string) User::query()->whereKey($joined->user_id)->value('name');
        $ancestors = ConnectorTree::ancestors((int) $joined->user_id);

        if ($ancestors === []) {
            return;
        }

        // Total descendants +1 for every ancestor, in one statement.
        Connector::query()
            ->whereIn('user_id', array_map(static fn ($a): int => (int) $a->user_id, $ancestors))
            ->increment('network_size');

        foreach ($ancestors as $ancestor) {
            $ancestorId = (int) $ancestor->user_id;
            $distance = (int) $ancestor->dist;

            // The direct parent hears about every new team member.
            if ($distance === 1) {
                $this->notifications->notify(
                    $ancestorId,
                    'connector_joined',
                    'A new connector has joined your team.',
                    $joinedName !== '' ? $joinedName.' joined through your referral.' : null,
                    ['link' => '/connector/network'],
                );
            }

            if ((int) $ancestor->network_depth >= $distance) {
                continue; // a deeper branch already covers this generation
            }

            $deepened = Connector::query()
                ->where('user_id', $ancestorId)
                ->where('network_depth', '<', $distance)
                ->update(['network_depth' => $distance]);

            if ($deepened === 0) {
                continue; // a concurrent registration got there first
            }

            $this->notifications->notify(
                $ancestorId,
                'network_generation',
                'Your network has expanded by one generation.',
                'Your network now reaches '.$distance.' '.($distance === 1 ? 'generation' : 'generations').'.',
                ['link' => '/connector/network', 'depth' => $distance],
            );

            $this->promoteIfEligible($ancestorId, $distance, (int) $joined->user_id);
        }
    }

    /**
     * Raise designation_level to match $depth. Returns true only for the
     * caller that actually performed the promotion.
     */
    public function promoteIfEligible(int $connectorUserId, int $depth, ?int $triggeredBy = null): bool
    {
        $target = ConnectorDesignation::levelForDepth($depth);
        $current = (int) Connector::query()->where('user_id', $connectorUserId)->value('designation_level');

        if ($target <= $current) {
            return false;
        }

        $promotedAt = now();

        $moved = Connector::query()
            ->where('user_id', $connectorUserId)
            ->where('designation_level', '<', $target)
            ->update(['designation_level' => $target, 'promoted_at' => $promotedAt]);

        if ($moved === 0) {
            return false;
        }

        // Record every level crossed (a rebuild could skip several at once).
        for ($level = $current + 1; $level <= $target; $level++) {
            $inserted = DB::table('connector_promotions')->insertOrIgnore([
                'connector_id' => $connectorUserId,
                'previous_level' => $level - 1,
                'new_level' => $level,
                'triggered_by_connector_id' => $triggeredBy,
                'promoted_at' => $promotedAt,
                'created_at' => $promotedAt,
                'updated_at' => $promotedAt,
            ]);

            if ($inserted === 1) {
                $label = ConnectorDesignation::from($level)->label();

                $this->notifications->notify(
                    $connectorUserId,
                    'connector_promoted',
                    'Congratulations! You have been promoted to '.$label.'.',
                    'Your network now reaches '.$depth.' '.($depth === 1 ? 'generation' : 'generations').'.',
                    ['link' => '/connector/network', 'level' => $level],
                );
            }
        }

        return true;
    }

    /**
     * Recomputes depth, size and designation for every connector from the
     * referral links alone (backfill for pre-existing data, and a repair tool
     * for drift). Non-destructive: only the derived columns are touched and
     * no promotion history/notifications are fabricated.
     *
     * @return array{connectors: int, updated: int, unreachable: int}
     */
    public function rebuildAll(): array
    {
        $rows = DB::table('connectors')->get(['user_id', 'referred_by_connector_id', 'network_depth', 'network_size', 'designation_level']);

        $children = [];
        $roots = [];
        foreach ($rows as $row) {
            $parent = $row->referred_by_connector_id;
            if ($parent === null) {
                $roots[] = (int) $row->user_id;
            } else {
                $children[(int) $parent][] = (int) $row->user_id;
            }
        }

        // Iterative DFS post-order: height (generations below) and size.
        $height = [];
        $size = [];
        foreach ($roots as $root) {
            $stack = [[$root, false]];
            while ($stack !== []) {
                [$node, $expanded] = array_pop($stack);
                if (! $expanded) {
                    $stack[] = [$node, true];
                    foreach ($children[$node] ?? [] as $child) {
                        $stack[] = [$child, false];
                    }

                    continue;
                }
                $h = 0;
                $s = 0;
                foreach ($children[$node] ?? [] as $child) {
                    $h = max($h, ($height[$child] ?? 0) + 1);
                    $s += ($size[$child] ?? 0) + 1;
                }
                $height[$node] = $h;
                $size[$node] = $s;
            }
        }

        // Collect drifted rows, then write in transactional batches (one commit
        // per row made a 100k-row backfill take minutes). Writes are relative /
        // guarded so a repair run while connectors are registering never undoes
        // a live increment:
        //  - size is applied as a delta against the snapshot, which composes
        //    with concurrent `network_size + 1` updates;
        //  - depth/level are written only if the row is unchanged since the
        //    snapshot (a concurrent change was maintained incrementally).
        $changes = [];
        foreach ($rows as $row) {
            $id = (int) $row->user_id;
            if (! isset($height[$id])) {
                continue; // not reachable from a root: cyclic/corrupt, left untouched
            }

            $level = ConnectorDesignation::levelForDepth($height[$id]);

            if ((int) $row->network_depth !== $height[$id]
                || (int) $row->network_size !== $size[$id]
                || (int) $row->designation_level !== $level) {
                $changes[$id] = [
                    'old_depth' => (int) $row->network_depth,
                    'depth' => $height[$id],
                    'level' => $level,
                    'size_delta' => $size[$id] - (int) $row->network_size,
                ];
            }
        }

        foreach (array_chunk($changes, 1000, true) as $batch) {
            DB::transaction(static function () use ($batch): void {
                foreach ($batch as $id => $c) {
                    if ($c['size_delta'] !== 0) {
                        DB::table('connectors')->where('user_id', $id)->update([
                            'network_size' => DB::raw('network_size + '.(int) $c['size_delta']),
                        ]);
                    }
                    DB::table('connectors')->where('user_id', $id)->where('network_depth', $c['old_depth'])->update([
                        'network_depth' => $c['depth'],
                        'designation_level' => $c['level'],
                    ]);
                }
            });
        }
        $updated = count($changes);

        return [
            'connectors' => $rows->count(),
            'updated' => $updated,
            'unreachable' => $rows->count() - count($height),
        ];
    }
}
