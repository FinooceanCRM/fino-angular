import { Routes } from '@angular/router';

import { authGuard } from '@core/guards/auth.guard';
import { AppShellComponent } from '@shared/layout/app-shell.component';

export const routes: Routes = [
  {
    // Public privacy notice required for the app listing; keep it outside
    // the authenticated shell so it can be opened without signing in.
    path: 'privacy-policy',
    title: 'Privacy Policy — FINOOCEAN',
    loadComponent: () =>
      import('@features/public/privacy-policy/privacy-policy.component').then(
        (m) => m.PrivacyPolicyComponent,
      ),
  },
  // Affiliate links were once issued as /ref/CODE; keep those working.
  { path: 'ref/:code', redirectTo: 'refer/:code' },
  {
    // Public referral landing (Phase 8) — a marketing surface, not part of
    // the authenticated SPA. Declared before the shell-wrapped route below
    // so it's matched first and never falls through to the shell's own
    // wildcard/not-found route; no AppShellComponent, no authGuard.
    path: 'refer/:code',
    title: 'Refer a client — FINOOCEAN',
    loadComponent: () =>
      import('@features/public/refer/public-refer.component').then(
        (m) => m.PublicReferComponent,
      ),
  },
  {
    // Public connector invite/signup — recruiting-only, separate from the
    // customer lead-capture page above. Same shell-bypass reasoning.
    path: 'join-connector',
    title: 'Become a connector — FINOOCEAN',
    loadComponent: () =>
      import('@features/public/join-connector/public-join-connector.component').then(
        (m) => m.PublicJoinConnectorComponent,
      ),
  },
  {
    // Public "Join as Vendor" signup — self-service registration for the
    // standalone `vendor` role, phone-OTP gated. Same shell-bypass reasoning
    // as the connector signup above; linked from the login page.
    path: 'join-vendor',
    title: 'Join as a vendor — FINOOCEAN',
    loadComponent: () =>
      import('@features/public/join-vendor/public-join-vendor.component').then(
        (m) => m.PublicJoinVendorComponent,
      ),
  },
  {
    // Public "Join as Banker" signup — self-service registration for the
    // `banker` role, phone-OTP gated. Same shell-bypass reasoning as the
    // connector/vendor signups above; linked from the login page. A
    // verified banker then signs in to the existing Banker workspace.
    path: 'join-banker',
    title: 'Join as a banker — FINOOCEAN',
    loadComponent: () =>
      import('@features/public/join-banker/public-join-banker.component').then(
        (m) => m.PublicJoinBankerComponent,
      ),
  },
  {
    path: 'join-connector/:code',
    title: 'Become a connector — FINOOCEAN',
    loadComponent: () =>
      import('@features/public/join-connector/public-join-connector.component').then(
        (m) => m.PublicJoinConnectorComponent,
      ),
  },
  {
    // Customer portal — its own layout, customer-only guard. Never rendered
    // inside the CRM shell below, and never reachable by staff roles.
    path: 'account',
    loadChildren: () => import('@features/account/account.routes').then((m) => m.accountRoutes),
  },
  {
    // Public marketing website (home, services, calculator, eligibility,
    // apply, customer login/register ...). Mounted at '' BEFORE the CRM
    // shell: URLs it does not define (/dashboard, /leads, /super-admin ...)
    // fail to match here and fall through to the shell untouched.
    path: '',
    loadChildren: () => import('@features/website/website.routes').then((m) => m.websiteRoutes),
  },
  {
    // Everything else renders inside the authenticated app shell
    // (topbar/sidebar/breadcrumb) — see AppShellComponent.
    path: '',
    component: AppShellComponent,
    children: [
      {
        path: '',
        pathMatch: 'full',
        redirectTo: 'dashboard',
      },
      {
        path: 'auth',
        loadChildren: () =>
          import('@features/auth/auth.routes').then((m) => m.authRoutes),
      },
      {
        path: 'dashboard',
        canActivate: [authGuard],
        loadChildren: () =>
          import('@features/dashboard/dashboard.routes').then(
            (m) => m.dashboardRoutes,
          ),
      },
      {
        // Connector module (Phase 5). Independent of the reporting hierarchy.
        path: 'connector',
        loadChildren: () =>
          import('@features/connector/connector.routes').then(
            (m) => m.connectorRoutes,
          ),
      },
      {
        // Vendor module. Independent of the reporting hierarchy, like
        // Connector. Every route is role-gated to `vendor`.
        path: 'vendor',
        loadChildren: () =>
          import('@features/vendor/vendor.routes').then((m) => m.vendorRoutes),
      },
      {
        // Affiliate module. Independent of the reporting hierarchy, like Connector.
        path: 'affiliate',
        loadChildren: () =>
          import('@features/affiliate/affiliate.routes').then(
            (m) => m.affiliateRoutes,
          ),
      },
      {
        // Employee module (Phase 6). Leaf of the reporting hierarchy.
        path: 'employee',
        loadChildren: () =>
          import('@features/employee/employee.routes').then(
            (m) => m.employeeRoutes,
          ),
      },
      {
        // Relationship Manager module (Phase 7). Between Manager and Employee.
        path: 'relationship-manager',
        loadChildren: () =>
          import(
            '@features/relationship-manager/relationship-manager.routes'
          ).then((m) => m.relationshipManagerRoutes),
      },
      {
        // Manager module (Phase 8). Owns Relationship Managers and their teams.
        path: 'manager',
        loadChildren: () =>
          import('@features/manager/manager.routes').then((m) => m.managerRoutes),
      },
      {
        // Super Admin module. Platform-wide dashboard.
        path: 'super-admin',
        loadChildren: () =>
          import('@features/super-admin/super-admin.routes').then(
            (m) => m.superAdminRoutes,
          ),
      },
      {
        // Accounts module. Finance/reconciliation staff — disbursements,
        // commissions, payouts and the accounting ledger across every payee.
        path: 'accounts',
        loadChildren: () =>
          import('@features/accounts/accounts.routes').then((m) => m.accountsRoutes),
      },
      {
        // Banker module. Matched-leads dashboard.
        path: 'banker',
        loadChildren: () =>
          import('@features/banker/banker.routes').then((m) => m.bankerRoutes),
      },
      {
        // Customer Inquiries queue (website + portal leads). Telecaller and
        // Super Admin only — roleGuard here, role middleware on the API.
        path: 'inquiries',
        loadChildren: () =>
          import('@features/inquiries/inquiries.routes').then((m) => m.inquiriesRoutes),
      },
      {
        // Telecaller module. Independent of the reporting hierarchy, like Connector and Banker.
        path: 'telecaller',
        loadChildren: () =>
          import('@features/telecaller/telecaller.routes').then(
            (m) => m.telecallerRoutes,
          ),
      },
      {
        // Loan management workflow (Phase 9).
        path: 'leads',
        loadChildren: () =>
          import('@features/leads/leads.routes').then((m) => m.leadsRoutes),
      },
      {
        // Customer Management (Phase 3). Shared by every authenticated
        // role, row-scoped by the API (own + linked-via-visible-lead).
        path: 'customers',
        loadChildren: () =>
          import('@features/customers/customers.routes').then(
            (m) => m.customersRoutes,
          ),
      },
      {
        // Tasks (Phase 4). Shared by every authenticated role, row-scoped
        // by the API (own + team). Also backs the Relationship Manager
        // module's Activities tabs via the `assigned_to=team` filter.
        path: 'tasks',
        loadChildren: () =>
          import('@features/tasks/tasks.routes').then((m) => m.tasksRoutes),
      },
      {
        path: 'banks',
        loadChildren: () =>
          import('@features/banks/banks.routes').then((m) => m.banksRoutes),
      },
      {
        path: 'documents',
        loadChildren: () =>
          import('@features/documents/documents.routes').then(
            (m) => m.documentsRoutes,
          ),
      },
      {
        path: 'notifications',
        loadChildren: () =>
          import('@features/notifications/notifications.routes').then(
            (m) => m.notificationsRoutes,
          ),
      },
      {
        path: 'reports',
        loadChildren: () =>
          import('@features/reports/reports.routes').then((m) => m.reportsRoutes),
      },
      {
        // User management (list/create/edit/detail). Each sub-route carries its
        // own permission requirement.
        path: 'users',
        loadChildren: () =>
          import('@features/users/users.routes').then((m) => m.usersRoutes),
      },
      {
        path: 'unauthorized',
        title: 'Not authorised — FINOOCEAN',
        loadComponent: () =>
          import('@shared/components/unauthorized.component').then(
            (m) => m.UnauthorizedComponent,
          ),
      },
      {
        // Native WebViews can reopen with a stale/deep-link URL after an app
        // restart. Never expose the not-found screen for that startup case:
        // the dashboard guard will route guests to login and signed-in users
        // to their role dashboard.
        path: '**',
        redirectTo: 'dashboard',
      },
    ],
  },
];
