import { ChangeDetectionStrategy, Component, OnInit, computed, inject, signal } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatDialog } from '@angular/material/dialog';
import { MatIconModule } from '@angular/material/icon';
import { RouterLink } from '@angular/router';
import { Subscription } from 'rxjs';

import { NetworkJourney, NetworkMember, NetworkNode } from '@core/models/connector-network.model';
import { ConnectorNetworkService } from '@core/services/connector-network.service';

import { InviteConnectorDialogComponent } from './invite-connector-dialog.component';
import { NetworkMemberPanelComponent } from './network-member-panel.component';
import { NetworkTreeComponent } from './network-tree.component';

/** Dedicated, full-height workspace for managing large networks. */
@Component({
  selector: 'app-network-workspace',
  standalone: true,
  imports: [RouterLink, MatButtonModule, MatIconModule, NetworkTreeComponent, NetworkMemberPanelComponent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="ws">
      <header class="ws__head">
        <a mat-stroked-button routerLink="/connector/network"><mat-icon>arrow_back</mat-icon> My network</a>
        <h1>Network workspace</h1>
        <span class="spacer"></span>
        <button mat-flat-button type="button" class="primary" (click)="invite()">
          <mat-icon>person_add</mat-icon> Invite connector
        </button>
      </header>

      <div class="ws__body" [class.ws__body--open]="selected()">
        <app-network-tree
          [api]="api"
          [designations]="designations()"
          [maxGeneration]="maxGeneration()"
          [selectedId]="selected()?.id ?? null"
          height="calc(100vh - 210px)"
          (nodeSelected)="onSelected($event)"
          (inviteRequested)="invite()"
        />
        @if (selected()) {
          <div class="ws__panel">
            <app-network-member-panel
              [member]="member()"
              [loading]="loading()"
              [error]="error()"
              (closed)="close()"
              (retry)="load(selected()!.id)"
            />
          </div>
        }
      </div>
    </div>
  `,
  styles: [
    `
      .ws {
        display: flex;
        flex-direction: column;
        gap: 12px;
      }
      .ws__head {
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
      }
      h1 {
        margin: 0;
        font-size: 1.25rem;
        color: var(--tide-color-text-primary, #0a2a43);
      }
      .spacer {
        flex: 1;
      }
      .primary {
        --mat-button-filled-container-color: var(--tide-color-primary, #0a2a43);
        --mat-button-filled-label-text-color: #fff;
        --mdc-filled-button-container-color: var(--tide-color-primary, #0a2a43);
        --mdc-filled-button-label-text-color: #fff;
      }
      .ws__body {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
      }
      .ws__body--open {
        grid-template-columns: minmax(0, 1fr) 360px;
      }
      .ws__panel {
        height: calc(100vh - 210px + 96px);
        min-height: 520px;
      }
      @media (max-width: 1100px) {
        .ws__body--open {
          grid-template-columns: minmax(0, 1fr);
        }
        .ws__panel {
          position: fixed;
          inset: auto 0 0 0;
          z-index: 40;
          height: min(78vh, 640px);
          padding: 8px;
          border-radius: 18px 18px 0 0;
          background: rgba(10, 42, 67, 0.08);
          box-shadow: 0 -12px 40px rgba(10, 42, 67, 0.22);
        }
      }
    `,
  ],
})
export class NetworkWorkspaceComponent implements OnInit {
  private readonly network = inject(ConnectorNetworkService);
  private readonly dialog = inject(MatDialog);

  protected readonly api = this.network.treeApi('connectors');
  protected readonly selected = signal<NetworkNode | null>(null);
  protected readonly member = signal<NetworkMember | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal<string | null>(null);
  private readonly journey = signal<NetworkJourney | null>(null);
  protected readonly maxGeneration = signal(0);
  protected readonly designations = computed(() =>
    (this.journey()?.levels ?? []).map((l) => ({ level: l.level, label: l.label })),
  );
  private sub?: Subscription;

  ngOnInit(): void {
    this.network.journey().subscribe({
      next: (j) => {
        this.journey.set(j);
        this.maxGeneration.set(j.designation.network_depth);
      },
      error: () => undefined, // filters just lose their designation list
    });
  }

  protected onSelected(node: NetworkNode): void {
    this.selected.set(node);
    this.load(node.id);
  }

  protected load(id: number): void {
    this.sub?.unsubscribe();
    this.member.set(null);
    this.error.set(null);
    this.loading.set(true);
    this.sub = this.network.member(id).subscribe({
      next: (m) => {
        this.member.set(m);
        this.loading.set(false);
      },
      error: () => {
        this.error.set('We could not load this connector.');
        this.loading.set(false);
      },
    });
  }

  protected close(): void {
    this.sub?.unsubscribe();
    this.selected.set(null);
    this.member.set(null);
  }

  protected invite(): void {
    this.dialog.open(InviteConnectorDialogComponent, { width: '560px', maxWidth: '94vw', autoFocus: 'dialog' });
  }
}
