import { ChangeDetectionStrategy, Component, DestroyRef, OnInit, computed, inject, signal } from '@angular/core';
import { DatePipe, DecimalPipe } from '@angular/common';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSnackBar } from '@angular/material/snack-bar';
import { Router, RouterLink } from '@angular/router';
import { Subscription } from 'rxjs';

import {
  NetworkActivityEvent,
  NetworkGrowthPoint,
  NetworkJourney,
  NetworkMember,
  NetworkNode,
  NetworkOverview,
  NetworkPerformance,
  NetworkReferral,
} from '@core/models/connector-network.model';
import { ConnectorNetworkService } from '@core/services/connector-network.service';
import { TrendChartComponent } from '@shared/components/trend-chart.component';

import { DesignationCardComponent } from './designation-card.component';
import { InviteConnectorDialogComponent } from './invite-connector-dialog.component';
import { LeadershipJourneyComponent } from './leadership-journey.component';
import { NetworkMemberPanelComponent } from './network-member-panel.component';
import { NetworkTreeComponent } from './network-tree.component';

/**
 * "My Network": designation, KPIs, the interactive hierarchy, leadership
 * journey, growth, activity and team performance. Each section loads and
 * fails independently, so one slow or failing query never blanks the page.
 */
@Component({
  selector: 'app-connector-network',
  standalone: true,
  imports: [
    DatePipe,
    DecimalPipe,
    RouterLink,
    MatButtonModule,
    MatIconModule,
    MatProgressSpinnerModule,
    DesignationCardComponent,
    LeadershipJourneyComponent,
    NetworkMemberPanelComponent,
    NetworkTreeComponent,
    TrendChartComponent,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './connector-network.component.html',
  styleUrl: './connector-network.component.scss',
})
export class ConnectorNetworkComponent implements OnInit {
  private readonly network = inject(ConnectorNetworkService);
  private readonly dialog = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);

  protected readonly treeApi = this.network.treeApi('connectors');

  protected readonly overview = signal<NetworkOverview | null>(null);
  protected readonly overviewError = signal<string | null>(null);

  protected readonly journey = signal<NetworkJourney | null>(null);
  protected readonly journeyError = signal<string | null>(null);

  protected readonly growth = signal<NetworkGrowthPoint[] | null>(null);
  protected readonly growthError = signal<string | null>(null);

  protected readonly activity = signal<NetworkActivityEvent[] | null>(null);
  protected readonly activityError = signal<string | null>(null);

  protected readonly performance = signal<NetworkPerformance | null>(null);
  protected readonly performanceError = signal<string | null>(null);

  protected readonly referral = signal<NetworkReferral | null>(null);

  // selection
  protected readonly selected = signal<NetworkNode | null>(null);
  protected readonly member = signal<NetworkMember | null>(null);
  protected readonly memberLoading = signal(false);
  protected readonly memberError = signal<string | null>(null);
  private memberSub?: Subscription;

  protected readonly designationOptions = computed(() =>
    (this.journey()?.levels ?? []).map((l) => ({ level: l.level, label: l.label })),
  );

  protected readonly growthPoints = computed(() =>
    (this.growth() ?? []).map((p) => ({ label: p.label, value: p.total })),
  );

  protected readonly kpis = computed(() => {
    const o = this.overview();
    if (!o) {
      return [];
    }
    const s = o.stats;
    const growth =
      s.growth_percent === null
        ? s.new_this_month > 0
          ? 'New this month'
          : 'No change'
        : `${s.growth_percent > 0 ? '+' : ''}${s.growth_percent}% vs last month`;

    return [
      { icon: 'groups', label: 'Total network', value: s.total_network, hint: 'All connectors below you' },
      { icon: 'person_add_alt', label: 'Direct connectors', value: s.direct_connectors, hint: 'Personally registered' },
      { icon: 'account_tree', label: 'Indirect connectors', value: s.indirect_connectors, hint: 'Below your direct team' },
      { icon: 'verified_user', label: 'Active connectors', value: s.active_connectors, hint: 'Verified accounts' },
      { icon: 'layers', label: 'Network depth', value: s.network_depth, hint: s.network_depth === 1 ? '1 generation' : `${s.network_depth} generations` },
      { icon: 'event_available', label: 'New this month', value: s.new_this_month, hint: 'Joined since the 1st' },
      {
        icon: 'trending_up',
        label: 'Network growth',
        value: s.growth_percent === null ? '—' : `${s.growth_percent}%`,
        hint: growth,
        positive: (s.growth_percent ?? 0) > 0,
      },
    ];
  });

  protected readonly maxMonthly = computed(() =>
    Math.max(1, ...(this.performance()?.monthly ?? []).map((m) => m.leads)),
  );

  ngOnInit(): void {
    this.loadAll();
  }

  protected loadAll(): void {
    this.loadOverview();
    this.loadJourney();
    this.loadGrowth();
    this.loadActivity();
    this.loadPerformance();
  }

  protected loadOverview(): void {
    this.overviewError.set(null);
    this.network.overview().pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (o) => {
        this.overview.set(o);
        this.referral.set(o.referral);
      },
      error: () => this.overviewError.set('We could not load your network summary.'),
    });
  }

  protected loadJourney(): void {
    this.journeyError.set(null);
    this.network.journey().pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (j) => this.journey.set(j),
      error: () => this.journeyError.set('We could not load your leadership journey.'),
    });
  }

  protected loadGrowth(): void {
    this.growthError.set(null);
    this.network.growth(6).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (g) => this.growth.set(g),
      error: () => this.growthError.set('We could not load network growth.'),
    });
  }

  protected loadActivity(): void {
    this.activityError.set(null);
    this.network.activity(10).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (a) => this.activity.set(a),
      error: () => this.activityError.set('We could not load recent activity.'),
    });
  }

  protected loadPerformance(): void {
    this.performanceError.set(null);
    this.network.performance().pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: (p) => this.performance.set(p),
      error: () => this.performanceError.set('We could not load team performance.'),
    });
  }

  // ---- tree selection → details panel
  protected onNodeSelected(node: NetworkNode): void {
    this.selected.set(node);
    this.loadMember(node.id);
  }

  protected loadMember(id: number): void {
    this.memberSub?.unsubscribe();
    this.member.set(null);
    this.memberError.set(null);
    this.memberLoading.set(true);
    this.memberSub = this.network.member(id).subscribe({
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
    this.memberError.set(null);
    this.memberLoading.set(false);
  }

  protected invite(): void {
    this.dialog.open(InviteConnectorDialogComponent, { width: '560px', maxWidth: '94vw', autoFocus: 'dialog' });
  }

  protected copyLink(): void {
    const link = this.referral()?.link;
    if (!link) {
      return;
    }
    navigator.clipboard
      .writeText(link)
      .then(() => this.snackBar.open('Referral link copied.', 'Dismiss', { duration: 2500 }))
      .catch(() => this.snackBar.open('Copy failed — open Invite connector to copy manually.', 'Dismiss', { duration: 4000 }));
  }

  protected openWorkspace(): void {
    void this.router.navigate(['/connector/network/workspace']);
  }

  protected money(value: number): string {
    return '₹' + Math.round(value).toLocaleString('en-IN');
  }

  protected barHeight(leads: number): number {
    return Math.round((leads / this.maxMonthly()) * 100);
  }
}
