<?php

namespace App\Services;

use App\Enums\ConnectorDesignation;
use App\Enums\ConnectorStatus;
use App\Enums\LeadStatus;
use App\Enums\UserRole;
use App\Exceptions\DomainException;
use App\Models\Connector;
use App\Models\ConnectorPromotion;
use App\Models\User;
use App\Support\ConnectorTree;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read side of the leadership network. Every method takes the authenticated
 * viewer and enforces scope here (not in the controller or the frontend):
 *  - a connector may only see themselves and their own downline;
 *  - a super admin may see every connector.
 * Ids are users.id. Heavy lifting is one recursive-CTE query per call.
 */
class ConnectorNetworkService extends BaseService
{
    private const PENDING_STATUSES = ['new', 'assigned', 'in_progress', 'documents_pending', 'under_review'];

    public function __construct(private readonly ConnectorService $connectors) {}

    public static function connectorCode(int $userId): string
    {
        return 'CON'.str_pad((string) $userId, 5, '0', STR_PAD_LEFT);
    }

    // ------------------------------------------------------------------ scope

    private function isAdmin(User $viewer): bool
    {
        return $viewer->hasRole(UserRole::SuperAdmin);
    }

    /** The viewer's own connector row (auto-provisioned like the profile endpoint). */
    private function ownConnector(User $viewer): Connector
    {
        if (! $viewer->hasRole(UserRole::Connector)) {
            throw new DomainException('This resource is only available to connectors.', 403);
        }

        return $this->connectors->profileFor($viewer);
    }

    /**
     * Throws unless $nodeId is the viewer or inside their downline (any
     * connector for admins). 404 rather than 403 so ids elsewhere in the
     * system cannot be probed.
     */
    private function assertCanView(User $viewer, int $nodeId): void
    {
        if ($this->isAdmin($viewer)) {
            if (! Connector::query()->where('user_id', $nodeId)->exists()) {
                throw new DomainException('Connector not found.', 404);
            }

            return;
        }

        $own = $this->ownConnector($viewer);

        if ((int) $own->user_id !== $nodeId && ! ConnectorTree::isDescendant((int) $own->user_id, $nodeId)) {
            throw new DomainException('Connector not found in your network.', 404);
        }
    }

    // ------------------------------------------------------------- query bits

    /** connectors c + users u restricted to $rootId's downline, exposing dl.depth (1 = direct). */
    private function downlineQuery(int $rootId): Builder
    {
        $cte = ConnectorTree::downlineCte($rootId);

        return DB::table('connectors as c')
            ->join('users as u', 'u.id', '=', 'c.user_id')
            ->join(DB::raw('('.$cte['sql'].' SELECT user_id, depth FROM downline) as dl'), 'dl.user_id', '=', 'c.user_id')
            ->addBinding($cte['bindings'], 'join');
    }

    /** @return array<int, mixed> */
    private function nodeColumns(): array
    {
        return [
            'c.user_id', 'c.status', 'c.designation_level', 'c.network_depth', 'c.network_size',
            'c.joined_at', 'c.created_at', 'c.referred_by_connector_id', 'c.referral_code',
            'u.name', 'u.email', 'u.phone',
            DB::raw('(SELECT COUNT(*) FROM connectors k WHERE k.referred_by_connector_id = c.user_id) AS direct_count'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nodePayload(object $row, ?int $generation = null): array
    {
        $designation = ConnectorDesignation::tryFrom((int) $row->designation_level) ?? ConnectorDesignation::Connector;
        $joined = $row->joined_at ?? $row->created_at;

        return [
            'id' => (int) $row->user_id,
            'connector_code' => self::connectorCode((int) $row->user_id),
            'name' => $row->name,
            'status' => $row->status,
            'is_active' => $row->status === ConnectorStatus::Active->value,
            'designation_level' => $designation->value,
            'designation' => $designation->label(),
            'network_depth' => (int) $row->network_depth,
            'direct_count' => (int) $row->direct_count,
            'network_size' => (int) $row->network_size,
            'parent_id' => $row->referred_by_connector_id !== null ? (int) $row->referred_by_connector_id : null,
            'generation' => $generation ?? (isset($row->depth) ? (int) $row->depth : null),
            'joined_at' => $joined ? CarbonImmutable::parse($joined)->toIso8601String() : null,
            'has_children' => (int) $row->direct_count > 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyNodeFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['status'])) {
            $query->where('c.status', (string) $filters['status']);
        }

        if (! empty($filters['designation'])) {
            $query->where('c.designation_level', (int) $filters['designation']);
        }

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
            $idFromCode = preg_match('/^(?:CON)?0*(\d+)$/i', $term, $m) ? (int) $m[1] : null;

            $query->where(function ($q) use ($like, $idFromCode): void {
                $q->where('u.name', 'like', $like)->orWhere('u.email', 'like', $like);
                if ($idFromCode !== null) {
                    $q->orWhere('c.user_id', $idFromCode);
                }
            });
        }
    }

    /**
     * @return array<string, int>
     */
    private function pageMeta(int $page, int $perPage, int $total): array
    {
        return ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))];
    }

    // ---------------------------------------------------------------- designation

    /**
     * @return array<string, mixed>
     */
    public function designationBlock(Connector $connector): array
    {
        $designation = $connector->designation();
        $depth = (int) $connector->network_depth;
        $next = $designation->next();
        $progress = $next === null ? 100 : (int) min(100, floor(($depth / max(1, $next->requiredDepth())) * 100));
        $remaining = $next === null ? 0 : max(0, $next->requiredDepth() - $depth);

        $generations = $depth === 1 ? '1 generation' : $depth.' generations';
        $message = $next === null
            ? 'You have reached the highest leadership designation. Your network has '.$generations.'.'
            : 'Your network has reached '.$generations.'. Develop '.($remaining === 1 ? 'one more generation' : $remaining.' more generations').' to become a '.$next->label().'.';

        return [
            'level' => $designation->value,
            'label' => $designation->label(),
            'max_level' => ConnectorDesignation::MAX_LEVEL,
            'network_depth' => $depth,
            'next' => $next ? ['level' => $next->value, 'label' => $next->label(), 'required_depth' => $next->requiredDepth()] : null,
            'progress_percent' => $progress,
            'remaining_generations' => $remaining,
            'is_max' => $next === null,
            'message' => $message,
            'promoted_at' => $connector->promoted_at?->toIso8601String(),
        ];
    }

    // ------------------------------------------------------------------ overview

    /**
     * @return array<string, mixed>
     */
    public function overview(User $viewer): array
    {
        $own = $this->ownConnector($viewer);
        $rootId = (int) $own->user_id;

        $direct = Connector::query()->where('referred_by_connector_id', $rootId)->count();
        $monthStart = now()->toImmutable()->startOfMonth()->format('Y-m-d H:i:s');

        $stats = $this->downlineQuery($rootId)->selectRaw(
            'SUM(CASE WHEN c.status = ? THEN 1 ELSE 0 END) AS active,
             SUM(CASE WHEN COALESCE(c.joined_at, c.created_at) >= ? THEN 1 ELSE 0 END) AS new_this_month,
             COUNT(*) AS counted',
            [ConnectorStatus::Active->value, $monthStart],
        )->first();

        $total = (int) ($stats->counted ?? 0);
        $newThisMonth = (int) ($stats->new_this_month ?? 0);
        $baseline = $total - $newThisMonth;

        return [
            'connector' => [
                'id' => $rootId,
                'connector_code' => self::connectorCode($rootId),
                'name' => $viewer->name,
                'status' => $own->status instanceof ConnectorStatus ? $own->status->value : (string) $own->status,
                'joined_at' => ($own->joined_at ?? $own->created_at)?->toIso8601String(),
            ],
            'designation' => $this->designationBlock($own),
            'stats' => [
                'total_network' => $total,
                'direct_connectors' => $direct,
                'indirect_connectors' => max(0, $total - $direct),
                'active_connectors' => (int) ($stats->active ?? 0),
                'network_depth' => (int) $own->network_depth,
                'new_this_month' => $newThisMonth,
                'growth_percent' => $baseline > 0 ? round(($newThisMonth / $baseline) * 100, 1) : null,
            ],
            'referral' => $this->referralFor($own),
        ];
    }

    // ------------------------------------------------------------------ referral

    /**
     * @return array<string, mixed>
     */
    public function referral(User $viewer): array
    {
        return $this->referralFor($this->ownConnector($viewer), true);
    }

    /**
     * @return array<string, mixed>
     */
    private function referralFor(Connector $own, bool $withRecent = false): array
    {
        if (blank($own->referral_code)) {
            $own->forceFill(['referral_code' => $this->uniqueCode()])->save();
        }

        $base = [
            'code' => $own->referral_code,
            'link' => rtrim((string) config('app.frontend_url'), '/').'/join-connector/'.$own->referral_code,
        ];

        if (! $withRecent) {
            return $base;
        }

        $byStatus = Connector::query()
            ->where('referred_by_connector_id', $own->user_id)
            ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        $recent = DB::table('connectors as c')->join('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.referred_by_connector_id', $own->user_id)
            ->orderByDesc('c.id')->limit(8)
            ->get(['c.user_id', 'c.status', 'c.joined_at', 'c.created_at', 'u.name'])
            ->map(fn ($r): array => [
                'id' => (int) $r->user_id,
                'name' => $r->name,
                'status' => $r->status,
                'joined_at' => CarbonImmutable::parse($r->joined_at ?? $r->created_at)->toIso8601String(),
            ])->all();

        return $base + [
            'total_registered' => (int) $byStatus->sum(),
            'verified' => (int) ($byStatus[ConnectorStatus::Active->value] ?? 0),
            'pending_verification' => (int) ($byStatus[ConnectorStatus::PendingVerification->value] ?? 0),
            'recent' => $recent,
        ];
    }

    private function uniqueCode(): string
    {
        $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (Connector::query()->where('referral_code', $code)->exists());

        return $code;
    }

    // ------------------------------------------------------------------ tree

    /**
     * Direct children of $parentId (one lazy tree level). Connectors: parent
     * defaults to themselves. Admins: a null parent lists independent roots.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, int>, parent: array<string, mixed>|null}
     */
    public function children(User $viewer, ?int $parentId, array $filters = []): array
    {
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 50)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $query = DB::table('connectors as c')->join('users as u', 'u.id', '=', 'c.user_id');
        $parent = null;

        if ($parentId === null && $this->isAdmin($viewer)) {
            $query->whereNull('c.referred_by_connector_id');
        } else {
            $parentId ??= (int) $this->ownConnector($viewer)->user_id;
            $this->assertCanView($viewer, $parentId);
            $query->where('c.referred_by_connector_id', $parentId);
            $parent = $this->nodeOrNull($parentId);
        }

        $this->applyNodeFilters($query, $filters);

        $total = (clone $query)->count();
        $rows = $query->orderBy('c.joined_at')->orderBy('c.user_id')
            ->forPage($page, $perPage)->get($this->nodeColumns());

        return [
            'items' => $rows->map(fn ($r): array => $this->nodePayload($r))->all(),
            'meta' => $this->pageMeta($page, $perPage, $total),
            'parent' => $parent,
        ];
    }

    /**
     * The viewer's own node (the "You" root of the tree).
     *
     * @return array<string, mixed>
     */
    public function rootNode(User $viewer): array
    {
        return $this->nodeOrNull((int) $this->ownConnector($viewer)->user_id) ?? [];
    }

    /** @return array<string, mixed>|null */
    private function nodeOrNull(int $userId): ?array
    {
        $row = DB::table('connectors as c')->join('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.user_id', $userId)->first($this->nodeColumns());

        return $row ? $this->nodePayload($row, 0) : null;
    }

    /**
     * Search/filter anywhere in the viewer's downline (all connectors for
     * admins). `generation` is relative to the viewer.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, int>}
     */
    public function search(User $viewer, array $filters): array
    {
        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 25)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        if ($this->isAdmin($viewer)) {
            $query = DB::table('connectors as c')->join('users as u', 'u.id', '=', 'c.user_id');
            $columns = $this->nodeColumns();
        } else {
            $query = $this->downlineQuery((int) $this->ownConnector($viewer)->user_id);
            $columns = array_merge($this->nodeColumns(), ['dl.depth']);

            if (! empty($filters['generation'])) {
                $query->where('dl.depth', (int) $filters['generation']);
            }
        }

        $this->applyNodeFilters($query, $filters);

        $total = (clone $query)->count();
        $rows = $query->orderBy('c.user_id')->forPage($page, $perPage)->get($columns);

        return [
            'items' => $rows->map(fn ($r): array => $this->nodePayload($r))->all(),
            'meta' => $this->pageMeta($page, $perPage, $total),
        ];
    }

    /**
     * Ordered ids from the top of the viewer's tree down to $nodeId, so the
     * UI can expand exactly that branch.
     *
     * @return array<int, int>
     */
    public function path(User $viewer, int $nodeId): array
    {
        $this->assertCanView($viewer, $nodeId);

        $chain = array_reverse(ConnectorTree::chainFrom($nodeId)); // root ... node

        if ($this->isAdmin($viewer)) {
            return $chain;
        }

        $at = array_search((int) $this->ownConnector($viewer)->user_id, $chain, true);

        return $at === false ? [$nodeId] : array_slice($chain, $at);
    }

    /**
     * Details panel payload: profile summary + aggregate-only performance.
     * Deliberately excludes PAN/GST/payout and any customer data.
     *
     * @return array<string, mixed>
     */
    public function member(User $viewer, int $nodeId): array
    {
        $this->assertCanView($viewer, $nodeId);

        $row = DB::table('connectors as c')->join('users as u', 'u.id', '=', 'c.user_id')
            ->leftJoin('users as p', 'p.id', '=', 'c.referred_by_connector_id')
            ->where('c.user_id', $nodeId)
            ->first(array_merge($this->nodeColumns(), ['c.city', 'c.state', 'c.company_name', 'p.name as parent_name']));

        $payload = $this->nodePayload($row);

        $generation = null;
        if (! $this->isAdmin($viewer)) {
            $at = array_search((int) $this->ownConnector($viewer)->user_id, ConnectorTree::chainFrom($nodeId), true);
            $generation = $at === false ? null : (int) $at;
        }
        $payload['generation'] = $generation;

        $next = ConnectorDesignation::from($payload['designation_level'])->next();

        return $payload + [
            'email' => $row->email,
            'phone' => $row->phone,
            'city' => $row->city,
            'state' => $row->state,
            'company_name' => $row->company_name,
            'referred_by_name' => $row->parent_name,
            'next_designation' => $next?->label(),
            'promoted_at' => ConnectorPromotion::query()->where('connector_id', $nodeId)
                ->orderByDesc('new_level')->first()?->promoted_at?->toIso8601String(),
            'performance' => [
                'personal' => $this->leadMetrics([$nodeId]),
                'network' => $this->leadMetricsForDownline($nodeId),
            ],
        ];
    }

    // ------------------------------------------------------------------ journey

    /**
     * @return array<string, mixed>
     */
    public function journey(User $viewer): array
    {
        $own = $this->ownConnector($viewer);
        $current = $own->designation()->value;
        $depth = (int) $own->network_depth;

        $achieved = ConnectorPromotion::query()->where('connector_id', $own->user_id)
            ->pluck('promoted_at', 'new_level');

        $levels = array_map(function (ConnectorDesignation $d) use ($current, $depth, $achieved, $own): array {
            $state = $d->value < $current ? 'completed' : ($d->value === $current ? 'current' : 'upcoming');
            $when = $d->value === 1 ? ($own->joined_at ?? $own->created_at) : ($achieved[$d->value] ?? null);

            return [
                'level' => $d->value,
                'label' => $d->label(),
                'required_depth' => $d->requiredDepth(),
                'state' => $state,
                'achieved_at' => $when ? CarbonImmutable::parse($when)->toIso8601String() : null,
                'remaining_generations' => $state === 'upcoming' ? max(0, $d->requiredDepth() - $depth) : 0,
            ];
        }, ConnectorDesignation::cases());

        return ['current_level' => $current, 'levels' => $levels, 'designation' => $this->designationBlock($own)];
    }

    /**
     * Promotion history: the viewer's own for connectors; everyone's for admins.
     *
     * @param  array<string, mixed>  $filters
     */
    public function promotions(User $viewer, array $filters = []): LengthAwarePaginator
    {
        $query = ConnectorPromotion::query()->with(['connector:id,name', 'triggeredBy:id,name'])
            ->orderByDesc('promoted_at')->orderByDesc('id');

        if ($this->isAdmin($viewer)) {
            if (! empty($filters['level'])) {
                $query->where('new_level', (int) $filters['level']);
            }
        } else {
            $query->where('connector_id', $this->ownConnector($viewer)->user_id);
        }

        return $query->paginate(max(1, min(100, (int) ($filters['per_page'] ?? 20))));
    }

    // ------------------------------------------------------------------ growth

    /**
     * Cumulative network size per month (all connectors for admins when
     * $rootId is null).
     *
     * @return array<string, mixed>
     */
    public function growth(User $viewer, int $months = 6, ?int $rootId = null): array
    {
        $months = max(1, min(24, $months));

        if ($rootId === null) {
            $rootId = (int) $this->ownConnector($viewer)->user_id;
        } else {
            $this->assertCanView($viewer, $rootId);
        }

        $start = now()->toImmutable()->startOfMonth()->subMonths($months - 1);
        $startSql = $start->format('Y-m-d H:i:s');

        $before = (int) $this->downlineQuery($rootId)
            ->whereRaw('COALESCE(c.joined_at, c.created_at) < ?', [$startSql])->count();

        // Bucketed by the database: cost no longer scales with rows returned.
        $month = $this->monthExpr('COALESCE(c.joined_at, c.created_at)');
        $buckets = $this->downlineQuery($rootId)
            ->whereRaw('COALESCE(c.joined_at, c.created_at) >= ?', [$startSql])
            ->selectRaw("{$month} AS ym, COUNT(*) AS n")
            ->groupBy(DB::raw($month))
            ->pluck('n', 'ym')->map(static fn ($n): int => (int) $n)->all();

        return ['months' => $months, 'series' => $this->monthlySeries($start, $months, $before, $buckets)];
    }

    /** `YYYY-MM` bucket expression for the active driver (SQLite in tests, MySQL/MariaDB in production). */
    private function monthExpr(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', {$column})"
            : "DATE_FORMAT({$column}, '%Y-%m')";
    }

    /**
     * @param  array<string, int>  $buckets  `YYYY-MM` => joins in that month
     * @return array<int, array<string, mixed>>
     */
    private function monthlySeries(CarbonInterface $start, int $months, int $before, array $buckets): array
    {
        $series = [];
        $running = $before;
        for ($i = 0; $i < $months; $i++) {
            $month = $start->addMonths($i);
            $new = $buckets[$month->format('Y-m')] ?? 0;
            $running += $new;
            $series[] = ['month' => $month->format('Y-m'), 'label' => $month->format('M'), 'new' => $new, 'total' => $running];
        }

        return $series;
    }

    // ------------------------------------------------------------------ activity

    /**
     * Joins and promotions across the viewer's downline (plus the viewer's
     * own promotions), newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function activity(User $viewer, int $limit = 15): array
    {
        $limit = max(1, min(50, $limit));
        $rootId = (int) $this->ownConnector($viewer)->user_id;
        $events = [];

        $joins = $this->downlineQuery($rootId)
            ->leftJoin('users as p', 'p.id', '=', 'c.referred_by_connector_id')
            ->orderByRaw('COALESCE(c.joined_at, c.created_at) DESC')->limit($limit)
            ->get(['c.user_id', 'u.name', 'p.name as parent_name', 'c.referred_by_connector_id', DB::raw('COALESCE(c.joined_at, c.created_at) AS at')]);

        foreach ($joins as $j) {
            $direct = (int) $j->referred_by_connector_id === $rootId;
            $events[] = [
                'type' => 'joined',
                'title' => 'New connector joined',
                'description' => $j->name.($direct ? ' joined your team.' : ' joined under '.$j->parent_name.'.'),
                'connector_id' => (int) $j->user_id,
                'at' => CarbonImmutable::parse($j->at)->toIso8601String(),
            ];
        }

        $cte = ConnectorTree::downlineCte($rootId);
        $promos = ConnectorPromotion::query()->with('connector:id,name')
            ->where(function ($q) use ($rootId, $cte): void {
                $q->where('connector_id', $rootId)
                    ->orWhereRaw('connector_id IN ('.$cte['sql'].' SELECT user_id FROM downline)', $cte['bindings']);
            })
            ->where('new_level', '>', 1)
            ->orderByDesc('promoted_at')->limit($limit)->get();

        foreach ($promos as $p) {
            $label = ConnectorDesignation::from($p->new_level)->label();
            $self = (int) $p->connector_id === $rootId;
            $generations = $p->new_level - 1;
            $events[] = [
                'type' => 'promotion',
                'title' => $self ? 'You were promoted to '.$label : ($p->connector?->name ?? 'A connector').' was promoted',
                'description' => $self
                    ? 'Your network reached '.$generations.' '.($generations === 1 ? 'generation' : 'generations').'.'
                    : 'Achieved the '.$label.' designation.',
                'connector_id' => (int) $p->connector_id,
                'at' => $p->promoted_at->toIso8601String(),
            ];
        }

        usort($events, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']));

        return array_slice($events, 0, $limit);
    }

    // ------------------------------------------------------------------ performance

    /**
     * Aggregate lead metrics only — never customer identity or contact data.
     *
     * @param  array<int, int>  $connectorIds
     * @return array<string, mixed>
     */
    private function leadMetrics(array $connectorIds): array
    {
        return $this->metricsFrom(DB::table('loan_leads')->whereIn('connector_id', $connectorIds));
    }

    /** @return array<string, mixed> */
    private function leadMetricsForDownline(int $rootId): array
    {
        $cte = ConnectorTree::downlineCte($rootId);

        return $this->metricsFrom(
            DB::table('loan_leads')->whereRaw('connector_id IN ('.$cte['sql'].' SELECT user_id FROM downline)', $cte['bindings']),
        );
    }

    /** @return array<string, mixed> */
    private function metricsFrom(Builder $leads): array
    {
        $row = $leads->selectRaw(
            "COUNT(*) AS total,
             SUM(CASE WHEN status IN ('".implode("','", self::PENDING_STATUSES)."') THEN 1 ELSE 0 END) AS pending,
             SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS approved,
             SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS rejected,
             SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS converted,
             COALESCE(SUM(CASE WHEN status = ? THEN loan_amount ELSE 0 END), 0) AS disbursed",
            [LeadStatus::Approved->value, LeadStatus::Rejected->value, LeadStatus::Disbursed->value, LeadStatus::Disbursed->value],
        )->first();

        $total = (int) ($row->total ?? 0);
        $converted = (int) ($row->converted ?? 0);

        return [
            'total_leads' => $total,
            'pending_leads' => (int) ($row->pending ?? 0),
            'approved_leads' => (int) ($row->approved ?? 0),
            'rejected_leads' => (int) ($row->rejected ?? 0),
            'converted_leads' => $converted,
            'disbursed_amount' => (float) ($row->disbursed ?? 0),
            'conversion_rate' => $total > 0 ? round(($converted / $total) * 100, 1) : 0.0,
        ];
    }

    /**
     * Personal vs network performance, monthly series and top performers.
     *
     * @return array<string, mixed>
     */
    public function performance(User $viewer, ?int $rootId = null, int $months = 6): array
    {
        $months = max(1, min(12, $months));

        if ($rootId === null) {
            $rootId = (int) $this->ownConnector($viewer)->user_id;
        } else {
            $this->assertCanView($viewer, $rootId);
        }

        $cte = ConnectorTree::downlineCte($rootId);
        $inDownline = 'connector_id IN ('.$cte['sql'].' SELECT user_id FROM downline)';
        $start = now()->toImmutable()->startOfMonth()->subMonths($months - 1);

        $monthly = DB::table('loan_leads')->whereRaw($inDownline, $cte['bindings'])
            ->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->get(['created_at', 'status', 'loan_amount']);

        $buckets = [];
        foreach ($monthly as $lead) {
            $key = CarbonImmutable::parse($lead->created_at)->format('Y-m');
            $buckets[$key]['leads'] = ($buckets[$key]['leads'] ?? 0) + 1;
            if ($lead->status === LeadStatus::Disbursed->value) {
                $buckets[$key]['converted'] = ($buckets[$key]['converted'] ?? 0) + 1;
                $buckets[$key]['disbursed'] = ($buckets[$key]['disbursed'] ?? 0) + (float) $lead->loan_amount;
            }
        }

        $series = [];
        for ($i = 0; $i < $months; $i++) {
            $m = $start->addMonths($i);
            $b = $buckets[$m->format('Y-m')] ?? [];
            $series[] = [
                'month' => $m->format('Y-m'), 'label' => $m->format('M'),
                'leads' => $b['leads'] ?? 0, 'converted' => $b['converted'] ?? 0, 'disbursed' => $b['disbursed'] ?? 0.0,
            ];
        }

        $top = DB::table('loan_leads as l')->join('users as u', 'u.id', '=', 'l.connector_id')
            ->whereRaw('l.'.$inDownline, $cte['bindings'])
            ->groupBy('l.connector_id', 'u.name')
            ->selectRaw('l.connector_id, u.name, COUNT(*) AS leads,
                SUM(CASE WHEN l.status = ? THEN 1 ELSE 0 END) AS converted,
                COALESCE(SUM(CASE WHEN l.status = ? THEN l.loan_amount ELSE 0 END), 0) AS disbursed',
                [LeadStatus::Disbursed->value, LeadStatus::Disbursed->value])
            ->orderByDesc('disbursed')->orderByDesc('leads')->limit(5)->get()
            ->map(fn ($r): array => [
                'id' => (int) $r->connector_id,
                'connector_code' => self::connectorCode((int) $r->connector_id),
                'name' => $r->name,
                'leads' => (int) $r->leads,
                'converted' => (int) $r->converted,
                'disbursed_amount' => (float) $r->disbursed,
            ])->all();

        return [
            'personal' => $this->leadMetrics([$rootId]),
            'network' => $this->leadMetricsForDownline($rootId),
            'monthly' => $series,
            'top_connectors' => $top,
        ];
    }

    // ------------------------------------------------------------------ admin

    /**
     * Platform-wide view for administrators.
     *
     * @return array<string, mixed>
     */
    public function adminOverview(User $viewer): array
    {
        if (! $this->isAdmin($viewer)) {
            throw new DomainException('This resource is only available to administrators.', 403);
        }

        $total = Connector::query()->count();
        $roots = Connector::query()->whereNull('referred_by_connector_id')->count();
        $distribution = Connector::query()->selectRaw('designation_level, COUNT(*) as n')
            ->groupBy('designation_level')->pluck('n', 'designation_level');

        $start = now()->toImmutable()->startOfMonth()->subMonths(5);
        $startSql = $start->format('Y-m-d H:i:s');
        $before = Connector::query()->whereRaw('COALESCE(joined_at, created_at) < ?', [$startSql])->count();
        $month = $this->monthExpr('COALESCE(joined_at, created_at)');
        $buckets = Connector::query()->whereRaw('COALESCE(joined_at, created_at) >= ?', [$startSql])
            ->selectRaw("{$month} AS ym, COUNT(*) AS n")->groupBy(DB::raw($month))
            ->pluck('n', 'ym')->map(static fn ($n): int => (int) $n)->all();
        $series = $this->monthlySeries($start, 6, $before, $buckets);

        return [
            'stats' => [
                'total_connectors' => $total,
                'independent_networks' => $roots,
                'networked_connectors' => $total - $roots,
                'active_connectors' => Connector::query()->where('status', ConnectorStatus::Active->value)->count(),
                'deepest_network' => (int) Connector::query()->max('network_depth'),
                'new_this_month' => (int) end($series)['new'],
            ],
            'distribution' => array_map(static fn (ConnectorDesignation $d): array => [
                'level' => $d->value, 'label' => $d->label(), 'count' => (int) ($distribution[$d->value] ?? 0),
            ], ConnectorDesignation::cases()),
            'growth' => $series,
            'performance' => $this->metricsFrom(DB::table('loan_leads')->whereNotNull('connector_id')),
        ];
    }
}
