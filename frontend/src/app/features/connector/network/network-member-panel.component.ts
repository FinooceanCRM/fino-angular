import { ChangeDetectionStrategy, Component, computed, input, output } from '@angular/core';
import { DatePipe, DecimalPipe } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';

import { LeadMetrics, NetworkMember } from '@core/models/connector-network.model';

/**
 * Right-hand details panel for a selected connector. Shows profile and
 * aggregate performance only — never customer or financial account data.
 */
@Component({
  selector: 'app-network-member-panel',
  standalone: true,
  imports: [DatePipe, DecimalPipe, MatIconModule, MatProgressSpinnerModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <aside class="panel" aria-label="Connector details">
      <header class="panel__head">
        <h3>Connector details</h3>
        <button type="button" class="close" (click)="closed.emit()" aria-label="Close details">
          <mat-icon>close</mat-icon>
        </button>
      </header>

      @if (loading()) {
        <div class="state" role="status"><mat-spinner diameter="26" /><p>Loading details…</p></div>
      } @else if (error()) {
        <div class="state" role="alert">
          <mat-icon>error_outline</mat-icon>
          <p>{{ error() }}</p>
          <button type="button" class="retry" (click)="retry.emit()">Try again</button>
        </div>
      } @else if (member(); as m) {
        <div class="panel__body">
          <div class="who">
            <span class="avatar" aria-hidden="true">{{ initials() }}</span>
            <div>
              <strong>{{ m.name }}</strong>
              <span class="code">{{ m.connector_code }}</span>
            </div>
            <span class="pill" [class.pill--on]="m.is_active">
              <i></i>{{ m.is_active ? 'Active' : statusLabel() }}
            </span>
          </div>

          <div class="designation">
            <div>
              <span class="lab">Designation</span>
              <strong>{{ m.designation }}</strong>
            </div>
            <span class="lvl">Level {{ m.designation_level }} / 6</span>
          </div>
          @if (m.next_designation) {
            <p class="hint">Next: {{ m.next_designation }}</p>
          }

          <dl class="grid">
            <div><dt>Joined</dt><dd>{{ m.joined_at ? (m.joined_at | date: 'd MMM y') : '—' }}</dd></div>
            <div>
              <dt>Generation</dt>
              <dd>{{ m.generation === null ? '—' : m.generation === 0 ? 'You' : 'Gen ' + m.generation }}</dd>
            </div>
            <div><dt>Direct team</dt><dd>{{ m.direct_count | number }}</dd></div>
            <div><dt>Network size</dt><dd>{{ m.network_size | number }}</dd></div>
            <div><dt>Network depth</dt><dd>{{ m.network_depth }}</dd></div>
            <div><dt>Last promotion</dt><dd>{{ m.promoted_at ? (m.promoted_at | date: 'd MMM y') : '—' }}</dd></div>
          </dl>

          <h4>Contact</h4>
          <ul class="contact">
            <li><mat-icon aria-hidden="true">mail</mat-icon><span>{{ m.email }}</span></li>
            @if (m.phone) {
              <li><mat-icon aria-hidden="true">call</mat-icon><span>{{ m.phone }}</span></li>
            }
            @if (m.city || m.state) {
              <li><mat-icon aria-hidden="true">place</mat-icon><span>{{ [m.city, m.state].filter(present).join(', ') }}</span></li>
            }
            @if (m.referred_by_name) {
              <li><mat-icon aria-hidden="true">subdirectory_arrow_right</mat-icon><span>Referred by {{ m.referred_by_name }}</span></li>
            }
          </ul>

          <h4>Personal performance</h4>
          <div class="metrics">
            @for (k of kpis(m.performance.personal); track k.label) {
              <div [class.metric--wide]="k.wide"><span>{{ k.label }}</span><strong>{{ k.value }}</strong></div>
            }
          </div>

          @if (m.direct_count > 0) {
            <h4>Their network performance</h4>
            <div class="metrics">
              @for (k of kpis(m.performance.network); track k.label) {
                <div [class.metric--wide]="k.wide"><span>{{ k.label }}</span><strong>{{ k.value }}</strong></div>
              }
            </div>
          }
          <p class="privacy">Aggregate figures only. Customer details are never shared across the network.</p>
        </div>
      }
    </aside>
  `,
  styles: [
    `
      :host {
        display: block;
        height: 100%;
      }
      .panel {
        display: flex;
        flex-direction: column;
        height: 100%;
        background: #fff;
        border: 1px solid var(--tide-color-border-subtle, #e3ecec);
        border-radius: 14px;
        overflow: hidden;
      }
      .panel__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 12px 14px 12px 18px;
        border-bottom: 1px solid var(--tide-color-border-subtle, #e3ecec);
      }
      h3 {
        margin: 0;
        font-size: 0.9375rem;
        font-weight: 600;
        color: var(--tide-color-text-primary, #0a2a43);
      }
      .close {
        display: grid;
        place-items: center;
        width: 30px;
        height: 30px;
        padding: 0;
        border: 0;
        border-radius: 8px;
        background: transparent;
        color: #5f6f7b;
        cursor: pointer;
      }
      .close:hover {
        background: #eef3f4;
      }
      .close:focus-visible,
      .retry:focus-visible {
        outline: 2px solid #17a398;
        outline-offset: 2px;
      }
      .panel__body {
        flex: 1;
        overflow-y: auto;
        padding: 16px 18px 18px;
      }
      .state {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 8px;
        padding: 40px 20px;
        text-align: center;
        color: #4b5565;
        font-size: 0.875rem;
      }
      .state p {
        margin: 0;
      }
      .retry {
        height: 32px;
        padding: 0 14px;
        border: 1px solid #cfdcdd;
        border-radius: 8px;
        background: #fff;
        font: inherit;
        font-size: 0.8125rem;
        cursor: pointer;
      }
      .who {
        display: flex;
        align-items: center;
        gap: 12px;
      }
      .who > div {
        display: flex;
        flex-direction: column;
        flex: 1;
        min-width: 0;
      }
      .who strong {
        font-size: 1rem;
        color: var(--tide-color-text-primary, #0a2a43);
      }
      .code {
        font-size: 0.75rem;
        color: #6b7686;
        letter-spacing: 0.03em;
      }
      .avatar {
        display: grid;
        place-items: center;
        flex: none;
        width: 46px;
        height: 46px;
        border-radius: 50%;
        background: #e8f0f1;
        color: var(--tide-color-primary, #0a2a43);
        font-size: 0.9375rem;
        font-weight: 700;
      }
      .pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 3px 9px;
        border-radius: 999px;
        background: #eef2f4;
        color: #4b5565;
        font-size: 0.6875rem;
        font-weight: 600;
        white-space: nowrap;
      }
      .pill i {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: #a6b2bb;
      }
      .pill--on {
        background: #e4f5ec;
        color: #146b44;
      }
      .pill--on i {
        background: #1b9b64;
      }
      .designation {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        margin-top: 16px;
        padding: 12px 14px;
        border-radius: 10px;
        background: #f1f9f8;
        border: 1px solid #d6eeea;
      }
      .designation > div {
        display: flex;
        flex-direction: column;
      }
      .lab {
        font-size: 0.625rem;
        font-weight: 600;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #6b7686;
      }
      .designation strong {
        font-size: 1.0625rem;
        color: var(--tide-color-text-primary, #0a2a43);
      }
      .lvl {
        padding: 3px 9px;
        border-radius: 999px;
        background: var(--tide-color-primary, #0a2a43);
        color: #fff;
        font-size: 0.6875rem;
        font-weight: 600;
        white-space: nowrap;
      }
      .hint {
        margin: 6px 2px 0;
        font-size: 0.75rem;
        color: #6b7686;
      }
      .grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 12px 16px;
        margin: 18px 0 4px;
      }
      .grid div {
        min-width: 0;
      }
      dt {
        font-size: 0.6875rem;
        color: #6b7686;
      }
      dd {
        margin: 2px 0 0;
        font-size: 0.875rem;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
        color: var(--tide-color-text-primary, #0a2a43);
      }
      h4 {
        margin: 20px 0 8px;
        font-size: 0.6875rem;
        font-weight: 600;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #6b7686;
      }
      .contact {
        margin: 0;
        padding: 0;
        list-style: none;
        display: flex;
        flex-direction: column;
        gap: 7px;
      }
      .contact li {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 0.8125rem;
        color: #3d4b57;
        word-break: break-word;
      }
      .contact mat-icon {
        flex: none;
        width: 16px;
        height: 16px;
        font-size: 16px;
        color: #8a98a5;
      }
      .metrics {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 8px;
      }
      .metrics div {
        padding: 9px 11px;
        border: 1px solid var(--tide-color-border-subtle, #e3ecec);
        border-radius: 9px;
        display: flex;
        flex-direction: column;
        gap: 2px;
      }
      .metric--wide {
        grid-column: span 2;
      }
      .metrics span {
        font-size: 0.6875rem;
        color: #6b7686;
      }
      .metrics strong {
        font-size: 0.9375rem;
        font-variant-numeric: tabular-nums;
        color: var(--tide-color-text-primary, #0a2a43);
      }
      .privacy {
        margin: 18px 0 0;
        font-size: 0.6875rem;
        line-height: 1.45;
        color: #8a98a5;
      }
    `,
  ],
})
export class NetworkMemberPanelComponent {
  readonly member = input<NetworkMember | null>(null);
  readonly loading = input(false);
  readonly error = input<string | null>(null);
  readonly closed = output<void>();
  readonly retry = output<void>();

  protected readonly initials = computed(() => {
    const parts = (this.member()?.name ?? '').trim().split(/\s+/).filter(Boolean);
    return ((parts[0]?.[0] ?? '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase() || '?';
  });

  protected readonly statusLabel = computed(() =>
    (this.member()?.status ?? '').replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()),
  );

  protected present = (v: string | null): boolean => !!v;

  protected kpis(m: LeadMetrics): { label: string; value: string; wide?: boolean }[] {
    return [
      { label: 'Total leads', value: String(m.total_leads) },
      { label: 'Pending', value: String(m.pending_leads) },
      { label: 'Approved', value: String(m.approved_leads) },
      { label: 'Rejected', value: String(m.rejected_leads) },
      { label: 'Converted', value: String(m.converted_leads) },
      { label: 'Conversion', value: m.conversion_rate + '%' },
      { label: 'Loan disbursed', value: '₹' + Math.round(m.disbursed_amount).toLocaleString('en-IN'), wide: true },
    ];
  }
}
