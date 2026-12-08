import { Injectable, inject, signal } from '@angular/core';

import { ManagedUser, UserRole } from '@core/models/user.model';
import { ApiService } from '@core/services/api.service';

/**
 * Every user on the platform, read from `GET users` (scoped server-side).
 * Not root-provided, for the same reason as `LeadDataProvider`.
 */
@Injectable()
export class UserDataProvider {
  private readonly api = inject(ApiService);

  private readonly _users = signal<ManagedUser[]>([]);

  readonly users = this._users.asReadonly();

  constructor() {
    this.api.get<ManagedUser[]>('users', { per_page: 1000 }).subscribe({
      next: (users) => this._users.set(users),
      error: () => this._users.set([]),
    });
  }

  byRole(role: UserRole): ManagedUser[] {
    return this._users().filter((user) => user.role === role);
  }
}
