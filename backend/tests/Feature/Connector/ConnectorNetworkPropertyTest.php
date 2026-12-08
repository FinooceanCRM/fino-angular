<?php

namespace Tests\Feature\Connector;

use App\Models\Connector;
use App\Models\ConnectorPromotion;
use App\Models\Notification;
use App\Services\ConnectorLeadershipService;
use App\Services\ConnectorRegistrationService;
use App\Support\ConnectorTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Randomised oracle test: for many seeded random referral forests, the
 * incrementally-maintained columns must equal a brute-force recomputation,
 * must be a fixed point of `connectors:rebuild-network`, and the history /
 * notification invariants must hold.
 *
 * @group stress
 */
class ConnectorNetworkPropertyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectors.otp_required' => false]);
    }

    /** @return array<int, int|null> userId => parentUserId, in creation order */
    private function growForest(int $seed, int $size, string $shape, int $rootPct = 12): array
    {
        mt_srand($seed);
        $svc = app(ConnectorRegistrationService::class);
        $ids = [];
        $codes = [];
        $parents = [];

        for ($i = 0; $i < $size; $i++) {
            $parent = null;
            if ($ids !== [] && mt_rand(1, 100) > $rootPct) { // by default ~12% new roots
                $parent = match ($shape) {
                    'chain' => end($ids),
                    'wide' => $ids[mt_rand(0, min(3, count($ids) - 1))],
                    'recent' => $ids[mt_rand(max(0, count($ids) - 4), count($ids) - 1)],
                    default => $ids[mt_rand(0, count($ids) - 1)],
                };
            }
            $n = "{$seed}x{$i}";
            $c = $svc->register(array_filter([
                'name' => "P {$n}",
                'email' => "p{$n}@example.test",
                'password' => 'password123',
                'phone' => '97'.str_pad((string) (($seed * 1000 + $i) % 100000000), 8, '0', STR_PAD_LEFT),
                'invite_code' => $parent ? $codes[$parent] : null,
            ]));
            $ids[] = $c->user_id;
            $codes[$c->user_id] = $c->referral_code;
            $parents[$c->user_id] = $parent;
        }

        return $parents;
    }

    /** @param array<int, int|null> $parents @return array{0: array<int,int>, 1: array<int,int>} */
    private function oracle(array $parents): array
    {
        $children = [];
        foreach ($parents as $id => $p) {
            if ($p !== null) {
                $children[$p][] = $id;
            }
        }
        $height = [];
        $size = [];
        $walk = function (int $n) use (&$walk, &$children, &$height, &$size): void {
            $h = 0;
            $s = 0;
            foreach ($children[$n] ?? [] as $c) {
                $walk($c);
                $h = max($h, $height[$c] + 1);
                $s += $size[$c] + 1;
            }
            $height[$n] = $h;
            $size[$n] = $s;
        };
        foreach ($parents as $id => $p) {
            if ($p === null) {
                $walk($id);
            }
        }

        return [$height, $size];
    }

    public static function scenarios(): array
    {
        $out = [];
        foreach (['random', 'chain', 'wide', 'recent'] as $shape) {
            foreach ([1, 2, 3] as $seed) {
                $out["{$shape}-{$seed}"] = [$seed * 7919, $shape === 'chain' ? 30 : 70, $shape];
            }
        }

        return $out;
    }

    /** @dataProvider scenarios */
    public function test_incremental_engine_matches_bruteforce_oracle(int $seed, int $size, string $shape): void
    {
        $parents = $this->growForest($seed, $size, $shape);
        [$height, $sizes] = $this->oracle($parents);

        $rows = Connector::query()->get()->keyBy('user_id');
        $this->assertCount($size, $rows);

        foreach ($parents as $id => $_) {
            $row = $rows[$id];
            $this->assertSame($height[$id], (int) $row->network_depth, "depth of {$id} ({$shape}/{$seed})");
            $this->assertSame($sizes[$id], (int) $row->network_size, "size of {$id}");
            $this->assertSame(min(6, $height[$id] + 1), (int) $row->designation_level, "level of {$id}");

            // network_size must also equal the live CTE downline count
            $this->assertSame($sizes[$id], count(ConnectorTree::downlineIds($id)), "cte size {$id}");
        }

        // History invariants: exactly one row per level reached above 1, unique,
        // contiguous 1->2->...->level, and one promoted-notification each.
        foreach ($parents as $id => $_) {
            $level = (int) $rows[$id]->designation_level;
            $hist = ConnectorPromotion::where('connector_id', $id)->orderBy('new_level')->pluck('new_level')->all();
            $this->assertSame($hist, array_values(array_unique($hist)), "dup history {$id}");
            $this->assertSame($level - 1, count($hist), "history count {$id}");
            $this->assertSame($level > 1 ? range(2, $level) : [], $hist, "contiguous history {$id}");
            $this->assertSame(
                $level - 1,
                Notification::where('user_id', $id)->where('type', 'connector_promoted')->count(),
                "promotion notifications {$id}"
            );
        }

        // Rebuild is a fixed point: nothing drifts.
        $report = app(ConnectorLeadershipService::class)->rebuildAll();
        $this->assertSame(0, $report['updated'], 'rebuild must be a no-op after incremental maintenance');
        $this->assertSame(0, $report['unreachable']);
    }

    public function test_rebuild_repairs_corrupted_counters_and_is_idempotent(): void
    {
        $parents = $this->growForest(4242, 60, 'random');
        [$height, $sizes] = $this->oracle($parents);

        DB::table('connectors')->update(['network_depth' => 0, 'network_size' => 0, 'designation_level' => 1]);

        $first = app(ConnectorLeadershipService::class)->rebuildAll();
        $second = app(ConnectorLeadershipService::class)->rebuildAll();
        $this->assertGreaterThan(0, $first['updated']);
        $this->assertSame(0, $second['updated']);

        foreach (Connector::all() as $row) {
            $this->assertSame($height[$row->user_id], (int) $row->network_depth);
            $this->assertSame($sizes[$row->user_id], (int) $row->network_size);
        }
    }

    public function test_deep_chain_beyond_cte_defaults_keeps_levels_capped(): void
    {
        $parents = $this->growForest(99, 120, 'chain', 0);
        [$height] = $this->oracle($parents);
        $this->assertSame(119, max($height));
        $this->assertSame(6, (int) Connector::max('designation_level'));
        $this->assertSame(0, app(ConnectorLeadershipService::class)->rebuildAll()['updated']);
    }
}
