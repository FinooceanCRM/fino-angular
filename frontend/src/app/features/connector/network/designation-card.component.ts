import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { MatIconModule } from '@angular/material/icon';

import { DesignationProgress } from '@core/models/connector-network.model';

/** Current designation + progress to the next one. All values come from the backend. */
@Component({
  selector: 'app-designation-card',
  standalone: true,
  imports: [MatIconModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <section class="card" aria-label="Leadership designation">
      <div class="current">
        <span class="eyebrow">Current designation</span>
        <div class="current__row">
          <span class="badge" aria-hidden="true"><mat-icon>workspace_premium</mat-icon></span>
          <div>
            <h2>{{ data().label }}</h2>
            <p class="meta">
              <strong>Level {{ data().level }}</strong> of {{ data().max_level }}
              <span class="dot" aria-hidden="true"></span>
              {{ data().network_depth }} {{ data().network_depth === 1 ? 'generation' : 'generations' }} deep
            </p>
          </div>
        </div>
        <ol class="meter" [attr.aria-label]="'Level ' + data().level + ' of ' + data().max_level">
          @for (step of steps(); track step) {
            <li [class.on]="step <= data().level" [class.now]="step === data().level"></li>
          }
        </ol>
      </div>

      <div class="next">
        @if (data().next; as next) {
          <span class="eyebrow">Next promotion</span>
          <div class="next__head">
            <h3>{{ next.label }}</h3>
            <span class="pct">{{ data().progress_percent }}%</span>
          </div>
          <div
            class="bar"
            role="progressbar"
            [attr.aria-valuenow]="data().progress_percent"
            aria-valuemin="0"
            aria-valuemax="100"
            [attr.aria-label]="'Progress to ' + next.label"
          >
            <span [style.width.%]="data().progress_percent"></span>
          </div>
          <p class="msg">{{ data().message }}</p>
          <p class="req">
            <mat-icon aria-hidden="true">flag</mat-icon>
            Requires {{ next.required_depth }} {{ next.required_depth === 1 ? 'generation' : 'generations' }}
            · {{ data().remaining_generations }} to go
          </p>
        } @else {
          <span class="eyebrow">Maximum designation</span>
          <div class="next__head">
            <h3>Highest leadership level achieved</h3>
          </div>
          <div class="bar bar--full" role="progressbar" aria-valuenow="100" aria-valuemin="0" aria-valuemax="100" aria-label="Maximum designation reached">
            <span style="width: 100%"></span>
          </div>
          <p class="msg">{{ data().message }}</p>
        }
      </div>
    </section>
  `,
  styles: [
    `
      :host {
        display: block;
      }
      .card {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr);
        background: linear-gradient(135deg, #ffffff 0%, #f1f9f8 100%);
        border: 1px solid var(--tide-color-border-subtle, #e3ecec);
        border-radius: 14px;
        overflow: hidden;
      }
      .current,
      .next {
        padding: 20px 24px;
      }
      .next {
        border-left: 1px solid var(--tide-color-border-subtle, #e3ecec);
        background: rgba(255, 255, 255, 0.6);
      }
      .eyebrow {
        display: block;
        font-size: 0.6875rem;
        font-weight: 600;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: var(--tide-color-text-muted, #6b7686);
      }
      .current__row {
        display: flex;
        align-items: center;
        gap: 14px;
        margin-top: 10px;
      }
      .badge {
        display: grid;
        place-items: center;
        flex: none;
        width: 52px;
        height: 52px;
        border-radius: 14px;
        background: var(--tide-color-primary, #0a2a43);
        color: #fff;
      }
      .badge mat-icon {
        width: 28px;
        height: 28px;
        font-size: 28px;
      }
      h2 {
        margin: 0;
        font-size: 1.625rem;
        line-height: 1.15;
        font-weight: 700;
        color: var(--tide-color-text-primary, #0a2a43);
        letter-spacing: -0.01em;
      }
      .meta {
        display: flex;
        align-items: center;
        gap: 8px;
        margin: 4px 0 0;
        font-size: 0.8125rem;
        color: var(--tide-color-text-secondary, #4b5565);
      }
      .meta strong {
        color: #0b6d65;
      }
      .dot {
        width: 3px;
        height: 3px;
        border-radius: 50%;
        background: #9aa8b2;
      }
      .meter {
        display: grid;
        grid-template-columns: repeat(6, 1fr);
        gap: 5px;
        margin: 18px 0 0;
        padding: 0;
        list-style: none;
      }
      .meter li {
        height: 6px;
        border-radius: 999px;
        background: #dbe6e7;
      }
      .meter li.on {
        background: #17a398;
      }
      .meter li.now {
        background: var(--tide-color-primary, #0a2a43);
      }
      .next__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
        margin-top: 8px;
      }
      h3 {
        margin: 0;
        font-size: 1.25rem;
        font-weight: 700;
        color: var(--tide-color-text-primary, #0a2a43);
      }
      .pct {
        font-size: 1.25rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: #0b6d65;
      }
      .bar {
        height: 9px;
        margin-top: 10px;
        border-radius: 999px;
        background: #dbe6e7;
        overflow: hidden;
      }
      .bar span {
        display: block;
        height: 100%;
        border-radius: inherit;
        background: linear-gradient(90deg, #17a398, #0f8f85);
        transition: width 0.6s ease;
      }
      .bar--full span {
        background: var(--tide-color-primary, #0a2a43);
      }
      .msg {
        margin: 12px 0 0;
        font-size: 0.875rem;
        line-height: 1.5;
        color: var(--tide-color-text-secondary, #4b5565);
      }
      .req {
        display: flex;
        align-items: center;
        gap: 6px;
        margin: 8px 0 0;
        font-size: 0.75rem;
        color: var(--tide-color-text-muted, #6b7686);
      }
      .req mat-icon {
        width: 15px;
        height: 15px;
        font-size: 15px;
      }
      @media (max-width: 800px) {
        .card {
          grid-template-columns: 1fr;
        }
        .next {
          border-left: 0;
          border-top: 1px solid var(--tide-color-border-subtle, #e3ecec);
        }
        .current,
        .next {
          padding: 16px 18px;
        }
        h2 {
          font-size: 1.375rem;
        }
      }
      @media (prefers-reduced-motion: reduce) {
        .bar span {
          transition: none;
        }
      }
    `,
  ],
})
export class DesignationCardComponent {
  readonly data = input.required<DesignationProgress>();
  protected readonly steps = computed(() => Array.from({ length: this.data().max_level }, (_, i) => i + 1));
}
