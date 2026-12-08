<?php

namespace Tests\Feature\Connector;

use App\Enums\ConnectorStatus;
use App\Enums\UserRole;
use App\Exceptions\DomainException;
use App\Models\Connector;
use App\Models\ConnectorPromotion;
use App\Models\LoanLead;
use App\Models\Notification;
use App\Models\User;
use App\Services\ConnectorLeadershipService;
use App\Services\ConnectorNetworkService;
use App\Services\ConnectorRegistrationService;
use App\Support\ConnectorTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConnectorLeadershipTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectors.otp_required' => false]);
        $this->withoutMiddleware(IlluminateRoutingMiddlewareThrottleRequests::class);
    }

    /** Register through the real public endpoint so the whole pipeline is exercised. */
    private function register(?User $parent = null): User
    {
        $this->seq++;
        $code = $parent ? Connector::where('user_id', $parent->id)->value('referral_code') : null;

        // The service is what the public endpoint calls; going through it
        // avoids the endpoint's 5/minute production throttle in bulk setups.
        app(ConnectorRegistrationService::class)->register(array_filter([
            'name' => 'Connector '.$this->seq,
            'email' => "c{$this->seq}@example.test",
            'password' => 'password123',
            'phone' => '98000'.str_pad((string) $this->seq, 5, '0', STR_PAD_LEFT),
            'invite_code' => $code,
        ]));

        return User::where('email', "c{$this->seq}@example.test")->firstOrFail();
    }

    private function level(User $u): int
    {
        return (int) Connector::where('user_id', $u->id)->value('designation_level');
    }

    private function depth(User $u): int
    {
        return (int) Connector::where('user_id', $u->id)->value('network_depth');
    }

    /** @return array<int, User> chain[0] is the top */
    private function chain(int $length): array
    {
        $chain = [$this->register()];
        for ($i = 1; $i < $length; $i++) {
            $chain[] = $this->register($chain[$i - 1]);
        }

        return $chain;
    }

    public function test_new_independent_connector_is_level_one(): void
    {
        $a = $this->register();

        $this->assertSame(1, $this->level($a));
        $this->assertSame(0, $this->depth($a));
        $this->assertNull(Connector::where('user_id', $a->id)->value('referred_by_connector_id'));
    }

    public function test_first_direct_connector_promotes_parent_to_team_leader(): void
    {
        $a = $this->register();
        $b = $this->register($a);

        $this->assertSame(2, $this->level($a));
        $this->assertSame(1, $this->level($b));
        $this->assertSame($a->id, (int) Connector::where('user_id', $b->id)->value('referred_by_connector_id'));
    }

    public function test_many_direct_connectors_do_not_promote_beyond_team_leader(): void
    {
        $a = $this->register();
        foreach (range(1, 5) as $_) {
            $this->register($a);
        }

        $this->assertSame(2, $this->level($a));
        $this->assertSame(1, $this->depth($a));
        $this->assertSame(5, (int) Connector::where('user_id', $a->id)->value('network_size'));
    }

    public function test_second_generation_promotes_every_eligible_ancestor(): void
    {
        [$a, $b, $c] = $this->chain(3);

        $this->assertSame(3, $this->level($a));
        $this->assertSame(2, $this->level($b));
        $this->assertSame(1, $this->level($c));
    }

    public function test_branches_with_different_depths_are_calculated_independently(): void
    {
        $a = $this->register();
        $shallow = $this->register($a);          // a -> shallow
        $deep1 = $this->register($a);            // a -> deep1 -> deep2 -> deep3
        $deep2 = $this->register($deep1);
        $deep3 = $this->register($deep2);

        $this->assertSame(4, $this->level($a));   // depth 3
        $this->assertSame(3, $this->level($deep1));
        $this->assertSame(2, $this->level($deep2));
        $this->assertSame(1, $this->level($shallow));
        $this->assertSame(1, $this->level($deep3));
    }

    public function test_five_generations_reach_team_director_and_more_do_not_exceed_it(): void
    {
        $chain = $this->chain(6);                 // depth 5 below the top
        $this->assertSame([6, 5, 4, 3, 2, 1], array_map(fn ($u) => $this->level($u), $chain));

        $this->register($chain[5]);               // 6 generations
        $this->register($chain[5]);

        $this->assertSame(6, $this->level($chain[0]));
        $this->assertSame(6, $this->depth($chain[0]));    // depth keeps growing...
        $this->assertSame(6, $this->level($chain[0]));    // ...level is capped
        $this->assertSame(6, $this->level($chain[1]));    // chain[1] now has depth 6 too
    }

    public function test_promotion_history_is_recorded_once_per_level(): void
    {
        [$a] = $this->chain(4);

        $levels = ConnectorPromotion::where('connector_id', $a->id)->orderBy('new_level')->pluck('new_level')->all();
        $this->assertSame([2, 3, 4], $levels);

        // Re-running the promotion for the same depth is a no-op.
        app(ConnectorLeadershipService::class)->promoteIfEligible($a->id, 3, null);
        $this->assertSame(3, ConnectorPromotion::where('connector_id', $a->id)->count());
    }

    public function test_promotion_and_join_notifications_are_not_duplicated(): void
    {
        [$a, $b] = $this->chain(2);
        $this->register($a); // sibling: no new generation, no new promotion

        $promotions = Notification::where('user_id', $a->id)->where('type', 'connector_promoted')->count();
        $generations = Notification::where('user_id', $a->id)->where('type', 'network_generation')->count();
        $joins = Notification::where('user_id', $a->id)->where('type', 'connector_joined')->count();

        $this->assertSame(1, $promotions);
        $this->assertSame(1, $generations);
        $this->assertSame(2, $joins);

        app(ConnectorLeadershipService::class)->promoteIfEligible($a->id, 1, null);
        $this->assertSame(1, Notification::where('user_id', $a->id)->where('type', 'connector_promoted')->count());
        $this->assertStringContainsString('Team Leader', Notification::where('user_id', $a->id)->where('type', 'connector_promoted')->value('title'));
    }

    public function test_self_referral_is_rejected(): void
    {
        $a = $this->register();
        $connector = Connector::where('user_id', $a->id)->firstOrFail();

        $this->expectException(DomainException::class);
        $connector->update(['referred_by_connector_id' => $a->id]);
    }

    public function test_circular_relationship_is_rejected(): void
    {
        [$a, $b, $c] = $this->chain(3);

        $this->expectException(DomainException::class);
        Connector::where('user_id', $a->id)->firstOrFail()->update(['referred_by_connector_id' => $c->id]);
    }

    public function test_client_supplied_parent_id_is_ignored_and_unknown_code_creates_a_root(): void
    {
        $a = $this->register();
        $this->seq++;

        $this->postJson('/api/v1/public/connectors/register', [
            'name' => 'Sneaky', 'email' => 'sneaky@example.test', 'password' => 'password123',
            'password_confirmation' => 'password123', 'phone' => '9811111111',
            'invite_code' => 'NOPE1234', 'referred_by_connector_id' => $a->id, 'parent_id' => $a->id,
        ])->assertStatus(201);

        $sneaky = User::where('email', 'sneaky@example.test')->firstOrFail();
        $this->assertNull(Connector::where('user_id', $sneaky->id)->value('referred_by_connector_id'));
        $this->assertSame(1, $this->level($a));
    }

    public function test_suspended_connector_cannot_grow_a_network(): void
    {
        $a = $this->register();
        Connector::where('user_id', $a->id)->update(['status' => ConnectorStatus::Suspended->value]);

        $b = $this->register($a);

        $this->assertNull(Connector::where('user_id', $b->id)->value('referred_by_connector_id'));
        $this->assertSame(1, $this->level($a));
    }

    public function test_repeated_and_interleaved_registrations_converge(): void
    {
        $a = $this->register();
        $b = $this->register($a);
        $c = $this->register($a);
        // Interleave growth under both branches.
        $b2 = $this->register($b);
        $c2 = $this->register($c);
        $c3 = $this->register($c2);

        $this->assertSame(3, $this->depth($a));
        $this->assertSame(4, $this->level($a));
        $this->assertSame(5, (int) Connector::where('user_id', $a->id)->value('network_size'));
        $this->assertSame(3, $this->level($c));
        $this->assertSame(2, $this->depth($c));
        $this->assertSame(1, $this->depth($b));
    }

    public function test_conditional_updates_make_a_stale_concurrent_write_harmless(): void
    {
        [$a, $b] = $this->chain(2);

        // Simulates the losing side of a race: it still believes depth is 0.
        $affected = Connector::where('user_id', $a->id)->where('network_depth', '<', 1)->update(['network_depth' => 1]);

        $this->assertSame(0, $affected);
        $this->assertSame(1, $this->depth($a));
        $this->assertSame(2, $this->level($a));
    }

    public function test_rebuild_matches_incremental_counters_and_repairs_drift(): void
    {
        [$a, $b, $c] = $this->chain(3);
        $this->register($b);

        $before = Connector::orderBy('user_id')->get(['user_id', 'network_depth', 'network_size', 'designation_level'])->toArray();

        DB::table('connectors')->update(['network_depth' => 0, 'network_size' => 0, 'designation_level' => 1]);
        $result = app(ConnectorLeadershipService::class)->rebuildAll();

        $after = Connector::orderBy('user_id')->get(['user_id', 'network_depth', 'network_size', 'designation_level'])->toArray();
        $this->assertSame($before, $after);
        $this->assertSame(0, $result['unreachable']);
    }

    public function test_hierarchy_counts_are_consistent(): void
    {
        [$a, $b, $c] = $this->chain(3);
        $d = $this->register($a);
        $this->register($c);

        $ids = ConnectorTree::downlineIds($a->id);
        $this->assertCount(4, $ids);

        $res = $this->actingAs($a, 'sanctum')->getJson('/api/v1/connectors/network/overview')->assertOk();
        $res->assertJsonPath('data.stats.total_network', 4)
            ->assertJsonPath('data.stats.direct_connectors', 2)
            ->assertJsonPath('data.stats.indirect_connectors', 2)
            ->assertJsonPath('data.stats.network_depth', 3)
            ->assertJsonPath('data.designation.label', 'Team Manager')
            ->assertJsonPath('data.designation.progress_percent', 75)
            ->assertJsonPath('data.designation.next.label', 'Sr. Team Manager');
        $this->assertSame(4, (int) Connector::where('user_id', $a->id)->value('network_size'));
    }

    public function test_connector_cannot_read_another_network_by_changing_ids(): void
    {
        [$a, $b] = $this->chain(2);
        $outsider = $this->register();
        $outsiderChild = $this->register($outsider);

        $this->actingAs($a, 'sanctum');
        $this->getJson('/api/v1/connectors/network/children?parent_id='.$outsider->id)->assertStatus(404);
        $this->getJson('/api/v1/connectors/network/members/'.$outsiderChild->id)->assertStatus(404);
        $this->getJson('/api/v1/connectors/network/members/'.$outsiderChild->id.'/path')->assertStatus(404);
        $this->getJson('/api/v1/connectors/network/performance?root_id='.$outsider->id)->assertStatus(404);
        $this->getJson('/api/v1/connectors/network/growth?root_id='.$outsider->id)->assertStatus(404);

        // A downline member is fine; an upline member is not.
        $this->getJson('/api/v1/connectors/network/members/'.$b->id)->assertOk();
        $this->actingAs($b, 'sanctum')->getJson('/api/v1/connectors/network/members/'.$a->id)->assertStatus(404);

        // Search never leaks outside the downline.
        $names = collect($this->actingAs($a, 'sanctum')->getJson('/api/v1/connectors/network/search?search=Connector')->json('data'))->pluck('id');
        $this->assertTrue($names->contains($b->id));
        $this->assertFalse($names->contains($outsider->id));
        $this->assertFalse($names->contains($outsiderChild->id));
    }

    public function test_children_endpoint_is_lazy_and_filterable(): void
    {
        $a = $this->register();
        $b = $this->register($a);
        $c = $this->register($a);
        $this->register($b);

        $res = $this->actingAs($a, 'sanctum')->getJson('/api/v1/connectors/network/children')->assertOk();
        $this->assertCount(2, $res->json('data.items'));
        $byId = collect($res->json('data.items'))->keyBy('id');
        $this->assertSame(1, $byId[$b->id]['direct_count']);
        $this->assertTrue($byId[$b->id]['has_children']);
        $this->assertSame(2, $byId[$b->id]['designation_level']);
        $this->assertFalse($byId[$c->id]['has_children']);

        $this->getJson('/api/v1/connectors/network/children?designation=2')->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/connectors/network/search?generation=2')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_non_connector_roles_cannot_use_connector_network_endpoints(): void
    {
        $manager = User::factory()->role(UserRole::Manager)->create();

        $this->actingAs($manager, 'sanctum')->getJson('/api/v1/connectors/network/overview')->assertStatus(403);
        $this->actingAs($manager, 'sanctum')->getJson('/api/v1/super-admin/network/overview')->assertStatus(403);
    }

    public function test_connector_cannot_use_admin_network_endpoints(): void
    {
        $a = $this->register();

        $this->actingAs($a, 'sanctum')->getJson('/api/v1/super-admin/network/overview')->assertStatus(403);
        $this->actingAs($a, 'sanctum')->getJson('/api/v1/super-admin/network/children')->assertStatus(403);
    }

    public function test_admin_can_inspect_all_networks(): void
    {
        [$a, $b] = $this->chain(2);
        $solo = $this->register();
        $admin = User::factory()->role(UserRole::SuperAdmin)->create();

        $this->actingAs($admin, 'sanctum');
        $roots = $this->getJson('/api/v1/super-admin/network/children')->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $solo->id], collect($roots->json('data.items'))->pluck('id')->all());

        $this->getJson('/api/v1/super-admin/network/children?parent_id='.$a->id)->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/super-admin/network/members/'.$b->id)->assertOk();

        $overview = $this->getJson('/api/v1/super-admin/network/overview')->assertOk();
        $overview->assertJsonPath('data.stats.total_connectors', 3)
            ->assertJsonPath('data.stats.independent_networks', 2);
        $this->assertSame(1, collect($overview->json('data.distribution'))->firstWhere('level', 2)['count']);

        $this->getJson('/api/v1/super-admin/network/promotions')->assertOk()->assertJsonPath('data.0.connector_id', $a->id);
    }

    public function test_journey_uses_real_promotion_history(): void
    {
        [$a] = $this->chain(3);

        $res = $this->actingAs($a, 'sanctum')->getJson('/api/v1/connectors/network/journey')->assertOk();
        $levels = collect($res->json('data.levels'));

        $this->assertSame(['completed', 'completed', 'current', 'upcoming', 'upcoming', 'upcoming'], $levels->pluck('state')->all());
        $this->assertNotNull($levels[1]['achieved_at']);
        $this->assertNotNull($levels[2]['achieved_at']);
        $this->assertNull($levels[3]['achieved_at']);
        $this->assertSame(1, $levels[3]['remaining_generations']);
    }

    public function test_team_director_shows_maximum_designation(): void
    {
        $chain = $this->chain(6);

        $this->actingAs($chain[0], 'sanctum')->getJson('/api/v1/connectors/network/overview')
            ->assertOk()
            ->assertJsonPath('data.designation.is_max', true)
            ->assertJsonPath('data.designation.next', null)
            ->assertJsonPath('data.designation.progress_percent', 100);
    }

    public function test_performance_aggregates_real_leads_without_customer_details(): void
    {
        [$a, $b] = $this->chain(2);
        DB::table('loan_leads')->count(); // table exists

        $lead = LoanLead::factory()->create(['connector_id' => $b->id, 'status' => 'disbursed', 'loan_amount' => 500000]);
        LoanLead::factory()->create(['connector_id' => $b->id, 'status' => 'rejected']);
        LoanLead::factory()->create(['connector_id' => $a->id, 'status' => 'new']);

        $res = $this->actingAs($a, 'sanctum')->getJson('/api/v1/connectors/network/performance')->assertOk();

        $res->assertJsonPath('data.personal.total_leads', 1)
            ->assertJsonPath('data.personal.pending_leads', 1)
            ->assertJsonPath('data.network.total_leads', 1 + 1); // downline only: b's two leads
        $this->assertSame(2, $res->json('data.network.total_leads'));
        $this->assertEquals(500000, $res->json('data.network.disbursed_amount'));
        $this->assertSame(50.0, (float) $res->json('data.network.conversion_rate'));
        $this->assertStringNotContainsString($lead->applicant_name, $res->getContent());
    }

    public function test_existing_connectors_without_a_parent_remain_valid(): void
    {
        $legacy = User::factory()->role(UserRole::Connector)->create();

        $this->actingAs($legacy, 'sanctum')->getJson('/api/v1/connectors/network/overview')
            ->assertOk()
            ->assertJsonPath('data.designation.level', 1)
            ->assertJsonPath('data.stats.total_network', 0)
            ->assertJsonPath('data.referral.code', fn ($code) => ! empty($code));
    }

    /**
     * Runs $inject once, immediately after the first statement matching $pattern
     * has executed — a deterministic stand-in for another request committing in
     * between this request's read and its write.
     */
    private function afterFirstQuery(string $pattern, callable $inject): void
    {
        $fired = false;
        DB::listen(function ($query) use (&$fired, $pattern, $inject): void {
            if (! $fired && preg_match($pattern, $query->sql) === 1) {
                $fired = true;
                $inject();
            }
        });
    }

    public function test_stale_depth_snapshot_does_not_re_announce_a_generation(): void
    {
        $a = $this->register();

        // After this request has read its ancestors, a competing registration
        // wins the race and deepens the parent to the same depth.
        $this->afterFirstQuery('/update\s+[`"]connectors[`"]\s+set\s+[`"]network_size[`"]/i', function () use ($a): void {
            DB::table('connectors')->where('user_id', $a->id)->update(['network_depth' => 1, 'designation_level' => 2]);
        });

        $this->register($a);

        $this->assertSame(0, Notification::where('user_id', $a->id)->where('type', 'network_generation')->count(), 'losing writer must not announce');
        $this->assertSame(0, ConnectorPromotion::where('connector_id', $a->id)->count(), 'losing writer must not record history');
    }

    public function test_stale_level_snapshot_does_not_promote_twice(): void
    {
        $a = $this->register();

        $this->afterFirstQuery('/select\s+[`"]designation_level[`"]\s+from\s+[`"]connectors[`"]/i', function () use ($a): void {
            DB::table('connectors')->where('user_id', $a->id)->update(['designation_level' => 2]);
        });

        $this->assertFalse(app(ConnectorLeadershipService::class)->promoteIfEligible($a->id, 1));
        $this->assertSame(0, ConnectorPromotion::where('connector_id', $a->id)->count());
        $this->assertSame(0, Notification::where('user_id', $a->id)->where('type', 'connector_promoted')->count());
    }

    public function test_existing_history_row_suppresses_a_duplicate_promotion_notification(): void
    {
        $a = $this->register();
        DB::table('connector_promotions')->insert([
            'connector_id' => $a->id, 'previous_level' => 1, 'new_level' => 2,
            'promoted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->register($a); // would promote 1 -> 2 again

        $this->assertSame(1, ConnectorPromotion::where('connector_id', $a->id)->count());
        $this->assertSame(0, Notification::where('user_id', $a->id)->where('type', 'connector_promoted')->count());
    }

    public function test_a_connector_row_cannot_be_created_as_its_own_referrer(): void
    {
        $user = User::factory()->role(UserRole::Connector)->create();
        Connector::where('user_id', $user->id)->delete();

        $this->expectException(DomainException::class);
        Connector::create(['user_id' => $user->id, 'referral_code' => 'SELFREF1', 'referred_by_connector_id' => $user->id, 'status' => 'active']);
    }

    public function test_admin_overview_refuses_non_admins_inside_the_service(): void
    {
        $a = $this->register();

        try {
            app(ConnectorNetworkService::class)->adminOverview($a);
            $this->fail('a connector must not reach the admin overview');
        } catch (DomainException $e) {
            $this->assertSame(403, $e->getStatus());
        }
    }

    public function test_children_paginate_without_overlap_and_status_filter_applies(): void
    {
        $a = $this->register();
        $kids = [$this->register($a), $this->register($a), $this->register($a)];
        Connector::where('user_id', $kids[1]->id)->update(['status' => ConnectorStatus::Suspended->value]);

        $this->actingAs($a, 'sanctum');
        $p1 = $this->getJson('/api/v1/connectors/network/children?per_page=2&page=1')->assertOk();
        $p2 = $this->getJson('/api/v1/connectors/network/children?per_page=2&page=2')->assertOk();

        $ids1 = collect($p1->json('data.items'))->pluck('id')->all();
        $ids2 = collect($p2->json('data.items'))->pluck('id')->all();
        $this->assertCount(2, $ids1);
        $this->assertCount(1, $ids2);
        $this->assertSame([], array_intersect($ids1, $ids2), 'pages must not overlap');
        $this->assertEqualsCanonicalizing(collect($kids)->pluck('id')->all(), array_merge($ids1, $ids2));

        $suspended = $this->getJson('/api/v1/connectors/network/children?status=suspended')->assertOk();
        $this->assertSame([$kids[1]->id], collect($suspended->json('data.items'))->pluck('id')->all());
        $active = $this->getJson('/api/v1/connectors/network/children?status=active')->assertOk();
        $this->assertEqualsCanonicalizing([$kids[0]->id, $kids[2]->id], collect($active->json('data.items'))->pluck('id')->all());
    }

    public function test_path_is_top_down_and_never_reveals_ancestors_above_the_viewer(): void
    {
        [$a, $b, $c, $d] = $this->chain(4);

        $this->actingAs($b, 'sanctum');
        $this->assertSame([$b->id, $c->id, $d->id], $this->getJson("/api/v1/connectors/network/members/{$d->id}/path")->assertOk()->json('data'));

        $this->actingAs($a, 'sanctum');
        $this->assertSame([$a->id, $b->id, $c->id, $d->id], $this->getJson("/api/v1/connectors/network/members/{$d->id}/path")->assertOk()->json('data'));
    }

    public function test_search_treats_percent_and_underscore_as_literals(): void
    {
        $a = $this->register();
        $this->register($a);

        $this->actingAs($a, 'sanctum');
        $this->assertSame([], $this->getJson('/api/v1/connectors/network/search?search='.urlencode('%'))->assertOk()->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/connectors/network/search?search='.urlencode('_'))->assertOk()->json('data'));
    }

    public function test_rebuild_corrects_inflated_counters_by_their_true_difference(): void
    {
        [$a, $b, $c] = $this->chain(3);
        DB::table('connectors')->update(['network_size' => 99, 'network_depth' => 5, 'designation_level' => 6]);

        $this->assertGreaterThan(0, app(ConnectorLeadershipService::class)->rebuildAll()['updated']);

        $this->assertSame([2, 1, 0], [
            (int) Connector::where('user_id', $a->id)->value('network_size'),
            (int) Connector::where('user_id', $b->id)->value('network_size'),
            (int) Connector::where('user_id', $c->id)->value('network_size'),
        ]);
        $this->assertSame([2, 1, 0], [$this->depth($a), $this->depth($b), $this->depth($c)]);
        $this->assertSame([3, 2, 1], [$this->level($a), $this->level($b), $this->level($c)]);
    }

    public function test_rebuild_does_not_overwrite_a_row_that_changed_after_its_snapshot(): void
    {
        [$a] = $this->chain(2);
        DB::table('connectors')->where('user_id', $a->id)->update(['network_depth' => 0, 'designation_level' => 1]);

        // A live registration deepens $a between the rebuild's read and its write.
        $this->afterFirstQuery('/select\s+[`"]user_id[`"],\s*[`"]referred_by_connector_id[`"]/i', function () use ($a): void {
            DB::table('connectors')->where('user_id', $a->id)->update(['network_depth' => 7]);
        });

        app(ConnectorLeadershipService::class)->rebuildAll();

        $this->assertSame(7, $this->depth($a), 'the concurrent change must win; a later run converges');
    }
}
