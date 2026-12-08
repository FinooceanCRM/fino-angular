import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { DatePipe } from '@angular/common';
import { MatIconModule } from '@angular/material/icon';

import { NetworkJourney } from '@core/models/connector-network.model';

/** Six-step leadership progression. Dates come from real promotion history. */
@Component({
  selector: 'app-leadership-journey',
  standalone: true,
  imports: [DatePipe, MatIconModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <ol class="journey" aria-label="Leadership journey">
      @for (step of data().levels; track step.level; let last = $last) {
        <li class="step step--{{ step.state }}" [attr.aria-current]="step.state === 'current' ? 'step' : null">
          <span class="step__rail" aria-hidden="true">
            <span class="step__dot">
              @if (step.state === 'completed') {
                <mat-icon>check</mat-icon>
              } @else {
                {{ step.level }}
              }
            </span>
            @if (!last) {
              <span class="step__line" [class.step__line--done]="step.state === 'completed'"></span>
            }
          </span>
          <span class="step__text">
            <span class="step__num">Level {{ '0' + step.level }}</span>
            <strong class="step__name">{{ step.label }}</strong>
            <span class="step__sub">
              @switch (step.state) {
                @case ('completed') {
                  @if (step.achieved_at) {
                    Achieved {{ step.achieved_at | date: 'd MMM y' }}
                  } @else {
                    Achieved
                  }
                }
                @case ('current') {
                  @if (step.achieved_at) {
                    Since {{ step.achieved_at | date: 'd MMM y' }}
                  } @else {
                    Current level
                  }
                }
                @default {
                  @if (step.remaining_generations > 0) {
                    {{ step.required_depth }} {{ step.required_depth === 1 ? 'generation' : 'generations' }}
                    · {{ step.remaining_generations }} to go
                  } @else {
                    {{ step.required_depth }}+ generations
                  }
                }
              }
            </span>
          </span>
        </li>
      }
    </ol>
  `,
  styles: [
    `
      :host {
        display: block;
      }
      .journey {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        margin: 0;
        padding: 0;
        list-style: none;
      }
      .step {
        display: flex;
        flex-direction: column;
        gap: 10px;
        min-width: 0;
      }
      .step__rail {
        display: flex;
        align-items: center;
      }
      .step__dot {
        display: grid;
        place-items: center;
        flex: none;
        width: 32px;
        height: 32px;
        border-radius: 50%;
        border: 2px solid #c9d6d8;
        background: #fff;
        color: #7b8995;
        font-size: 0.8125rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
      }
      .step__dot mat-icon {
        width: 18px;
        height: 18px;
        font-size: 18px;
      }
      .step__line {
        flex: 1;
        height: 2px;
        margin: 0 6px;
        background: #dbe6e7;
      }
      .step__line--done {
        background: #17a398;
      }
      .step--completed .step__dot {
        background: #17a398;
        border-color: #17a398;
        color: #fff;
      }
      .step--current .step__dot {
        background: var(--tide-color-primary, #0a2a43);
        border-color: var(--tide-color-primary, #0a2a43);
        color: #fff;
        box-shadow: 0 0 0 4px rgba(10, 42, 67, 0.12);
      }
      .step__text {
        display: flex;
        flex-direction: column;
        gap: 2px;
        padding-right: 8px;
      }
      .step__num {
        font-size: 0.625rem;
        font-weight: 600;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: var(--tide-color-text-muted, #6b7686);
      }
      .step__name {
        font-size: 0.875rem;
        font-weight: 600;
        color: var(--tide-color-text-primary, #0a2a43);
      }
      .step--upcoming .step__name {
        color: var(--tide-color-text-secondary, #4b5565);
        font-weight: 500;
      }
      .step__sub {
        font-size: 0.75rem;
        line-height: 1.35;
        color: var(--tide-color-text-secondary, #4b5565);
      }
      .step--current .step__sub {
        color: #0b6d65;
        font-weight: 600;
      }

      @media (max-width: 900px) {
        .journey {
          grid-template-columns: 1fr;
          gap: 0;
        }
        .step {
          flex-direction: row;
          gap: 14px;
        }
        .step__rail {
          flex-direction: column;
        }
        .step__line {
          width: 2px;
          height: auto;
          min-height: 22px;
          margin: 4px 0;
        }
        .step__text {
          padding: 3px 0 14px;
        }
      }
    `,
  ],
})
export class LeadershipJourneyComponent {
  readonly data = input.required<NetworkJourney>();
}
