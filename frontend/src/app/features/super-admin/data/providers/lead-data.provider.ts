import { Injectable, inject, signal } from '@angular/core';
import { Observable, tap } from 'rxjs';

import { Lead } from '@core/models/lead.model';
import { LeadService } from '@core/services/lead.service';

/**
 * Every lead on the platform, read from `GET leads` (scoped server-side).
 * Deliberately not root-provided: each page lists it in `providers`, so it
 * loads fresh on every visit and never outlives the signed-in session.
 */
@Injectable()
export class LeadDataProvider {
  private readonly api = inject(LeadService);

  private readonly _leads = signal<Lead[]>([]);

  readonly leads = this._leads.asReadonly();

  constructor() {
    this.reload();
  }

  reload(): void {
    this.api.list({ per_page: 1000, include_history: 1 }).subscribe({
      next: (result) => this._leads.set(result.items),
      error: () => this._leads.set([]),
    });
  }

  assignBanker(leadId: number, bankerId: number): Observable<Lead> {
    return this.api.assign(leadId, bankerId).pipe(tap(() => this.reload()));
  }
}
