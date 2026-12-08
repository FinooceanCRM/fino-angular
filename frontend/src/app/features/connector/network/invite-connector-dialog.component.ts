import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { MatButtonModule } from '@angular/material/button';
import { MatDialogModule } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatSnackBar } from '@angular/material/snack-bar';

import { NetworkReferral } from '@core/models/connector-network.model';
import { ConnectorNetworkService } from '@core/services/connector-network.service';

/** Invite a connector: referral code, shareable link and live registration tracking. */
@Component({
  selector: 'app-invite-connector-dialog',
  standalone: true,
  imports: [DatePipe, MatButtonModule, MatDialogModule, MatIconModule, MatProgressSpinnerModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <h2 mat-dialog-title>Invite a connector</h2>
    <mat-dialog-content>
      @if (loading()) {
        <div class="state"><mat-spinner diameter="28" /></div>
      } @else if (error()) {
        <div class="state" role="alert">
          <p>{{ error() }}</p>
          <button mat-stroked-button type="button" (click)="load()">Try again</button>
        </div>
      } @else if (referral(); as r) {
        <p class="lead">
          Anyone who registers with your link or code joins your network automatically and counts toward your
          leadership progress.
        </p>

        <label class="field-label" for="invite-link">Referral link</label>
        <div class="copy">
          <input id="invite-link" type="text" readonly [value]="r.link" (focus)="$any($event.target).select()" />
          <button mat-flat-button type="button" (click)="copy(r.link, 'Referral link')">
            <mat-icon>content_copy</mat-icon> Copy link
          </button>
        </div>

        <label class="field-label" for="invite-code">Referral code</label>
        <div class="copy copy--code">
          <input id="invite-code" type="text" readonly [value]="r.code" />
          <button mat-stroked-button type="button" (click)="copy(r.code, 'Referral code')">
            <mat-icon>content_copy</mat-icon> Copy
          </button>
        </div>

        <div class="share">
          <a mat-stroked-button [href]="whatsapp(r)" target="_blank" rel="noopener"><mat-icon>chat</mat-icon> WhatsApp</a>
          <a mat-stroked-button [href]="mail(r)"><mat-icon>mail</mat-icon> Email</a>
          @if (canShare) {
            <button mat-stroked-button type="button" (click)="share(r)"><mat-icon>ios_share</mat-icon> More…</button>
          }
        </div>

        <h3>Referral tracking</h3>
        <div class="stats">
          <div><strong>{{ r.total_registered ?? 0 }}</strong><span>Registered</span></div>
          <div><strong>{{ r.verified ?? 0 }}</strong><span>Verified</span></div>
          <div><strong>{{ r.pending_verification ?? 0 }}</strong><span>Awaiting verification</span></div>
        </div>

        @if (r.recent?.length) {
          <ul class="recent">
            @for (p of r.recent; track p.id) {
              <li>
                <span>{{ p.name }}</span>
                <small>{{ p.status === 'active' ? 'Verified' : 'Awaiting verification' }} · {{ p.joined_at | date: 'd MMM' }}</small>
              </li>
            }
          </ul>
        } @else {
          <p class="empty">No one has registered with your link yet.</p>
        }
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end">
      <button mat-button mat-dialog-close type="button">Done</button>
    </mat-dialog-actions>
  `,
  styles: [
    `
      mat-dialog-content {
        min-width: min(520px, 80vw);
      }
      .state {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 10px;
        padding: 28px 0;
      }
      .lead {
        margin: 0 0 16px;
        font-size: 0.875rem;
        line-height: 1.5;
        color: #4b5565;
      }
      .field-label {
        display: block;
        margin: 14px 0 6px;
        font-size: 0.6875rem;
        font-weight: 600;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #6b7686;
      }
      .copy {
        display: flex;
        gap: 8px;
      }
      .copy input {
        flex: 1;
        min-width: 0;
        height: 40px;
        padding: 0 12px;
        border: 1px solid #cfdcdd;
        border-radius: 8px;
        background: #f8fbfb;
        font: inherit;
        font-size: 0.8125rem;
        color: #0a2a43;
      }
      .copy--code input {
        font-weight: 700;
        letter-spacing: 0.18em;
      }
      .share {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 14px;
      }
      h3 {
        margin: 22px 0 10px;
        font-size: 0.9375rem;
        color: #0a2a43;
      }
      .stats {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 8px;
      }
      .stats div {
        display: flex;
        flex-direction: column;
        padding: 10px 12px;
        border: 1px solid #e3ecec;
        border-radius: 9px;
      }
      .stats strong {
        font-size: 1.25rem;
        color: #0a2a43;
        font-variant-numeric: tabular-nums;
      }
      .stats span {
        font-size: 0.6875rem;
        color: #6b7686;
      }
      .recent {
        margin: 12px 0 0;
        padding: 0;
        list-style: none;
      }
      .recent li {
        display: flex;
        justify-content: space-between;
        gap: 10px;
        padding: 8px 0;
        border-bottom: 1px solid #eef3f4;
        font-size: 0.8125rem;
        color: #0a2a43;
      }
      .recent small {
        color: #6b7686;
      }
      .empty {
        margin: 12px 0 0;
        font-size: 0.8125rem;
        color: #6b7686;
      }
    `,
  ],
})
export class InviteConnectorDialogComponent implements OnInit {
  private readonly network = inject(ConnectorNetworkService);
  private readonly snackBar = inject(MatSnackBar);

  protected readonly referral = signal<NetworkReferral | null>(null);
  protected readonly loading = signal(true);
  protected readonly error = signal<string | null>(null);
  protected readonly canShare = typeof navigator !== 'undefined' && 'share' in navigator;

  ngOnInit(): void {
    this.load();
  }

  protected load(): void {
    this.loading.set(true);
    this.error.set(null);
    this.network.referral().subscribe({
      next: (r) => {
        this.referral.set(r);
        this.loading.set(false);
      },
      error: () => {
        this.error.set('Unable to load your referral details.');
        this.loading.set(false);
      },
    });
  }

  protected copy(text: string, label: string): void {
    navigator.clipboard
      .writeText(text)
      .then(() => this.snackBar.open(`${label} copied.`, 'Dismiss', { duration: 2500 }))
      .catch(() => this.snackBar.open('Copy failed — select the text and copy it manually.', 'Dismiss', { duration: 4000 }));
  }

  private message(r: NetworkReferral): string {
    return `Join my connector network on FINOOCEAN: ${r.link} (referral code ${r.code})`;
  }

  protected whatsapp(r: NetworkReferral): string {
    return 'https://wa.me/?text=' + encodeURIComponent(this.message(r));
  }

  protected mail(r: NetworkReferral): string {
    return (
      'mailto:?subject=' + encodeURIComponent('Join my connector network') + '&body=' + encodeURIComponent(this.message(r))
    );
  }

  protected share(r: NetworkReferral): void {
    void navigator.share({ title: 'Join my connector network', text: this.message(r), url: r.link }).catch(() => undefined);
  }
}
