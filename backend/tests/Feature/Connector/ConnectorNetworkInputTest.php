<?php

namespace Tests\Feature\Connector;

use App\Exceptions\DomainException;
use App\Models\Connector;
use App\Models\User;
use App\Services\ConnectorRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hostile / malformed input against the network APIs: nothing may 500, leak
 * another network, or let SQL fragments through.
 */
class ConnectorNetworkInputTest extends TestCase
{
    use RefreshDatabase;

    private User $root;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        config(['connectors.otp_required' => false]);
        $svc = app(ConnectorRegistrationService::class);
        $mk = fn (string $n, ?string $code) => $svc->register(array_filter([
            'name' => "Conn {$n}", 'email' => "{$n}@example.test", 'password' => 'password123',
            'phone' => '9811'.str_pad((string) crc32($n) % 1000000, 6, '0', STR_PAD_LEFT), 'invite_code' => $code,
        ]));
        $r = $mk('root', null);
        $mk('kid', $r->referral_code);
        $mk('stranger', null);
        $this->root = User::where('email', 'root@example.test')->firstOrFail();
        $this->stranger = User::where('email', 'stranger@example.test')->firstOrFail();
    }

    public static function hostile(): array
    {
        $paths = ['children', 'search', 'growth', 'performance', 'activity', 'promotions', 'referral', 'journey', 'overview', 'root'];
        $junk = [
            'page=-1', 'page=abc', 'page=999999999999', 'per_page=0', 'per_page=100000', 'per_page[]=1',
            'parent_id=abc', 'parent_id=-5', 'parent_id=99999999999999999999', 'parent_id[]=1',
            'generation=abc', 'generation=-1', 'generation=0', 'months=abc', 'months=-5', 'months=99999', 'months[]=3',
            'designation=99', 'designation=abc', 'status=hacked',
            "search=' OR 1=1 --", 'search=%27%3B%20DROP%20TABLE%20connectors%3B--', 'search='.str_repeat('a', 5000),
            'search[]=x', 'root_id=abc', 'root_id=0', 'root_id=-1',
        ];
        $out = [];
        foreach ($paths as $p) {
            foreach ($junk as $j) {
                $out["{$p}?{$j}"] = [$p, $j];
            }
        }

        return $out;
    }

    public function test_garbage_parameters_never_cause_a_server_error(): void
    {
        $this->actingAs($this->root, 'sanctum');
        $offenders = [];
        $count = 0;
        foreach (self::hostile() as $label => [$path, $qs]) {
            $res = $this->getJson("/api/v1/connectors/network/{$path}?{$qs}");
            $count++;
            if (! in_array($res->getStatusCode(), [200, 403, 404, 422], true)) {
                $offenders[] = "{$label} -> {$res->getStatusCode()} ".substr($res->getContent(), 0, 160);
            }
        }

        $this->assertGreaterThan(200, $count);
        $this->assertSame([], $offenders, implode('
', $offenders));
    }

    public function test_losing_a_unique_race_is_a_422_and_leaves_no_trace(): void
    {
        $code = Connector::where('user_id', $this->root->id)->value('referral_code');
        $before = [Connector::count(), User::count(), (int) Connector::where('user_id', $this->root->id)->value('network_size')];

        try {
            // Same email as the existing "kid" — what the loser of a race sends.
            app(ConnectorRegistrationService::class)->register([
                'name' => 'Dup', 'email' => 'kid@example.test', 'password' => 'password123',
                'phone' => '9999900001', 'invite_code' => $code,
            ]);
            $this->fail('expected a DomainException');
        } catch (DomainException $e) {
            $this->assertSame(422, $e->getCode() ?: 422);
        }

        $this->assertSame($before, [Connector::count(), User::count(), (int) Connector::where('user_id', $this->root->id)->value('network_size')]);
    }

    public function test_sql_in_search_is_treated_as_data_and_tables_survive(): void
    {
        $this->actingAs($this->root, 'sanctum')
            ->getJson('/api/v1/connectors/network/search?search='.urlencode("'; DROP TABLE connectors; --"))
            ->assertOk()->assertJsonPath('data', []);

        $this->assertSame(3, Connector::count());
    }

    public function test_other_networks_stay_invisible_in_every_listing_even_with_filters(): void
    {
        $this->actingAs($this->root, 'sanctum');
        $strangerCode = 'CON'.str_pad((string) $this->stranger->id, 5, '0', STR_PAD_LEFT);

        foreach (['search=stranger', 'search='.$strangerCode, 'generation=1', 'designation=1'] as $qs) {
            $ids = collect($this->getJson("/api/v1/connectors/network/search?{$qs}")->assertOk()->json('data'))->pluck('id')->all();
            $this->assertNotContains($this->stranger->id, $ids, $qs);
        }
        $this->getJson('/api/v1/connectors/network/members/'.$this->stranger->id)->assertNotFound();
        $this->getJson('/api/v1/connectors/network/children?parent_id='.$this->stranger->id)->assertNotFound();
    }

    public function test_admin_endpoints_reject_connectors_and_connector_endpoints_reject_anonymous(): void
    {
        $this->actingAs($this->root, 'sanctum')->getJson('/api/v1/super-admin/network/overview')->assertForbidden();
        $this->getJson('/api/v1/super-admin/network/children')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/connectors/network/overview')->assertUnauthorized();
    }
}
