<?php

use App\Http\Controllers\Api\V1\AccountsController;
use App\Http\Controllers\Api\V1\AffiliateController;
use App\Http\Controllers\Api\V1\ApprovalController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\BankCriteriaController;
use App\Http\Controllers\Api\V1\BankerController;
use App\Http\Controllers\Api\V1\ConnectorController;
use App\Http\Controllers\Api\V1\ConnectorNetworkController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerDocumentController;
use App\Http\Controllers\Api\V1\CustomerInteractionController;
use App\Http\Controllers\Api\V1\CustomerNoteController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\GeocodeController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\LeadAccessRequestController;
use App\Http\Controllers\Api\V1\LeadController;
use App\Http\Controllers\Api\V1\LeadFollowUpController;
use App\Http\Controllers\Api\V1\LedgerController;
use App\Http\Controllers\Api\V1\ManagerController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\InquiryController;
use App\Http\Controllers\Api\V1\Portal\CustomerAuthController;
use App\Http\Controllers\Api\V1\Portal\CustomerPortalController;
use App\Http\Controllers\Api\V1\Portal\CustomerProfileController;
use App\Http\Controllers\Api\V1\Public\PublicCatalogController;
use App\Http\Controllers\Api\V1\Public\PublicEngagementController;
use App\Http\Controllers\Api\V1\Public\PublicInquiryController;
use App\Http\Controllers\Api\V1\Public\PublicOfferController;
use App\Http\Controllers\Api\V1\SuperAdminOfferController;
use App\Http\Controllers\Api\V1\Public\AffiliateRegistrationController;
use App\Http\Controllers\Api\V1\Public\BankerRegistrationController;
use App\Http\Controllers\Api\V1\Public\ConnectorRegistrationController;
use App\Http\Controllers\Api\V1\Public\PublicLeadController;
use App\Http\Controllers\Api\V1\Public\VendorRegistrationController;
use App\Http\Controllers\Api\V1\RelationshipManagerController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\SuperAdminAffiliateController;
use App\Http\Controllers\Api\V1\SuperAdminConnectorController;
use App\Http\Controllers\Api\V1\SuperAdminController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TelecallerController;
use App\Http\Controllers\Api\V1\TelecallerFollowUpController;
use App\Http\Controllers\Api\V1\TelecallerVerificationController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VendorCertificationController;
use App\Http\Controllers\Api\V1\VendorController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('health', [HealthController::class, 'index'])->name('health');

    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:sign-in')
        ->name('auth.login');

    // Self-service affiliate signup (Phase 2). Public: no auth, no admin
    // approval gate. The account stays inactive until the verify link is hit.
    Route::prefix('public/affiliates')->name('public.affiliates.')->group(function (): void {
        Route::post('register', [AffiliateRegistrationController::class, 'store'])
            ->middleware('throttle:5,1')->name('register');
        Route::get('verify/{id}/{hash}', [AffiliateRegistrationController::class, 'verify'])
            ->name('verify')->middleware('signed');
    });

    // Self-service connector signup + referral network. Public: no auth, no
    // admin approval gate. The account stays inactive until the phone OTP
    // sent at signup is confirmed. `invite_code` (another connector's
    // referral_code) is optional — omitting it registers a standalone
    // (root) connector.
    Route::prefix('public/connectors')->name('public.connectors.')->group(function (): void {
        Route::post('register', [ConnectorRegistrationController::class, 'store'])
            ->middleware('throttle:5,1')->name('register');
        Route::post('verify-otp', [ConnectorRegistrationController::class, 'verifyOtp'])
            ->middleware('throttle:10,1')->name('verify-otp');
        Route::post('resend-otp', [ConnectorRegistrationController::class, 'resendOtp'])
            ->middleware('throttle:3,1')->name('resend-otp');
    });

    // Self-service vendor signup ("Join as Vendor"). Public: no auth, no
    // admin approval gate. Same phone-OTP gate as connectors above — the
    // account stays inactive until the 6-digit code sent at signup is
    // confirmed. See VendorRegistrationService.
    Route::prefix('public/vendors')->name('public.vendors.')->group(function (): void {
        Route::post('register', [VendorRegistrationController::class, 'store'])
            ->middleware('throttle:5,1')->name('register');
        Route::post('verify-otp', [VendorRegistrationController::class, 'verifyOtp'])
            ->middleware('throttle:10,1')->name('verify-otp');
        Route::post('resend-otp', [VendorRegistrationController::class, 'resendOtp'])
            ->middleware('throttle:3,1')->name('resend-otp');
    });

    // Self-service banker signup ("Join as Banker"). Public: no auth, no
    // admin approval gate. Same phone-OTP gate as vendors above — the
    // account stays inactive until the 6-digit code sent at signup is
    // confirmed, then the banker logs in to the existing Banker workspace.
    // See BankerRegistrationService.
    Route::prefix('public/bankers')->name('public.bankers.')->group(function (): void {
        Route::post('register', [BankerRegistrationController::class, 'store'])
            ->middleware('throttle:5,1')->name('register');
        Route::post('verify-otp', [BankerRegistrationController::class, 'verifyOtp'])
            ->middleware('throttle:10,1')->name('verify-otp');
        Route::post('resend-otp', [BankerRegistrationController::class, 'resendOtp'])
            ->middleware('throttle:3,1')->name('resend-otp');
    });

    // Public referral lead capture (Phase 4). Unauthenticated by design —
    // honeypot + captcha carry the anti-spam burden instead. Throttled
    // tighter than login since it's unauthenticated and money-adjacent.
    Route::post('public/leads', [PublicLeadController::class, 'store'])
        ->middleware('throttle:20,60')
        ->name('public.leads.store');

    // Public website: product catalogue, preliminary eligibility estimate and
    // inquiry submission (anonymous, or linked to a customer's own account
    // when they send their bearer token). Rate-limited: unauthenticated.
    Route::prefix('public')->name('public.')->group(function (): void {
        Route::get('loan-products', [PublicCatalogController::class, 'products'])->name('products.index');
        Route::get('loan-products/{slug}', [PublicCatalogController::class, 'product'])->name('products.show');
        Route::post('eligibility', [PublicCatalogController::class, 'eligibility'])
            ->middleware('throttle:public-eligibility')->name('eligibility');
        Route::post('contact', [PublicEngagementController::class, 'contact'])
            ->middleware('throttle:public-contact')->name('contact');
        Route::post('newsletter', [PublicEngagementController::class, 'subscribe'])
            ->middleware('throttle:public-contact')->name('newsletter');
        // Offer popup / landing page / lead form for guest visitors (see OfferService).
        Route::get('offers/popup', [PublicOfferController::class, 'popup'])->name('offers.popup');
        Route::post('offers/events', [PublicOfferController::class, 'event'])
            ->middleware('throttle:public-offer-events')->name('offers.events');
        Route::post('offers/callback', [PublicOfferController::class, 'callback'])
            ->middleware('throttle:public-offer-lead')->name('offers.callback');
        Route::get('offers/{slug}', [PublicOfferController::class, 'show'])->name('offers.show');
        Route::get('offers/{slug}/image', [PublicOfferController::class, 'image'])->name('offers.image');
        Route::post('offers/{slug}/leads', [PublicOfferController::class, 'lead'])
            ->middleware('throttle:public-offer-lead')->name('offers.lead');
        Route::post('inquiries', [PublicInquiryController::class, 'store'])
            ->middleware('throttle:public-inquiry')->name('inquiries.store');
    });

    // Customer portal sign-up / sign-in. A separate door from /auth/login:
    // it authenticates `customer` accounts only (and the staff login refuses
    // them), so a customer login can never open a CRM workspace.
    Route::prefix('customer/auth')->name('customer.auth.')->group(function (): void {
        Route::post('register', [CustomerAuthController::class, 'register'])
            ->middleware('throttle:customer-register')->name('register');
        Route::post('login', [CustomerAuthController::class, 'login'])
            ->middleware('throttle:sign-in')->name('login');
    });

    Route::middleware(['auth:sanctum', 'auth.active'])->group(function (): void {
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::post('auth/password', [AuthController::class, 'updatePassword'])->name('auth.password.update');
        // Everything below is CRM-only. Customers (public-website accounts)
        // hold a valid Sanctum token too, so `staff` must fence them out of
        // every route that follows; they only get /auth/me, logout and
        // password above plus their own /customer/* group further down.
        Route::middleware('staff')->group(function (): void {
        Route::put('auth/preferences', [AuthController::class, 'updatePreferences'])->name('auth.preferences.update');
        Route::get('me/lead-referral-link', [AuthController::class, 'leadReferralLink'])->name('me.lead-referral-link');

        // Native-app push registration. The mobile client posts its FCM
        // token here after login and deletes it on logout (see PushService).
        Route::post('me/device-tokens', [DeviceTokenController::class, 'store'])->name('me.device-tokens.store');
        Route::delete('me/device-tokens', [DeviceTokenController::class, 'destroy'])->name('me.device-tokens.destroy');

        // Global search (Phase 1). Any authenticated user may search — no
        // `role:`/`permission:` gate here, results are scoped to the
        // searcher's own visibility inside SearchService itself, the same
        // way the Leads/Users list pages are.
        Route::get('search', [SearchController::class, 'index'])->name('search');

        // Connector module (Phase 5). Independent of the reporting hierarchy.
        Route::prefix('connectors')->name('connectors.')
            ->middleware('role:connector')
            ->group(function (): void {
                Route::get('dashboard', [ConnectorController::class, 'dashboard'])->name('dashboard');
                Route::get('profile', [ConnectorController::class, 'profile'])->name('profile.show');
                Route::put('profile', [ConnectorController::class, 'updateProfile'])->name('profile.update');
                Route::get('network', [ConnectorController::class, 'network'])->name('network');
                Route::get('commissions', [ConnectorController::class, 'commissions'])->name('commissions');
                Route::post('payouts', [ConnectorController::class, 'requestPayout'])->name('payouts.store');
                Route::get('payouts', [ConnectorController::class, 'payoutHistory'])->name('payouts.index');

                // Leadership network: scope is enforced in ConnectorNetworkService
                // (own downline only), never from client-supplied ids.
                Route::prefix('network')->name('network.')->group(function (): void {
                    Route::get('overview', [ConnectorNetworkController::class, 'overview'])->name('overview');
                    Route::get('root', [ConnectorNetworkController::class, 'root'])->name('root');
                    Route::get('children', [ConnectorNetworkController::class, 'children'])->name('children');
                    Route::get('search', [ConnectorNetworkController::class, 'search'])->name('search');
                    Route::get('members/{member}', [ConnectorNetworkController::class, 'member'])
                        ->whereNumber('member')->name('member');
                    Route::get('members/{member}/path', [ConnectorNetworkController::class, 'path'])
                        ->whereNumber('member')->name('member.path');
                    Route::get('journey', [ConnectorNetworkController::class, 'journey'])->name('journey');
                    Route::get('promotions', [ConnectorNetworkController::class, 'promotions'])->name('promotions');
                    Route::get('growth', [ConnectorNetworkController::class, 'growth'])->name('growth');
                    Route::get('activity', [ConnectorNetworkController::class, 'activity'])->name('activity');
                    Route::get('performance', [ConnectorNetworkController::class, 'performance'])->name('performance');
                    Route::get('referral', [ConnectorNetworkController::class, 'referral'])->name('referral');
                });
            });

        // Administrator view of every connector network.
        Route::prefix('super-admin/network')->name('super-admin.network.')
            ->middleware('role:super_admin')
            ->group(function (): void {
                Route::get('overview', [ConnectorNetworkController::class, 'adminOverview'])->name('overview');
                Route::get('children', [ConnectorNetworkController::class, 'children'])->name('children');
                Route::get('search', [ConnectorNetworkController::class, 'search'])->name('search');
                Route::get('members/{member}', [ConnectorNetworkController::class, 'member'])
                    ->whereNumber('member')->name('member');
                Route::get('members/{member}/path', [ConnectorNetworkController::class, 'path'])
                    ->whereNumber('member')->name('member.path');
                Route::get('promotions', [ConnectorNetworkController::class, 'promotions'])->name('promotions');
                Route::get('growth', [ConnectorNetworkController::class, 'growth'])->name('growth');
                Route::get('performance', [ConnectorNetworkController::class, 'performance'])->name('performance');
            });

        // Affiliate module (Phase 3). Independent of the reporting hierarchy,
        // like Connector and Banker.
        Route::prefix('affiliates')->name('affiliates.')
            ->middleware('role:affiliate')
            ->group(function (): void {
                Route::get('dashboard', [AffiliateController::class, 'dashboard'])->name('dashboard');
                Route::get('profile', [AffiliateController::class, 'profile'])->name('profile.show');
                Route::put('profile', [AffiliateController::class, 'updateProfile'])->name('profile.update');
                Route::get('referrals', [AffiliateController::class, 'referrals'])->name('referrals');
                Route::get('commissions', [AffiliateController::class, 'commissions'])->name('commissions');
                Route::post('payouts', [AffiliateController::class, 'requestPayout'])->name('payouts.store');
                Route::get('payouts', [AffiliateController::class, 'payoutHistory'])->name('payouts.index');
            });

        // Super Admin dashboard. Platform-wide, unscoped.
        Route::prefix('super-admin')->name('super-admin.')
            ->middleware('role:super_admin')
            ->group(function (): void {
                Route::get('dashboard', [SuperAdminController::class, 'dashboard'])->name('dashboard');
            });

        // Super Admin affiliate payouts + the read-only affiliate list
        // (Phase 6) — also opened up to the Accounts role (see
        // AffiliatePayoutPolicy): the Commission pages show each
        // affiliate's accrued/paid totals via this same `index`, and
        // deciding payouts is exactly what that role exists for. Only
        // `update` (editing an affiliate's commission_rate/status) stays
        // Super Admin only, split into its own group below.
        // Registered before the `{affiliate}` wildcard group so "payouts"
        // is never swallowed by it regardless of order (the wildcard is
        // numeric-constrained too, so this is belt-and-braces).
        Route::prefix('super-admin/affiliates')->name('super-admin.affiliates.')
            ->middleware('role:super_admin,accounts')
            ->group(function (): void {
                Route::get('payouts', [SuperAdminAffiliateController::class, 'payouts'])->name('payouts.index');
                Route::post('payouts/{payout}/approve', [SuperAdminAffiliateController::class, 'approvePayout'])
                    ->whereNumber('payout')->name('payouts.approve');
                Route::post('payouts/{payout}/mark-paid', [SuperAdminAffiliateController::class, 'markPayoutPaid'])
                    ->whereNumber('payout')->name('payouts.mark-paid');
                Route::post('payouts/{payout}/reject', [SuperAdminAffiliateController::class, 'rejectPayout'])
                    ->whereNumber('payout')->name('payouts.reject');

                Route::get('/', [SuperAdminAffiliateController::class, 'index'])->name('index');
                Route::get('{affiliate}', [SuperAdminAffiliateController::class, 'show'])
                    ->whereNumber('affiliate')->name('show');
            });

        Route::prefix('super-admin/affiliates')->name('super-admin.affiliates.')
            ->middleware('role:super_admin')
            ->group(function (): void {
                Route::put('{affiliate}', [SuperAdminAffiliateController::class, 'update'])
                    ->whereNumber('affiliate')->name('update');
            });

        // Super Admin connector payouts + the read-only connector list —
        // same split as affiliates above: shared with Accounts, only
        // `update` stays Super Admin only.
        Route::prefix('super-admin/connectors')->name('super-admin.connectors.')
            ->middleware('role:super_admin,accounts')
            ->group(function (): void {
                Route::get('payouts', [SuperAdminConnectorController::class, 'payouts'])->name('payouts.index');
                Route::post('payouts/{payout}/approve', [SuperAdminConnectorController::class, 'approvePayout'])
                    ->whereNumber('payout')->name('payouts.approve');
                Route::post('payouts/{payout}/mark-paid', [SuperAdminConnectorController::class, 'markPayoutPaid'])
                    ->whereNumber('payout')->name('payouts.mark-paid');
                Route::post('payouts/{payout}/reject', [SuperAdminConnectorController::class, 'rejectPayout'])
                    ->whereNumber('payout')->name('payouts.reject');

                Route::get('/', [SuperAdminConnectorController::class, 'index'])->name('index');
                Route::get('{connector}', [SuperAdminConnectorController::class, 'show'])
                    ->whereNumber('connector')->name('show');
            });

        Route::prefix('super-admin/connectors')->name('super-admin.connectors.')
            ->middleware('role:super_admin')
            ->group(function (): void {
                Route::put('{connector}', [SuperAdminConnectorController::class, 'update'])
                    ->whereNumber('connector')->name('update');
            });

        // Accounting ledger (Phase 2) — read-only, the real backend behind
        // the frontend's former mock SEED_LEDGER. Opened up to the Accounts
        // role alongside Super Admin (see LedgerPolicy).
        Route::prefix('super-admin/ledger')->name('super-admin.ledger.')
            ->middleware('role:super_admin,accounts')
            ->group(function (): void {
                Route::get('/', [LedgerController::class, 'index'])
                    ->middleware('permission:commissions.view')->name('index');
            });

        // Accounts module — finance/accounts staff (see AccountsService).
        // Independent of the reporting hierarchy, like Connector/Banker.
        // The dashboard aggregates across every payee; the payout/
        // commission/ledger queues themselves are the same
        // super-admin/affiliates, super-admin/connectors and
        // super-admin/ledger endpoints above, just also role-gated to
        // 'accounts' — no business logic is duplicated here.
        Route::prefix('accounts')->name('accounts.')
            ->middleware('role:accounts')
            ->group(function (): void {
                Route::get('dashboard', [AccountsController::class, 'dashboard'])->name('dashboard');
                Route::get('profile', [AccountsController::class, 'profile'])->name('profile.show');
                Route::put('profile', [AccountsController::class, 'updateProfile'])->name('profile.update');
            });

        // Banker module. Independent of the reporting hierarchy, like Connector.
        Route::prefix('bankers')->name('bankers.')
            ->middleware('role:banker')
            ->group(function (): void {
                Route::get('dashboard', [BankerController::class, 'dashboard'])->name('dashboard');
                Route::get('profile', [BankerController::class, 'profile'])->name('profile.show');
                Route::put('profile', [BankerController::class, 'updateProfile'])->name('profile.update');
            });

        // Telecaller module. Independent of the reporting hierarchy, like Connector and Banker.
        Route::prefix('telecallers')->name('telecallers.')
            ->middleware('role:telecaller')
            ->group(function (): void {
                Route::get('dashboard', [TelecallerController::class, 'dashboard'])->name('dashboard');
                Route::get('profile', [TelecallerController::class, 'profile'])->name('profile.show');
                Route::put('profile', [TelecallerController::class, 'updateProfile'])->name('profile.update');
                Route::get('follow-ups', [TelecallerFollowUpController::class, 'pending'])->name('follow-ups.index');
            });

        // Vendor module. Independent of the reporting hierarchy, like
        // Connector/Banker. Phase 2 added the dashboard; Phase 3 adds the
        // Vendor Certification wizard (draft → images → submit → certificate)
        // and its geocoding proxy. Loan-request endpoints land in Phase 4.
        Route::prefix('vendors')->name('vendors.')
            ->middleware('role:vendor')
            ->group(function (): void {
                Route::get('dashboard', [VendorController::class, 'dashboard'])->name('dashboard');

                // Map-step geocoding proxy (reverse / forward / suggest).
                Route::get('geocode', GeocodeController::class)->name('geocode');

                Route::prefix('certifications')->name('certifications.')->group(function (): void {
                    Route::get('/', [VendorCertificationController::class, 'index'])->name('index');
                    Route::get('metadata', [VendorCertificationController::class, 'metadata'])->name('metadata');

                    // Single open draft.
                    Route::get('draft', [VendorCertificationController::class, 'draft'])->name('draft.show');
                    Route::put('draft', [VendorCertificationController::class, 'saveDraft'])->name('draft.update');

                    // Step-4 images (staged on the draft).
                    Route::post('images', [VendorCertificationController::class, 'uploadImage'])->name('images.store');
                    Route::delete('images/{image}', [VendorCertificationController::class, 'deleteImage'])
                        ->whereNumber('image')->name('images.destroy');

                    // Submit the draft → completed certification.
                    Route::post('/', [VendorCertificationController::class, 'submit'])->name('submit');

                    // One owned certification + its certificate + its files.
                    Route::get('{certification}', [VendorCertificationController::class, 'show'])
                        ->whereNumber('certification')->name('show');
                    Route::get('{certification}/certificate', [VendorCertificationController::class, 'certificate'])
                        ->whereNumber('certification')->name('certificate');
                    Route::get('{certification}/images/{image}', [VendorCertificationController::class, 'showImage'])
                        ->whereNumber('certification')->whereNumber('image')->name('images.show');
                });
            });

        // Employee module (Phase 6). Self-scoped; leaf of the reporting hierarchy.
        Route::prefix('employees')->name('employees.')
            ->middleware('role:employee')
            ->group(function (): void {
                Route::get('dashboard', [EmployeeController::class, 'dashboard'])->name('dashboard');
                Route::get('profile', [EmployeeController::class, 'profile'])->name('profile.show');
                Route::put('profile', [EmployeeController::class, 'updateProfile'])->name('profile.update');
                Route::get('team', [EmployeeController::class, 'team'])->name('team');
            });

        // Relationship Manager module (Phase 7). Self-scoped to their own team.
        Route::prefix('relationship-managers')->name('relationship-managers.')
            ->middleware('role:relationship_manager')
            ->group(function (): void {
                Route::get('dashboard', [RelationshipManagerController::class, 'dashboard'])->name('dashboard');
                Route::get('profile', [RelationshipManagerController::class, 'profile'])->name('profile.show');
                Route::put('profile', [RelationshipManagerController::class, 'updateProfile'])->name('profile.update');
                Route::get('employees', [RelationshipManagerController::class, 'employees'])->name('employees');
                Route::get('connectors', [RelationshipManagerController::class, 'connectors'])->name('connectors');
                // KYC review queue (Phase 5, Part B) — documents on this RM's
                // own leads, filtered to KYC-relevant document types.
                Route::get('kyc-documents', [RelationshipManagerController::class, 'kycDocuments'])->name('kyc-documents');
            });

        // Manager module (Phase 8). Scoped to their own RMs and employees.
        Route::prefix('managers')->name('managers.')
            ->middleware('role:manager')
            ->group(function (): void {
                Route::get('dashboard', [ManagerController::class, 'dashboard'])->name('dashboard');
                Route::get('profile', [ManagerController::class, 'profile'])->name('profile.show');
                Route::put('profile', [ManagerController::class, 'updateProfile'])->name('profile.update');
                Route::get('relationship-managers', [ManagerController::class, 'relationshipManagers'])
                    ->name('relationship-managers.index');
                Route::post('relationship-managers', [ManagerController::class, 'storeRelationshipManager'])
                    ->name('relationship-managers.store');
                Route::put('relationship-managers/{relationship_manager}', [ManagerController::class, 'updateRelationshipManager'])
                    ->whereNumber('relationship_manager')
                    ->name('relationship-managers.update');
                Route::get('employees', [ManagerController::class, 'employees'])->name('employees');
                Route::put('employees/{employee}/reassign', [ManagerController::class, 'reassignEmployee'])
                    ->whereNumber('employee')
                    ->name('employees.reassign');
            });

        // Loan management workflow (Phase 9). Visibility is hierarchy-scoped
        // inside the repository; policies decide what each role may do.
        Route::prefix('leads')->name('leads.')->group(function (): void {
            Route::get('metadata', [LeadController::class, 'metadata'])->name('metadata');
            Route::get('assignable-users', [LeadController::class, 'assignableUsers'])->name('assignable-users');
            Route::get('/', [LeadController::class, 'index'])
                ->middleware('permission:leads.view')->name('index');
            Route::post('/', [LeadController::class, 'store'])
                ->middleware('permission:leads.create')->name('store');
            Route::get('{lead}', [LeadController::class, 'show'])
                ->whereNumber('lead')->middleware('permission:leads.view')->name('show');
            Route::put('{lead}', [LeadController::class, 'update'])
                ->whereNumber('lead')->middleware('permission:leads.edit')->name('update');
            Route::delete('{lead}', [LeadController::class, 'destroy'])
                ->whereNumber('lead')->middleware('permission:leads.delete')->name('destroy');
            Route::post('{lead}/assign', [LeadController::class, 'assign'])
                ->whereNumber('lead')->middleware('permission:leads.edit')->name('assign');
            Route::post('{lead}/status', [LeadController::class, 'updateStatus'])
                ->whereNumber('lead')->middleware('permission:leads.edit')->name('status');
            Route::post('{lead}/match', [LeadController::class, 'match'])
                ->whereNumber('lead')->middleware('permission:leads.edit')->name('match');
            Route::post('{lead}/pd-complete', [LeadController::class, 'completePd'])
                ->whereNumber('lead')->middleware('permission:leads.edit')->name('pd-complete');
            Route::get('{lead}/pd', [LeadController::class, 'showPd'])->whereNumber('lead')->name('pd.show');
            Route::post('{lead}/pd', [LeadController::class, 'submitPd'])
                ->whereNumber('lead')->middleware('permission:leads.edit')->name('pd.store');
            Route::get('{lead}/documents', [DocumentController::class, 'index'])->whereNumber('lead')->name('documents.index');
            Route::post('{lead}/documents', [DocumentController::class, 'store'])->whereNumber('lead')->name('documents.store');
            Route::get('{lead}/access-requests', [LeadAccessRequestController::class, 'forLead'])
                ->whereNumber('lead')->name('access-requests.index');
            Route::post('{lead}/access-requests', [LeadAccessRequestController::class, 'store'])
                ->whereNumber('lead')->name('access-requests.store');
            Route::get('{lead}/follow-ups', [LeadFollowUpController::class, 'index'])
                ->whereNumber('lead')->name('follow-ups.index');
            Route::post('{lead}/follow-ups', [LeadFollowUpController::class, 'store'])
                ->whereNumber('lead')->name('follow-ups.store');
            Route::get('{lead}/telecaller-follow-ups', [TelecallerFollowUpController::class, 'index'])
                ->whereNumber('lead')->name('telecaller-follow-ups.index');
            Route::post('{lead}/telecaller-follow-ups', [TelecallerFollowUpController::class, 'store'])
                ->whereNumber('lead')->name('telecaller-follow-ups.store');
        });

        // Customer Management (Phase 3). Shared by every authenticated role
        // (row-scoped: own + linked-via-visible-lead), unlike Leads which
        // simply resolves to `permission:leads.*` — Customers gets its own
        // module so it can be granted independently. {@see CustomerService}
        // for the hierarchy-scoping reuse from LeadService.
        Route::prefix('customers')->name('customers.')->group(function (): void {
            Route::get('/', [CustomerController::class, 'index'])
                ->middleware('permission:customers.view')->name('index');
            Route::post('/', [CustomerController::class, 'store'])
                ->middleware('permission:customers.create')->name('store');

            // Registered before the numeric-constrained {customer} wildcard
            // below for clarity, though `whereNumber` already means
            // "documents" can never be swallowed by it regardless of order.
            Route::get('documents/{document}/download', [CustomerDocumentController::class, 'download'])
                ->whereNumber('document')->name('documents.download');
            Route::post('documents/{document}/verify', [CustomerDocumentController::class, 'verify'])
                ->whereNumber('document')->middleware('permission:customers.edit')->name('documents.verify');
            Route::post('documents/{document}/reject', [CustomerDocumentController::class, 'reject'])
                ->whereNumber('document')->middleware('permission:customers.edit')->name('documents.reject');

            Route::get('{customer}', [CustomerController::class, 'show'])
                ->whereNumber('customer')->middleware('permission:customers.view')->name('show');
            Route::put('{customer}', [CustomerController::class, 'update'])
                ->whereNumber('customer')->middleware('permission:customers.edit')->name('update');
            Route::delete('{customer}', [CustomerController::class, 'destroy'])
                ->whereNumber('customer')->middleware('permission:customers.delete')->name('destroy');
            Route::post('{customer}/link-lead', [CustomerController::class, 'linkLead'])
                ->whereNumber('customer')->middleware('permission:customers.edit')->name('link-lead');
            Route::post('{customer}/unlink-lead', [CustomerController::class, 'unlinkLead'])
                ->whereNumber('customer')->middleware('permission:customers.edit')->name('unlink-lead');
            Route::get('{customer}/notes', [CustomerNoteController::class, 'index'])
                ->whereNumber('customer')->middleware('permission:customers.view')->name('notes.index');
            Route::post('{customer}/notes', [CustomerNoteController::class, 'store'])
                ->whereNumber('customer')->middleware('permission:customers.edit')->name('notes.store');
            Route::get('{customer}/interactions', [CustomerInteractionController::class, 'index'])
                ->whereNumber('customer')->middleware('permission:customers.view')->name('interactions.index');
            Route::get('{customer}/documents', [CustomerDocumentController::class, 'index'])
                ->whereNumber('customer')->middleware('permission:customers.view')->name('documents.index');
            Route::post('{customer}/documents', [CustomerDocumentController::class, 'store'])
                ->whereNumber('customer')->middleware('permission:customers.edit')->name('documents.store');
        });

        // Tasks (Phase 4). Shared by every authenticated role, row-scoped
        // (own + team via UserHierarchyService — see EloquentTaskRepository).
        // Also backs the Relationship Manager module's Activities tabs
        // (Calls/Meetings/Tasks/Reminders) via the `assigned_to=team` filter
        // — that is a filtered view over this same API, not a separate
        // feature. {@see TaskService}.
        Route::prefix('tasks')->name('tasks.')->group(function (): void {
            Route::get('counts', [TaskController::class, 'counts'])
                ->middleware('permission:tasks.view')->name('counts');
            Route::get('/', [TaskController::class, 'index'])
                ->middleware('permission:tasks.view')->name('index');
            Route::post('/', [TaskController::class, 'store'])
                ->middleware('permission:tasks.create')->name('store');
            Route::get('{task}', [TaskController::class, 'show'])
                ->whereNumber('task')->middleware('permission:tasks.view')->name('show');
            Route::put('{task}', [TaskController::class, 'update'])
                ->whereNumber('task')->middleware('permission:tasks.edit')->name('update');
            Route::delete('{task}', [TaskController::class, 'destroy'])
                ->whereNumber('task')->middleware('permission:tasks.delete')->name('destroy');
            Route::post('{task}/complete', [TaskController::class, 'complete'])
                ->whereNumber('task')->middleware('permission:tasks.edit')->name('complete');
            Route::post('{task}/cancel', [TaskController::class, 'cancel'])
                ->whereNumber('task')->middleware('permission:tasks.edit')->name('cancel');
            Route::post('{task}/reschedule', [TaskController::class, 'reschedule'])
                ->whereNumber('task')->middleware('permission:tasks.edit')->name('reschedule');
        });

        // Banker follow-up completion — separate prefix since it acts on the
        // follow-up itself, not a lead (same shape as access-requests below).
        Route::prefix('follow-ups')->name('follow-ups.')->group(function (): void {
            Route::post('{follow_up}/complete', [LeadFollowUpController::class, 'complete'])
                ->whereNumber('follow_up')->name('complete');
        });

        // Telecaller follow-up completion/reschedule — separate table/prefix
        // from the Banker log above, kept fully independent.
        Route::prefix('telecaller-follow-ups')->name('telecaller-follow-ups.')->group(function (): void {
            Route::post('{follow_up}/complete', [TelecallerFollowUpController::class, 'complete'])
                ->whereNumber('follow_up')->name('complete');
            Route::post('{follow_up}/reschedule', [TelecallerFollowUpController::class, 'reschedule'])
                ->whereNumber('follow_up')->name('reschedule');
        });

        // Banker access-request approve/reject workflow.
        Route::prefix('access-requests')->name('access-requests.')->group(function (): void {
            Route::get('/', [LeadAccessRequestController::class, 'pending'])->name('pending');
            Route::post('{access_request}/approve', [LeadAccessRequestController::class, 'approve'])
                ->whereNumber('access_request')->name('approve');
            Route::post('{access_request}/reject', [LeadAccessRequestController::class, 'reject'])
                ->whereNumber('access_request')->name('reject');
        });

        Route::prefix('documents')->name('documents.')->group(function (): void {
            Route::get('{document}/download', [DocumentController::class, 'download'])
                ->whereNumber('document')->name('download');
            // KYC review (Phase 5, Part B) — distinct from the `customers/
            // documents/{document}/verify|reject` routes above, which act on
            // the separate CustomerDocument model/table.
            Route::post('{document}/verify', [DocumentController::class, 'verify'])
                ->whereNumber('document')->name('verify');
            Route::post('{document}/reject', [DocumentController::class, 'reject'])
                ->whereNumber('document')->name('reject');
            Route::delete('{document}', [DocumentController::class, 'destroy'])
                ->whereNumber('document')->name('destroy');
        });

        // Approval Center (Phase 5, Part A) — Banker/Lead/Document approval
        // types. The Access type is served by access-requests above.
        Route::prefix('approvals')->name('approvals.')->group(function (): void {
            Route::get('/', [ApprovalController::class, 'index'])->name('index');
            Route::post('/', [ApprovalController::class, 'store'])->name('store');
            Route::get('{approval}', [ApprovalController::class, 'show'])
                ->whereNumber('approval')->name('show');
            Route::post('{approval}/approve', [ApprovalController::class, 'approve'])
                ->whereNumber('approval')->name('approve');
            Route::post('{approval}/reject', [ApprovalController::class, 'reject'])
                ->whereNumber('approval')->name('reject');
            Route::get('{approval}/comments', [ApprovalController::class, 'comments'])
                ->whereNumber('approval')->name('comments.index');
            Route::post('{approval}/comments', [ApprovalController::class, 'storeComment'])
                ->whereNumber('approval')->name('comments.store');
        });

        Route::prefix('banks')->name('banks.')->group(function (): void {
            Route::get('/', [BankCriteriaController::class, 'index'])
                ->middleware('permission:banking.view')->name('index');
            Route::post('/', [BankCriteriaController::class, 'store'])
                ->middleware('permission:banking.create')->name('store');
            Route::get('{bank}', [BankCriteriaController::class, 'show'])
                ->whereNumber('bank')->middleware('permission:banking.view')->name('show');
            Route::put('{bank}', [BankCriteriaController::class, 'update'])
                ->whereNumber('bank')->middleware('permission:banking.edit')->name('update');
            Route::delete('{bank}', [BankCriteriaController::class, 'destroy'])
                ->whereNumber('bank')->middleware('permission:banking.delete')->name('destroy');
        });

        Route::prefix('notifications')->name('notifications.')->group(function (): void {
            Route::get('/', [NotificationController::class, 'index'])
                ->middleware('permission:notifications.view')->name('index');
            Route::post('read-all', [NotificationController::class, 'markAllRead'])
                ->middleware('permission:notifications.edit')->name('read-all');
            Route::post('{notification}/read', [NotificationController::class, 'markRead'])
                ->whereNumber('notification')->middleware('permission:notifications.edit')->name('read');
        });

        Route::get('reports/dashboard', [ReportController::class, 'dashboard'])
            ->middleware('permission:reports.view')->name('reports.dashboard');

        Route::prefix('audit-logs')->name('audit-logs.')->group(function (): void {
            Route::get('/', [AuditLogController::class, 'index'])
                ->middleware('permission:audit_logs.view')->name('index');
            Route::get('{audit_log}', [AuditLogController::class, 'show'])
                ->whereNumber('audit_log')->middleware('permission:audit_logs.view')->name('show');
        });

        // Platform settings (Phase 1) — General, Matching Engine,
        // Notifications, Security. Singleton document; Super Admin only, at
        // both the route (`role:`) and Policy (SettingsPolicy) layer, same
        // stacked `role:` + `permission:` shape as the module-scoped groups
        // above.
        Route::prefix('settings')->name('settings.')
            ->middleware('role:super_admin')
            ->group(function (): void {
                Route::get('/', [SettingsController::class, 'show'])
                    ->middleware('permission:settings.view')->name('show');
                Route::put('general', [SettingsController::class, 'updateGeneral'])
                    ->middleware('permission:settings.edit')->name('general');
                Route::put('matching-engine', [SettingsController::class, 'updateMatchingEngine'])
                    ->middleware('permission:settings.edit')->name('matching-engine');
                Route::put('notifications', [SettingsController::class, 'updateNotifications'])
                    ->middleware('permission:settings.edit')->name('notifications');
                Route::put('security', [SettingsController::class, 'updateSecurity'])
                    ->middleware('permission:settings.edit')->name('security');
            });

        // Permissions matrix (Phase 0). Super Admin only, at both the route
        // (role:) and the Policy (PermissionPolicy) layer.
        Route::prefix('permissions')->name('permissions.')
            ->middleware('role:super_admin')
            ->group(function (): void {
                Route::get('matrix', [PermissionController::class, 'matrix'])->name('matrix');
                Route::put('{role}/{module}/{action}', [PermissionController::class, 'update'])->name('update');
            });

        Route::prefix('users')->name('users.')->group(function (): void {
            Route::get('/', [UserController::class, 'index'])
                ->middleware('permission:users.view')->name('index');
            Route::get('{user}', [UserController::class, 'show'])
                ->middleware('permission:users.view')->name('show');
            Route::post('/', [UserController::class, 'store'])
                ->middleware('permission:users.create')->name('store');
            Route::put('{user}', [UserController::class, 'update'])
                ->middleware('permission:users.edit')->name('update');
            Route::delete('{user}', [UserController::class, 'destroy'])
                ->middleware('permission:users.delete')->name('destroy');
        });

        // Offer lead generation: offers, popup settings and analytics (super admin only).
        Route::prefix('super-admin/offers')->name('super-admin.offers.')
            ->middleware('role:super_admin')
            ->group(function (): void {
                Route::get('meta', [SuperAdminOfferController::class, 'meta'])->name('meta');
                Route::get('settings', [SuperAdminOfferController::class, 'settings'])->name('settings.show');
                Route::put('settings', [SuperAdminOfferController::class, 'updateSettings'])->name('settings.update');
                Route::get('analytics', [SuperAdminOfferController::class, 'analytics'])->name('analytics');
                Route::get('/', [SuperAdminOfferController::class, 'index'])->name('index');
                Route::post('/', [SuperAdminOfferController::class, 'store'])->name('store');
                Route::get('{offer}', [SuperAdminOfferController::class, 'show'])->whereNumber('offer')->name('show');
                Route::put('{offer}', [SuperAdminOfferController::class, 'update'])->whereNumber('offer')->name('update');
                Route::delete('{offer}', [SuperAdminOfferController::class, 'destroy'])->whereNumber('offer')->name('destroy');
                Route::post('{offer}/image', [SuperAdminOfferController::class, 'uploadImage'])->whereNumber('offer')->name('image.store');
                Route::delete('{offer}/image', [SuperAdminOfferController::class, 'removeImage'])->whereNumber('offer')->name('image.destroy');
            });

        // Telecaller verification desk: customer documents, KYC files, bank accounts and website messages that a
        // person still has to check. Telecaller and Super Admin only (repeated inside the service).
        Route::prefix('telecallers/verification')->name('telecallers.verification.')
            ->middleware('role:telecaller,super_admin')
            ->group(function (): void {
                Route::get('summary', [TelecallerVerificationController::class, 'summary'])->name('summary');
                Route::get('documents', [TelecallerVerificationController::class, 'documents'])->name('documents.index');
                Route::get('documents/{id}/download', [TelecallerVerificationController::class, 'downloadDocument'])->whereNumber('id')->name('documents.download');
                Route::post('documents/{id}/verify', [TelecallerVerificationController::class, 'verifyDocument'])->whereNumber('id')->name('documents.verify');
                Route::post('documents/{id}/reject', [TelecallerVerificationController::class, 'rejectDocument'])->whereNumber('id')->name('documents.reject');
                Route::get('kyc', [TelecallerVerificationController::class, 'kyc'])->name('kyc.index');
                Route::get('kyc/{id}/download', [TelecallerVerificationController::class, 'downloadKyc'])->whereNumber('id')->name('kyc.download');
                Route::post('kyc/{id}/verify', [TelecallerVerificationController::class, 'verifyKyc'])->whereNumber('id')->name('kyc.verify');
                Route::post('kyc/{id}/reject', [TelecallerVerificationController::class, 'rejectKyc'])->whereNumber('id')->name('kyc.reject');
                Route::get('bank-accounts', [TelecallerVerificationController::class, 'banks'])->name('banks.index');
                Route::post('bank-accounts/{id}/verify', [TelecallerVerificationController::class, 'verifyBank'])->whereNumber('id')->name('banks.verify');
                Route::get('messages', [TelecallerVerificationController::class, 'messages'])->name('messages.index');
                Route::post('messages/{id}/handled', [TelecallerVerificationController::class, 'handleMessage'])->whereNumber('id')->name('messages.handled');
            });

        // Customer Inquiries queue — website + customer-portal leads that
        // are not yet with a Manager. Telecaller and Super Admin ONLY; every
        // other role (Manager, Banker, RM, ...) gets a 403 here, and the same
        // check is repeated in InquiryQueueService.
        Route::prefix('inquiries')->name('inquiries.')
            ->middleware('role:telecaller,super_admin')
            ->group(function (): void {
                Route::get('/', [InquiryController::class, 'index'])->name('index');
                Route::get('meta', [InquiryController::class, 'meta'])->name('meta');
                Route::get('stats', [InquiryController::class, 'stats'])->name('stats');
                Route::get('routing-rules', [InquiryController::class, 'routingRules'])->name('routing-rules.index');
                Route::put('routing-rules/{department}', [InquiryController::class, 'setRoutingRule'])
                    ->middleware('role:super_admin')->name('routing-rules.update');
                Route::get('{inquiry}', [InquiryController::class, 'show'])->whereNumber('inquiry')->name('show');
                Route::post('{inquiry}/claim', [InquiryController::class, 'claim'])->whereNumber('inquiry')->name('claim');
                Route::put('{inquiry}/status', [InquiryController::class, 'updateStatus'])->whereNumber('inquiry')->name('status');
                Route::post('{inquiry}/activities', [InquiryController::class, 'addActivity'])->whereNumber('inquiry')->name('activities.store');
                Route::get('{inquiry}/managers', [InquiryController::class, 'managers'])->whereNumber('inquiry')->name('managers');
                Route::post('{inquiry}/assign', [InquiryController::class, 'assign'])->whereNumber('inquiry')->name('assign');
            });
        });

        // Customer portal. `role:customer` only — staff tokens get 403. Every
        // handler resolves data through the caller's own customer record.
        Route::prefix('customer')->name('customer.')
            ->middleware('role:customer')
            ->group(function (): void {
                Route::put('profile', [CustomerAuthController::class, 'updateProfile'])->name('profile.update');
                // Profile section: personal details, KYC, bank, UPI, communication, security, closing the account.
                Route::get('profile', [CustomerProfileController::class, 'show'])->name('profile.show');
                Route::get('profile/prefill', [CustomerProfileController::class, 'prefill'])->name('profile.prefill');
                Route::patch('profile/details', [CustomerProfileController::class, 'updateDetails'])->name('profile.details');
                Route::put('profile/addresses', [CustomerProfileController::class, 'updateAddresses'])->name('profile.addresses');
                Route::post('profile/photo', [CustomerProfileController::class, 'uploadPhoto'])
                    ->middleware('throttle:portal-upload')->name('profile.photo.store');
                Route::get('profile/photo', [CustomerProfileController::class, 'photo'])->name('profile.photo.show');
                Route::delete('profile/photo', [CustomerProfileController::class, 'removePhoto'])->name('profile.photo.destroy');
                Route::get('kyc', [CustomerProfileController::class, 'kyc'])->name('kyc.index');
                Route::post('kyc/{type}', [CustomerProfileController::class, 'uploadKyc'])
                    ->middleware('throttle:portal-upload')->name('kyc.store');
                Route::get('kyc/documents/{document}/download', [CustomerProfileController::class, 'downloadKyc'])
                    ->whereNumber('document')->name('kyc.download');
                Route::get('bank-accounts', [CustomerProfileController::class, 'banks'])->name('banks.index');
                Route::post('bank-accounts', [CustomerProfileController::class, 'addBank'])
                    ->middleware('throttle:portal-write')->name('banks.store');
                Route::post('bank-accounts/{id}/primary', [CustomerProfileController::class, 'primaryBank'])
                    ->whereNumber('id')->name('banks.primary');
                Route::delete('bank-accounts/{id}', [CustomerProfileController::class, 'deleteBank'])
                    ->whereNumber('id')->name('banks.destroy');
                Route::get('upi-ids', [CustomerProfileController::class, 'upi'])->name('upi.index');
                Route::post('upi-ids', [CustomerProfileController::class, 'addUpi'])
                    ->middleware('throttle:portal-write')->name('upi.store');
                Route::post('upi-ids/{id}/primary', [CustomerProfileController::class, 'primaryUpi'])
                    ->whereNumber('id')->name('upi.primary');
                Route::delete('upi-ids/{id}', [CustomerProfileController::class, 'deleteUpi'])
                    ->whereNumber('id')->name('upi.destroy');
                Route::get('communication', [CustomerProfileController::class, 'communication'])->name('communication.show');
                Route::put('communication', [CustomerProfileController::class, 'updateCommunication'])->name('communication.update');
                Route::get('security/sessions', [CustomerProfileController::class, 'sessions'])->name('security.sessions');
                Route::delete('security/sessions/others', [CustomerProfileController::class, 'signOutOthers'])->name('security.sessions.others');
                Route::get('data-export', [CustomerProfileController::class, 'export'])->name('data.export');
                Route::post('account/deletion-request', [CustomerProfileController::class, 'requestDeletion'])
                    ->middleware('throttle:portal-write')->name('account.deletion.store');
                Route::delete('account/deletion-request', [CustomerProfileController::class, 'cancelDeletion'])->name('account.deletion.destroy');
                Route::post('account/deactivate', [CustomerProfileController::class, 'deactivate'])
                    ->middleware('throttle:portal-write')->name('account.deactivate');
                Route::get('dashboard', [CustomerPortalController::class, 'dashboard'])->name('dashboard');
                Route::get('applications', [CustomerPortalController::class, 'applications'])->name('applications.index');
                Route::post('applications', [CustomerPortalController::class, 'apply'])
                    ->middleware('throttle:portal-write')->name('applications.store');
                Route::get('applications/{lead}', [CustomerPortalController::class, 'application'])
                    ->whereNumber('lead')->name('applications.show');
                Route::post('applications/{lead}/documents', [CustomerPortalController::class, 'uploadDocument'])
                    ->whereNumber('lead')->middleware('throttle:portal-upload')->name('applications.documents.store');
                Route::post('otp/send', [CustomerPortalController::class, 'sendOtp'])
                    ->middleware('throttle:portal-write')->name('otp.send');
                Route::post('otp/verify', [CustomerPortalController::class, 'verifyOtp'])
                    ->middleware('throttle:portal-write')->name('otp.verify');
                Route::get('documents', [CustomerPortalController::class, 'documents'])->name('documents.index');
                Route::get('documents/{document}/download', [CustomerPortalController::class, 'downloadDocument'])
                    ->whereNumber('document')->name('documents.download');
                Route::get('notifications', [CustomerPortalController::class, 'notifications'])->name('notifications.index');
                Route::post('notifications/read-all', [CustomerPortalController::class, 'markAllNotificationsRead'])->name('notifications.read-all');
                Route::post('notifications/{notification}/read', [CustomerPortalController::class, 'markNotificationRead'])
                    ->whereNumber('notification')->name('notifications.read');
            });
    });
});
