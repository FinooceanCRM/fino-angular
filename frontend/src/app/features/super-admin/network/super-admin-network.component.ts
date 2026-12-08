import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { DatePipe, DecimalPipe } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { Subscription } from 'rxjs';

import {
  AdminNetworkOverview,
  NetworkMember,
  NetworkNode,
  NetworkPromotion,
} from '@core/models/connector-network.model';
import { ConnectorNetworkService } from '@core/services/connector-network.service';
import { NetworkMemberPanelComponent } from '@features/connector/network/network-member-panel.component';
import { NetworkTreeComponent } from '@features/connector/network/network-tree.component';
import { TrendChartComponent } from '@shared/components/trend-chart.component';

/** Administrator console: every connector network, designation mix, growth and promotions. */
@Component({
  selector: 'app-super-admin-network',
  standalone: true,
  imports: [DatePipe, DecimalPipe, MatIconModule, NetworkMemberPanelComponent, NetworkTreeComponent, TrendChartComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="adm">
      <header class="adm__head">
        <h1>Connector networks</h1>
        <p>Every independent network, designation distribution, growth and promotion history.</p>
      </header>

      @if (overview(); as o) {
        <section class="kpis" aria-label="Network totals">
          @for (k of kpis(); track k.label) {
            <article class="kpi">
              <span class="kpi__label">{{ k.label }}</span>
              <strong class="kpi__value">{{ k.value | number }}</strong>
            </article>
          }
        </section>

        <div class="duo">
          <section class="card" aria-labelledby="dist-title">
            <h2 id="dist-title">Designation distribution</h2>
            <ul class="dist">
              @for (d of o.distribution; track d.level) {
                <li>
                  <span class="dist__name"><b>L{{ d.level }}</b>{{ d.label }}</span>
                  <span class="dist__bar"><i [style.width.%]="share(d.count)"></i></span>
                  <span class="dist__n">{{ d.count | number }}</span>
                </li>
              }
            </ul>
          </section>

          <section class="card" aria-labelledby="growth-title">
            <h2 id="growth-title">Connector growth</h2>
            <p class="sub">Total connectors, last 6 months</p>
            <app-trend-chart [points]="growthPoints()" accent="secondary" />
          </section>
        </div>

        <section class="card" aria-labelledby="perf-title">
          <h2 id="perf-title">Network business (all connectors)</h2>
          <dl class="perf">
            <div><dt>Total leads</dt><dd>{{ o.performance.total_leads | number }}</dd></div>
            <div><dt>Pending</dt><dd>{{ o.performance.pending_leads | number }}</dd></div>
            <div><dt>Approved</dt><dd>{{ o.performance.approved_leads | number }}</dd></div>
            <div><dt>Rejected</dt><dd>{{ o.performance.rejected_leads | number }}</dd></div>
            <div><dt>Converted</dt><dd>{{ o.performance.converted_leads | number }}</dd></div>
            <div><dt>Conversion</dt><dd>{{ o.performance.conversion_rate }}%</dd></div>
            <div><dt>Loan disbursed</dt><dd>₹{{ o.performance.disbursed_amount | number: '1.0-0' }}</dd></div>
          </dl>
        </section>
      } @else if (overviewError()) {
        <div class="err" role="alert">
          <span>{{ overviewError() }}</span>
          <button type="button" (click)="loadOverview()">Retry</button>
        </div>
      } @else {
        <div class="skeleton"></div>
      }

      <section class="card card--flush" aria-labelledby="tree-title">
        <h2 id="tree-title" class="pad">Network explorer</h2>
        <div class="treewrap" [class.treewrap--open]="selected()">
          <app-network-tree
            [api]="api"
            [adminMode]="true"
            [designations]="designations()"
            [selectedId]="selected()?.id ?? null"
            height="600px"
            (nodeSelected)="onSelected($event)"
          />
          @if (selected()) {
            <div class="panel">
              <app-network-member-panel
                [member]="member()"
                [loading]="memberLoading()"
                [error]="memberError()"
                (closed)="closePanel()"
                (retry)="loadMember(selected()!.id)"
              />
            </div>
          }
        </div>
      </section>

      <section class="card" aria-labelledby="promo-title">
        <h2 id="promo-title">Promotion history</h2>
        @if (promotions().length) {
          <div class="table" role="table" aria-label="Promotion history">
            <div class="row row--head" role="row">
              <span role="columnheader">Connector</span><span role="columnheader">Promotion</span>
              <span role="columnheader">Triggered by</span><span role="columnheader">Date</span>
            </div>
            @for (p of promotions(); track p.id) {
              <div class="row" role="row">
                <span role="cell"><strong>{{ p.connector_name }}</strong><small>{{ p.connector_code }}</small></span>
                <span role="cell">L{{ p.previous_level }} → L{{ p.new_level }} · {{ p.new_designation }}</span>
                <span role="cell">{{ p.triggered_by_name || '—' }}</span>
                <span role="cell">{{ p.promoted_at | date: 'd MMM y, h:mm a' }}</span>
              </div>
            }
          </div>
          @if (hasMorePromotions()) {
            <button type="button" class="more" (click)="loadPromotions()">Load more</button>
          }
        } @else if (promotionsLoaded()) {
          <p class="empty">No promotions recorded yet.</p>
        }
      </section>
    </div>
  `,
  styles: [
    `
      :host {
        display: block;
        --ink: var(--tide-color-text-primary, #0a2a43);
        --muted: var(--tide-color-text-muted, #6b7686);
        --line: var(--tide-color-border-subtle, #e3ecec);
      }
      .adm {
        display: flex;
        flex-direction: column;
        gap: 16px;
        max-width: 1480px;
        margin: 0 auto;
      }
      h1 {
        margin: 0;
        font-size: 1.5rem;
        color: var(--ink);
      }
      .adm__head p {
        margin: 4px 0 0;
        font-size: 0.875rem;
        color: var(--tide-color-text-secondary, #4b5565);
      }
      h2 {
        margin: 0 0 12px;
        font-size: 1rem;
        font-weight: 600;
        color: var(--ink);
      }
      .sub {
        margin: -8px 0 8px;
        font-size: 0.8125rem;
        color: var(--muted);
      }
      .card {
        padding: 18px 20px 20px;
        background: #fff;
        border: 1px solid var(--line);
        border-radius: 14px;
      }
      .card--flush {
        padding: 0;
        overflow: hidden;
      }
      .pad {
        padding: 16px 20px 0;
      }
      .kpis {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
        gap: 12px;
      }
      .kpi {
        display: flex;
        flex-direction: column;
        padding: 14px 16px;
        background: #fff;
        border: 1px solid var(--line);
        border-radius: 12px;
      }
      .kpi__label {
        font-size: 0.75rem;
        color: var(--muted);
      }
      .kpi__value {
        font-size: 1.625rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: var(--ink);
      }
      .duo {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 16px;
      }
      .dist {
        margin: 0;
        padding: 0;
        list-style: none;
        display: flex;
        flex-direction: column;
        gap: 12px;
      }
      .dist li {
        display: grid;
        grid-template-columns: 170px 1fr 56px;
        align-items: center;
        gap: 12px;
        font-size: 0.8125rem;
        color: var(--ink);
      }
      .dist b {
        display: inline-block;
        min-width: 26px;
        margin-right: 8px;
        padding: 1px 6px;
        border-radius: 999px;
        background: #e6f6f4;
        color: #0b6d65;
        font-size: 0.6875rem;
        text-align: center;
      }
      .dist__bar {
        height: 8px;
        border-radius: 999px;
        background: #eef3f4;
        overflow: hidden;
      }
      .dist__bar i {
        display: block;
        height: 100%;
        border-radius: inherit;
        background: #17a398;
      }
      .dist__n {
        text-align: right;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
      }
      .perf {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
        gap: 12px;
        margin: 0;
      }
      .perf dt {
        font-size: 0.75rem;
        color: var(--muted);
      }
      .perf dd {
        margin: 2px 0 0;
        font-size: 1.25rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: var(--ink);
      }
      .treewrap {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
        padding: 12px;
      }
      .treewrap--open {
        grid-template-columns: minmax(0, 1fr) 360px;
      }
      .panel {
        min-height: 600px;
      }
      .table {
        border: 1px solid var(--line);
        border-radius: 10px;
        overflow: hidden;
      }
      .row {
        display: grid;
        grid-template-columns: 1.4fr 1.6fr 1fr 1.2fr;
        gap: 10px;
        align-items: center;
        padding: 10px 14px;
        border-top: 1px solid #eef3f4;
        font-size: 0.8125rem;
        color: var(--ink);
      }
      .row small {
        display: block;
        color: var(--muted);
        font-size: 0.6875rem;
      }
      .row--head {
        border-top: 0;
        background: #f7fafa;
        font-size: 0.6875rem;
        font-weight: 600;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        color: var(--muted);
      }
      .more {
        margin-top: 12px;
        height: 34px;
        padding: 0 16px;
        border: 1px solid #cfdcdd;
        border-radius: 8px;
        background: #fff;
        font: inherit;
        font-size: 0.8125rem;
        cursor: pointer;
      }
      .empty {
        margin: 0;
        font-size: 0.8125rem;
        color: var(--muted);
      }
      .err {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 12px 14px;
        border: 1px solid #f0c9c1;
        border-radius: 10px;
        background: #fdf3f1;
        color: #7c2616;
        font-size: 0.8125rem;
      }
      .err span {
        flex: 1;
      }
      .err button {
        height: 30px;
        padding: 0 12px;
        border: 1px solid #e3b3a9;
        border-radius: 7px;
        background: #fff;
        cursor: pointer;
      }
      .skeleton {
        height: 160px;
        border-radius: 12px;
        background: #eef3f4;
      }
      @media (max-width: 1100px) {
        .duo,
        .treewrap--open {
          grid-template-columns: 1fr;
        }
        .panel {
          position: fixed;
          inset: auto 0 0 0;
          z-index: 40;
          height: min(78vh, 640px);
          min-height: 0;
          padding: 8px;
          border-radius: 18px 18px 0 0;
          background: rgba(10, 42, 67, 0.08);
          box-shadow: 0 -12px 40px rgba(10, 42, 67, 0.22);
        }
      }
      @media (max-width: 700px) {
        .dist li {
          grid-template-columns: 120px 1fr 44px;
        }
        .row {
          grid-template-columns: 1fr 1fr;
        }
        .row--head {
          display: none;
        }
      }
    `,
  ],
})
export class SuperAdminNetworkComponent implements OnInit {
  private readonly network = inject(ConnectorNetworkService);

  protected readonly api = this.network.treeApi('super-admin');
  protected readonly overview = signal<AdminNetworkOverview | null>(null);
  protected readonly overviewError = signal<string | null>(null);

  protected readonly selected = signal<NetworkNode | null>(null);
  protected readonly member = signal<NetworkMember | null>(null);
  protected readonly memberLoading = signal(false);
  protected readonly memberError = signal<string | null>(null);
  private memberSub?: Subscription;

  protected readonly promotions = signal<NetworkPromotion[]>([]);
  protected readonly promotionsLoaded = signal(false);
  protected readonly hasMorePromotions = signal(false);
  private promotionPage = 0;

  protected readonly designations = computed(() =>
    (this.overview()?.distribution ?? []).map((d) => ({ level: d.level, label: d.label })),
  );

  protected readonly growthPoints = computed(() =>
    (this.overview()?.growth ?? []).map((g) => ({ label: g.label, value: g.total })),
  );

  protected readonly kpis = computed(() => {
    const s = this.overview()?.stats;
    return s
      ? [
          { label: 'Total connectors', value: s.total_connectors },
          { label: 'Independent networks', value: s.independent_networks },
          { label: 'Networked connectors', value: s.networked_connectors },
          { label: 'Active connectors', value: s.active_connectors },
          { label: 'Deepest network (generations)', value: s.deepest_network },
          { label: 'New this month', value: s.new_this_month },
        ]
      : [];
  });

  private readonly maxCount = computed(() => Math.max(1, ...(this.overview()?.distribution ?? []).map((d) => d.count)));

  ngOnInit(): void {
    this.loadOverview();
    this.loadPromotions();
  }

  protected share(count: number): number {
    return Math.round((count / this.maxCount()) * 100);
  }

  protected loadOverview(): void {
    this.overviewError.set(null);
    this.network.adminOverview().subscribe({
      next: (o) => this.overview.set(o),
      error: () => this.overviewError.set('We could not load network totals.'),
    });
  }

  protected loadPromotions(): void {
    this.network.promotions('super-admin', ++this.promotionPage, 15).subscribe({
      next: (page) => {
        this.promotions.update((list) => [...list, ...page.items]);
        this.hasMorePromotions.set(page.meta.current_page < page.meta.last_page);
        this.promotionsLoaded.set(true);
      },
      error: () => {
        this.promotionPage--;
        this.promotionsLoaded.set(true);
      },
    });
  }

  protected onSelected(node: NetworkNode): void {
    this.selected.set(node);
    this.loadMember(node.id);
  }

  protected loadMember(id: number): void {
    this.memberSub?.unsubscribe();
    this.member.set(null);
    this.memberError.set(null);
    this.memberLoading.set(true);
    this.memberSub = this.network.member(id, 'super-admin').subscribe({
      next: (m) => {
        this.member.set(m);
        this.memberLoading.set(false);
      },
      error: () => {
        this.memberError.set('We could not load this connector.');
        this.memberLoading.set(false);
      },
    });
  }

  protected closePanel(): void {
    this.memberSub?.unsubscribe();
    this.selected.set(null);
    this.member.set(null);
  }
}
