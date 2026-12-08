import { Injectable, inject } from '@angular/core';
import { Observable, map } from 'rxjs';

import {
  AdminNetworkOverview,
  NetworkActivityEvent,
  NetworkChildren,
  NetworkGrowthPoint,
  NetworkJourney,
  NetworkMember,
  NetworkNode,
  NetworkOverview,
  NetworkPage,
  NetworkPerformance,
  NetworkPromotion,
  NetworkReferral,
  NetworkSearchFilters,
  NetworkTreeApi,
} from '@core/models/connector-network.model';
import { PaginationMeta } from '@core/models/lead.model';

import { ApiService } from './api.service';

function clean(params: Record<string, string | number | null | undefined>): Record<string, string | number> {
  const out: Record<string, string | number> = {};
  for (const [key, value] of Object.entries(params)) {
    if (value !== null && value !== undefined && value !== '') {
      out[key] = value;
    }
  }
  return out;
}

/**
 * Leadership network transport. `scope` selects the connector workspace
 * (`connectors/network`) or the administrator console
 * (`super-admin/network`); what each caller may see is enforced by the
 * backend, not here.
 */
@Injectable({ providedIn: 'root' })
export class ConnectorNetworkService {
  private readonly api = inject(ApiService);

  overview(): Observable<NetworkOverview> {
    return this.api.get<NetworkOverview>('connectors/network/overview');
  }

  referral(): Observable<NetworkReferral> {
    return this.api.get<NetworkReferral>('connectors/network/referral');
  }

  journey(): Observable<NetworkJourney> {
    return this.api.get<NetworkJourney>('connectors/network/journey');
  }

  growth(months = 6): Observable<NetworkGrowthPoint[]> {
    return this.api
      .get<{ series: NetworkGrowthPoint[] }>('connectors/network/growth', { months })
      .pipe(map((r) => r.series));
  }

  activity(limit = 12): Observable<NetworkActivityEvent[]> {
    return this.api.get<NetworkActivityEvent[]>('connectors/network/activity', { limit });
  }

  performance(): Observable<NetworkPerformance> {
    return this.api.get<NetworkPerformance>('connectors/network/performance');
  }

  member(id: number, scope: 'connectors' | 'super-admin' = 'connectors'): Observable<NetworkMember> {
    return this.api.get<NetworkMember>(`${scope}/network/members/${id}`);
  }

  promotions(scope: 'connectors' | 'super-admin', page = 1, perPage = 20): Observable<NetworkPage<NetworkPromotion>> {
    return this.page<NetworkPromotion>(`${scope}/network/promotions`, { page, per_page: perPage });
  }

  adminOverview(): Observable<AdminNetworkOverview> {
    return this.api.get<AdminNetworkOverview>('super-admin/network/overview');
  }

  /** Tree transport for either workspace. */
  treeApi(scope: 'connectors' | 'super-admin'): NetworkTreeApi {
    const base = `${scope}/network`;

    return {
      rootNode: scope === 'connectors' ? () => this.api.get<NetworkNode>(`${base}/root`) : undefined,
      children: (parentId, page, filters) =>
        this.api
          .getEnvelope<{ parent: NetworkNode | null; items: NetworkNode[] }>(
            `${base}/children`,
            clean({ parent_id: parentId, page, per_page: 30, status: filters?.status, designation: filters?.designation }),
          )
          .pipe(
            map((r) => ({
              parent: r.data.parent,
              items: r.data.items,
              meta: r.meta as unknown as PaginationMeta,
            }) as NetworkChildren),
          ),
      search: (filters) => this.page<NetworkNode>(`${base}/search`, clean({ ...filters })),
      path: (id) => this.api.get<number[]>(`${base}/members/${id}/path`),
    };
  }

  private page<T>(path: string, params: Record<string, string | number>): Observable<NetworkPage<T>> {
    return this.api.getEnvelope<T[]>(path, params).pipe(
      map((r) => ({ items: r.data ?? [], meta: r.meta as unknown as PaginationMeta })),
    );
  }
}
