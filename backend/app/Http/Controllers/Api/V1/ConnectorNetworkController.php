<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ConnectorDesignation;
use App\Http\Controllers\Api\BaseApiController;
use App\Services\ConnectorNetworkService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Leadership network endpoints, shared by the connector workspace
 * (`connectors/network/*`, role:connector) and the administrator console
 * (`super-admin/network/*`, role:super_admin). Scope is decided inside
 * ConnectorNetworkService from the authenticated user — never from anything
 * the client sends — so changing an id in the URL cannot reach another
 * connector's network.
 */
class ConnectorNetworkController extends BaseApiController
{
    public function __construct(private readonly ConnectorNetworkService $network) {}

    /** GET connectors/network/overview */
    public function overview(Request $request): JsonResponse
    {
        return $this->respondSuccess($this->network->overview($request->user()));
    }

    /** GET connectors/network/root */
    public function root(Request $request): JsonResponse
    {
        return $this->respondSuccess($this->network->rootNode($request->user()));
    }

    /** GET {prefix}/network/children?parent_id= */
    public function children(Request $request): JsonResponse
    {
        $request->validate([
            'parent_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:30'],
            'designation' => ['nullable', 'integer', 'between:1,6'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->network->children(
            $request->user(),
            $request->filled('parent_id') ? (int) $request->query('parent_id') : null,
            $request->query(),
        );

        return $this->respondSuccess(['parent' => $result['parent'], 'items' => $result['items']], null, $result['meta']);
    }

    /** GET {prefix}/network/search */
    public function search(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:30'],
            'designation' => ['nullable', 'integer', 'between:1,6'],
            'generation' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $result = $this->network->search($request->user(), $request->query());

        return $this->respondSuccess($result['items'], null, $result['meta']);
    }

    /** GET {prefix}/network/members/{member}/path */
    public function path(Request $request, int $member): JsonResponse
    {
        return $this->respondSuccess($this->network->path($request->user(), $member));
    }

    /** GET {prefix}/network/members/{member} */
    public function member(Request $request, int $member): JsonResponse
    {
        return $this->respondSuccess($this->network->member($request->user(), $member));
    }

    /** GET connectors/network/journey */
    public function journey(Request $request): JsonResponse
    {
        return $this->respondSuccess($this->network->journey($request->user()));
    }

    /** GET {prefix}/network/promotions */
    public function promotions(Request $request): JsonResponse
    {
        $paginator = $this->network->promotions($request->user(), $request->query());

        $items = collect($paginator->items())->map(fn ($p): array => [
            'id' => $p->id,
            'connector_id' => $p->connector_id,
            'connector_code' => ConnectorNetworkService::connectorCode((int) $p->connector_id),
            'connector_name' => $p->connector?->name,
            'previous_level' => $p->previous_level,
            'new_level' => $p->new_level,
            'new_designation' => ConnectorDesignation::from($p->new_level)->label(),
            'triggered_by_name' => $p->triggeredBy?->name,
            'promoted_at' => $p->promoted_at?->toIso8601String(),
        ])->all();

        return $this->respondSuccess($items, null, $this->paginationMeta($paginator));
    }

    /** GET connectors/network/growth?months= */
    public function growth(Request $request): JsonResponse
    {
        return $this->respondSuccess($this->network->growth(
            $request->user(),
            (int) $request->query('months', 6),
            $request->filled('root_id') ? (int) $request->query('root_id') : null,
        ));
    }

    /** GET connectors/network/activity */
    public function activity(Request $request): JsonResponse
    {
        return $this->respondSuccess($this->network->activity($request->user(), (int) $request->query('limit', 15)));
    }

    /** GET connectors/network/performance */
    public function performance(Request $request): JsonResponse
    {
        return $this->respondSuccess($this->network->performance(
            $request->user(),
            $request->filled('root_id') ? (int) $request->query('root_id') : null,
            (int) $request->query('months', 6),
        ));
    }

    /** GET connectors/network/referral */
    public function referral(Request $request): JsonResponse
    {
        return $this->respondSuccess($this->network->referral($request->user()));
    }

    /** GET super-admin/network/overview */
    public function adminOverview(Request $request): JsonResponse
    {
        return $this->respondSuccess($this->network->adminOverview($request->user()));
    }

    /**
     * @return array<string, int>
     */
    private function paginationMeta(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ];
    }
}
