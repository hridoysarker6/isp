<?php

declare(strict_types=1);

use App\Domain\Operations\HealthController;
use App\Http\Controllers\Admin\ApprovalController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\BillingController;
use App\Http\Controllers\Admin\CollectorController as AdminCollectorController;
use App\Http\Controllers\Admin\ComplianceController;
use App\Http\Controllers\Admin\DeviceController as AdminDeviceController;
use App\Http\Controllers\Admin\GatewayController;
use App\Http\Controllers\Admin\IncomingController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\ResellerController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\RouterController;
use App\Http\Controllers\Admin\ServiceController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SmsController;
use App\Http\Controllers\Admin\TicketController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WebsiteController;
use App\Http\Controllers\Auth\StepUpController;
use App\Http\Controllers\Central\AccountController;
use App\Http\Controllers\Central\ApplicationController;
use App\Http\Controllers\Central\DashboardController as CentralDashboardController;
use App\Http\Controllers\Central\GatewayWebhookController;
use App\Http\Controllers\Central\HomeController;
use App\Http\Controllers\Central\LoginController as CentralLoginController;
use App\Http\Controllers\Central\PlanController as CentralPlanController;
use App\Http\Controllers\Central\PlatformAuditController as CentralAuditController;
use App\Http\Controllers\Central\RegisterController;
use App\Http\Controllers\Central\StaffController;
use App\Http\Controllers\Central\SubscriptionController;
use App\Http\Controllers\Central\TenantController as CentralTenantController;
use App\Http\Controllers\Collector\DeviceController as CollectorDeviceController;
use App\Http\Controllers\Collector\HomeController as CollectorHomeController;
use App\Http\Controllers\Core\CustomerController;
use App\Http\Controllers\Core\CustomerExtrasController;
use App\Http\Controllers\Core\ImportController;
use App\Http\Controllers\Core\OrgController;
use App\Http\Controllers\Core\PackageController;
use App\Http\Controllers\Core\TargetController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\LanguageController;
use App\Http\Controllers\PayPageController;
use App\Http\Controllers\Reseller\PortalController as ResellerPortalController;
use App\Http\Controllers\SiteController;
use App\Http\Middleware\EnsurePlatformUserActive;
use Illuminate\Support\Facades\Route;

// Uptime probe for any host; touches only shared parts.
Route::get('health', HealthController::class)->name('health');

// Our own admin: only on the central host, with its own guard (docs/13 §১১). Registered first so
// this host never falls through to the tenant lookup below.
Route::domain((string) config('tenancy.central_host'))->name('central.')->group(function () {
    Route::post('hooks/{provider}/{token}', GatewayWebhookController::class)->middleware('throttle:120,1')->name('hooks');
    Route::get('login', [CentralLoginController::class, 'create'])->name('login');
    Route::post('login', [CentralLoginController::class, 'store'])->name('login.store');

    Route::middleware(['auth:platform', EnsurePlatformUserActive::class])->group(function () {
        Route::get('/', fn () => redirect('/dashboard'))->name('home');
        Route::get('dashboard', [CentralDashboardController::class, 'index'])->name('dashboard');
        Route::get('plans', [CentralPlanController::class, 'index'])->name('plans');
        Route::post('plans', [CentralPlanController::class, 'store'])->name('plans.store');
        Route::put('plans/{plan}', [CentralPlanController::class, 'update'])->whereNumber('plan')->name('plans.update');
        Route::get('audit', [CentralAuditController::class, 'index'])->name('audit');
        Route::post('tenants/{tenant}/plan', [CentralTenantController::class, 'changePlan'])->name('tenants.plan');
        Route::post('tenants/{tenant}/cancel', [CentralTenantController::class, 'cancel'])->name('tenants.cancel');
        Route::post('tenants/{tenant}/extend', [CentralTenantController::class, 'extend'])->name('tenants.extend');
        Route::get('subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions');
        Route::get('staff', [StaffController::class, 'index'])->name('staff');
        Route::post('staff', [StaffController::class, 'store'])->middleware('throttle:20,1')->name('staff.store');
        Route::put('staff/{user}', [StaffController::class, 'update'])->whereNumber('user')->name('staff.update');
        Route::put('staff/{user}/password', [StaffController::class, 'password'])->whereNumber('user')->middleware('throttle:10,1')->name('staff.password');
        Route::get('account', [AccountController::class, 'show'])->name('account');
        Route::put('account', [AccountController::class, 'profile'])->name('account.profile');
        Route::put('account/password', [AccountController::class, 'password'])->middleware('throttle:6,1')->name('account.password');
        Route::post('logout', [CentralLoginController::class, 'destroy'])->name('logout');
        Route::get('tenants', [CentralTenantController::class, 'index'])->name('tenants');
        Route::get('tenants/{tenant}', [CentralTenantController::class, 'show'])->name('tenants.show');
        Route::post('tenants/{tenant}/paid', [CentralTenantController::class, 'markPaid'])->name('tenants.paid');
        Route::post('tenants/{tenant}/impersonate', [CentralTenantController::class, 'impersonate'])->name('tenants.impersonate');

        Route::get('applications', [ApplicationController::class, 'index'])->name('applications');
        Route::get('applications/{application}', [ApplicationController::class, 'show'])->whereNumber('application')->name('applications.show');
        Route::post('applications/{application}/approve', [ApplicationController::class, 'approve'])->whereNumber('application')->name('applications.approve');
        Route::post('applications/{application}/reject', [ApplicationController::class, 'reject'])->whereNumber('application')->name('applications.reject');
        Route::post('applications/{application}/retry', [ApplicationController::class, 'retry'])->whereNumber('application')->name('applications.retry');
    });
});

// The public side of the platform: an ISP asks to join here. Nothing is created until staff approve (docs/17 Phase 6).
Route::domain((string) config('tenancy.base_domain'))->group(function () {
    Route::get('/', HomeController::class)->name('site.home');
    Route::get('register', [RegisterController::class, 'create'])->name('register');
    Route::get('register/slug', [RegisterController::class, 'slug'])->middleware('throttle:60,1')->name('register.slug');
    Route::post('register', [RegisterController::class, 'store'])->middleware('throttle:5,10')->name('register.store');
    Route::get('register/sent', [RegisterController::class, 'sent'])->name('register.sent');
    Route::get('register/verify/{token}', [RegisterController::class, 'verify'])->middleware('throttle:20,1')->name('register.verify');
});

// Every other page belongs to one ISP: the tenant comes from the host (docs/14 §1).
Route::middleware(['tenant', 'tenant.locale', 'readonly.guard', 'impersonation.guard'])->group(function () {
    // The ISP's public page: packages, services, contacts. Staff sign in from there (or go to /dashboard).
    Route::get('/', [SiteController::class, 'show'])->name('home');
    Route::get('site/logo', [SiteController::class, 'logo'])->name('site.logo');
    Route::post('language', LanguageController::class)->middleware('throttle:30,1')->name('language');

    // Support staff arrive here with a one-time link made on the central host.
    Route::get('impersonate/{token}', [ImpersonationController::class, 'enter'])->name('impersonation.enter');

    // The page a limited customer opens from an SMS: a signed link instead of a login (docs/12 §৮).
    Route::get('pay/{uuid}', [PayPageController::class, 'show'])->middleware('signed')->name('pay.show');
    Route::post('pay/{uuid}/claim', [PayPageController::class, 'claim'])->middleware(['signed', 'throttle:6,1'])->name('pay.claim');
    Route::post('pay/{uuid}/online', [PayPageController::class, 'online'])->middleware(['signed', 'throttle:6,1'])->name('pay.online');
    Route::match(['get', 'post'], 'pay/return/{intent}', [PayPageController::class, 'return'])->middleware('throttle:30,1')->whereUuid('intent')->name('pay.return');

    Route::middleware(['auth', 'auth.session', 'session.valid'])->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');
        Route::get('reseller', [ResellerPortalController::class, 'index'])->name('reseller.portal');
        Route::post('reseller/connections/{connection}/recharge', [ResellerPortalController::class, 'recharge'])->whereNumber('connection')->name('reseller.recharge');
        Route::post('reseller/topups', [ResellerPortalController::class, 'topup'])->middleware('throttle:10,1')->name('reseller.topup');
        Route::post('reseller/customers', [ResellerPortalController::class, 'customer'])->middleware('throttle:30,1')->name('reseller.customer');
        Route::post('reseller/connections/{connection}/suspend', [ResellerPortalController::class, 'suspend'])->whereNumber('connection')->name('reseller.suspend');
        Route::post('reseller/connections/{connection}/unsuspend', [ResellerPortalController::class, 'unsuspend'])->whereNumber('connection')->name('reseller.unsuspend');

        // The field app (PWA). The page to add this phone is open to a collector; everything else needs an approved phone.
        Route::get('collector/device', [CollectorDeviceController::class, 'show'])->name('collector.device');
        Route::post('collector/device', [CollectorDeviceController::class, 'request'])->middleware('throttle:6,1')->name('collector.device.request');
        Route::middleware('device.bound')->group(function () {
            Route::get('collector', [CollectorHomeController::class, 'index'])->name('collector.home');
            Route::post('collector/receive', [CollectorHomeController::class, 'receive'])->middleware('throttle:120,1')->name('collector.receive');
            Route::post('collector/sync', [CollectorHomeController::class, 'sync'])->middleware('throttle:30,1')->name('collector.sync');
            Route::post('collector/settlements', [CollectorHomeController::class, 'settle'])->middleware('throttle:10,1')->name('collector.settle');
        });

        Route::post('step-up', [StepUpController::class, 'store'])->name('step-up');
        Route::post('impersonation/stop', [ImpersonationController::class, 'stop'])->name('impersonation.stop');

        Route::get('customers/export', [CustomerExtrasController::class, 'export'])->name('customers.export');
        Route::put('customers/{customer}/tags', [CustomerExtrasController::class, 'tags'])->whereNumber('customer')->name('customers.tags');
        Route::post('customers/{customer}/payment-numbers', [CustomerExtrasController::class, 'addPaymentNumber'])->whereNumber('customer')->name('customers.payment-numbers.store');
        Route::delete('customers/{customer}/payment-numbers/{number}', [CustomerExtrasController::class, 'removePaymentNumber'])->whereNumber(['customer', 'number'])->name('customers.payment-numbers.destroy');
        Route::post('customers/{customer}/documents', [CustomerExtrasController::class, 'upload'])->whereNumber('customer')->name('customers.documents.store');
        Route::get('customers/{customer}/documents/{document}', [CustomerExtrasController::class, 'document'])->whereNumber(['customer', 'document'])->name('customers.documents.show');
        Route::post('customers/{customer}/documents/{document}/approve', [CustomerExtrasController::class, 'approve'])->whereNumber(['customer', 'document'])->name('customers.documents.approve');
        Route::get('customers/{customer}/connections/{connection}', [CustomerExtrasController::class, 'connection'])->whereNumber(['customer', 'connection'])->name('customers.connections.show');
        Route::patch('customers/{customer}/connections/{connection}/status', [CustomerExtrasController::class, 'connectionStatus'])->whereNumber(['customer', 'connection'])->name('customers.connections.status');
        Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::post('customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('customers/{customer}', [CustomerController::class, 'show'])->whereNumber('customer')->name('customers.show');
        Route::patch('customers/{customer}/status', [CustomerController::class, 'status'])->whereNumber('customer')->name('customers.status');

        Route::prefix('admin')->group(function () {
            Route::get('imports', [ImportController::class, 'index'])->name('admin.imports');
            Route::get('imports/sample', [ImportController::class, 'sample'])->name('admin.imports.sample');
            Route::post('imports', [ImportController::class, 'upload'])->name('admin.imports.upload');
            Route::get('imports/{batch}', [ImportController::class, 'show'])->name('admin.imports.show');
            Route::put('imports/{batch}/mapping', [ImportController::class, 'mapping'])->name('admin.imports.mapping');
            Route::post('imports/{batch}/check', [ImportController::class, 'check'])->name('admin.imports.check');
            Route::post('imports/{batch}/commit', [ImportController::class, 'commit'])->name('admin.imports.commit');
            Route::post('imports/{batch}/undo', [ImportController::class, 'undo'])->name('admin.imports.undo');
            Route::get('imports/{batch}/errors', [ImportController::class, 'errors'])->name('admin.imports.errors');
            Route::get('website', [WebsiteController::class, 'index'])->name('admin.website');
            Route::put('website', [WebsiteController::class, 'update'])->name('admin.website.update');
            Route::post('website/logo', [WebsiteController::class, 'logo'])->middleware('throttle:20,1')->name('admin.website.logo');
            Route::delete('website/logo', [WebsiteController::class, 'removeLogo'])->name('admin.website.logo.remove');
            Route::get('org', [OrgController::class, 'index'])->name('admin.org');
            Route::post('org/branches', [OrgController::class, 'branch'])->name('admin.org.branch');
            Route::post('org/zones', [OrgController::class, 'zone'])->name('admin.org.zone');
            Route::post('org/pops', [OrgController::class, 'pop'])->name('admin.org.pop');
            Route::get('packages', [PackageController::class, 'index'])->name('admin.packages');
            Route::post('packages', [PackageController::class, 'store'])->name('admin.packages.store');
            Route::put('packages/{package}/price', [PackageController::class, 'price'])->name('admin.packages.price');
            Route::patch('packages/{package}/status', [PackageController::class, 'status'])->name('admin.packages.status');
            Route::get('users', [UserController::class, 'index'])->name('admin.users');
            Route::post('users', [UserController::class, 'store'])->name('admin.users.store');
            Route::patch('users/{user}/status', [UserController::class, 'status'])->name('admin.users.status');
            Route::put('users/{user}/password', [UserController::class, 'resetPassword'])->name('admin.users.password');
            Route::post('users/{user}/roles', [UserController::class, 'assignRole'])->name('admin.users.roles.assign');
            Route::delete('users/{user}/roles/{role}', [UserController::class, 'revokeRole'])->name('admin.users.roles.revoke');
            Route::get('roles', [RoleController::class, 'index'])->name('admin.roles');
            Route::post('roles', [RoleController::class, 'clone'])->name('admin.roles.clone');
            Route::put('roles/{role}/permission', [RoleController::class, 'permission'])->name('admin.roles.permission');
            Route::put('roles/{role}/limit', [RoleController::class, 'limit'])->name('admin.roles.limit');
            Route::get('settings', [SettingsController::class, 'index'])->name('admin.settings');
            Route::put('settings', [SettingsController::class, 'update'])->name('admin.settings.update');
            Route::get('gateways', [GatewayController::class, 'index'])->name('admin.gateways');
            Route::put('gateways/{provider}', [GatewayController::class, 'save'])->name('admin.gateways.save');
            Route::post('gateways/{provider}/test', [GatewayController::class, 'test'])->middleware('throttle:10,1')->name('admin.gateways.test');
            Route::patch('gateways/{provider}/enabled', [GatewayController::class, 'toggle'])->name('admin.gateways.toggle');
            Route::post('gateways/{provider}/webhook', [GatewayController::class, 'rotate'])->name('admin.gateways.rotate');
            Route::post('settings/preset', [SettingsController::class, 'preset'])->name('admin.settings.preset');
            Route::get('targets', [TargetController::class, 'index'])->name('admin.targets');
            Route::put('targets', [TargetController::class, 'setTarget'])->name('admin.targets.set');
            Route::post('discount-plans', [TargetController::class, 'createPlan'])->name('admin.discount-plans.store');
            Route::patch('discount-plans/{plan}/status', [TargetController::class, 'planStatus'])->name('admin.discount-plans.status');
            Route::get('routers', [RouterController::class, 'index'])->name('admin.routers');
            Route::post('routers', [RouterController::class, 'store'])->name('admin.routers.store');
            Route::get('routers/{router}', [RouterController::class, 'show'])->whereNumber('router')->name('admin.routers.show');
            Route::post('routers/{router}/sync-profiles', [RouterController::class, 'syncProfiles'])->whereNumber('router')->name('admin.routers.sync-profiles');
            Route::post('routers/{router}/sync-secrets', [RouterController::class, 'syncSecrets'])->whereNumber('router')->name('admin.routers.sync-secrets');
            Route::post('routers/{router}/assign', [RouterController::class, 'assign'])->whereNumber('router')->name('admin.routers.assign');
            Route::post('routers/{router}/discover', [RouterController::class, 'discover'])->whereNumber('router')->name('admin.routers.discover');
            Route::post('routers/{router}/reconcile', [RouterController::class, 'reconcile'])->whereNumber('router')->name('admin.routers.reconcile');
            Route::post('routers/{router}/poll', [RouterController::class, 'poll'])->whereNumber('router')->name('admin.routers.poll');
            Route::post('routers/{router}/snapshots', [RouterController::class, 'snapshot'])->whereNumber('router')->name('admin.routers.snapshot');
            Route::post('routers/{router}/snapshots/{snapshot}/rollback', [RouterController::class, 'rollback'])->whereNumber(['router', 'snapshot'])->name('admin.routers.rollback');
            Route::post('routers/{router}/tunnel', [RouterController::class, 'tunnel'])->whereNumber('router')->name('admin.routers.tunnel');
            Route::post('findings/{finding}/adopt', [RouterController::class, 'adopt'])->whereNumber('finding')->name('admin.findings.adopt');
            Route::get('billing', [BillingController::class, 'index'])->name('admin.billing');
            Route::post('billing/generate', [BillingController::class, 'generate'])->name('admin.billing.generate');
            Route::post('billing/invoices', [BillingController::class, 'store'])->name('admin.billing.store');
            Route::post('billing/invoices/{invoice}/void', [BillingController::class, 'void'])->whereNumber('invoice')->name('admin.billing.void');
            Route::post('billing/invoices/{invoice}/credit', [BillingController::class, 'credit'])->whereNumber('invoice')->name('admin.billing.credit');
            Route::post('billing/invoices/{invoice}/write-off', [BillingController::class, 'writeOff'])->whereNumber('invoice')->name('admin.billing.write-off');
            Route::get('reports', [BillingController::class, 'reports'])->name('admin.reports');
            Route::get('payments', [PaymentController::class, 'index'])->name('admin.payments');
            Route::post('payments', [PaymentController::class, 'receive'])->name('admin.payments.receive');
            Route::post('payments/{payment}/reverse', [PaymentController::class, 'reverse'])->whereNumber('payment')->name('admin.payments.reverse');
            Route::post('payments/{payment}/refund', [PaymentController::class, 'refund'])->whereNumber('payment')->name('admin.payments.refund');
            Route::post('connections/{connection}/recharge', [PaymentController::class, 'recharge'])->whereNumber('connection')->name('admin.connections.recharge');
            Route::post('money-accounts', [PaymentController::class, 'account'])->name('admin.money-accounts.store');
            Route::post('teller-sessions', [PaymentController::class, 'openTeller'])->name('admin.teller.open');
            Route::post('teller-sessions/{session}/close', [PaymentController::class, 'closeTeller'])->whereNumber('session')->name('admin.teller.close');
            Route::get('unmatched', [IncomingController::class, 'index'])->name('admin.unmatched');
            Route::post('unmatched/{incoming}/match', [IncomingController::class, 'match'])->whereNumber('incoming')->name('admin.unmatched.match');
            Route::post('unmatched/{incoming}/reject', [IncomingController::class, 'reject'])->whereNumber('incoming')->name('admin.unmatched.reject');
            Route::post('sms-forwarders', [IncomingController::class, 'device'])->name('admin.sms-forwarders.store');
            Route::post('statements', [IncomingController::class, 'statement'])->name('admin.statements.import');
            Route::get('sms', [SmsController::class, 'index'])->name('admin.sms');
            Route::put('sms/templates/{code}', [SmsController::class, 'template'])->name('admin.sms.template');
            Route::post('sms/credit', [SmsController::class, 'topUp'])->name('admin.sms.credit');
            Route::get('compliance', [ComplianceController::class, 'index'])->name('admin.compliance');
            Route::post('compliance/lookup', [ComplianceController::class, 'lookup'])->name('admin.compliance.lookup');
            Route::post('compliance/mappings', [ComplianceController::class, 'mapping'])->name('admin.compliance.mapping');
            Route::post('routers/{router}/test', [RouterController::class, 'test'])->whereNumber('router')->name('admin.routers.test');
            Route::put('routers/{router}/credentials', [RouterController::class, 'credentials'])->whereNumber('router')->name('admin.routers.credentials');
            Route::put('routers/{router}/mode', [RouterController::class, 'mode'])->whereNumber('router')->name('admin.routers.mode');
            Route::put('routers/{router}/write-owner', [RouterController::class, 'writeOwner'])->whereNumber('router')->name('admin.routers.write-owner');
            Route::post('network-commands/{command}/cancel', [RouterController::class, 'cancelCommand'])->whereNumber('command')->name('admin.network-commands.cancel');
            Route::get('service', [ServiceController::class, 'index'])->name('admin.service');
            Route::post('service/dry-run', [ServiceController::class, 'dryRun'])->name('admin.service.dry-run');
            Route::post('service/runs/{run}/approve', [ServiceController::class, 'approve'])->whereNumber('run')->name('admin.service.approve');
            Route::post('service/runs/{run}/cancel', [ServiceController::class, 'cancel'])->whereNumber('run')->name('admin.service.cancel');
            Route::post('service/outages', [ServiceController::class, 'openOutage'])->name('admin.service.outage.open');
            Route::post('service/outages/{outage}/close', [ServiceController::class, 'closeOutage'])->whereNumber('outage')->name('admin.service.outage.close');
            Route::post('service/exemptions/{exemption}/revoke', [ServiceController::class, 'revokeExemption'])->whereNumber('exemption')->name('admin.service.exemption.revoke');
            Route::post('service/promises/{promise}/cancel', [ServiceController::class, 'cancelPromise'])->whereNumber('promise')->name('admin.service.promise.cancel');
            Route::post('service/package-changes/{change}/cancel', [ServiceController::class, 'cancelPackageChange'])->whereNumber('change')->name('admin.service.package.cancel');
            Route::post('connections/{connection}/promise', [ServiceController::class, 'promise'])->whereNumber('connection')->name('admin.connections.promise');
            Route::post('connections/{connection}/exempt', [ServiceController::class, 'exempt'])->whereNumber('connection')->name('admin.connections.exempt');
            Route::post('connections/{connection}/block', [ServiceController::class, 'block'])->whereNumber('connection')->name('admin.connections.block');
            Route::post('connections/{connection}/unblock', [ServiceController::class, 'unblock'])->whereNumber('connection')->name('admin.connections.unblock');
            Route::post('connections/{connection}/pause', [ServiceController::class, 'pause'])->whereNumber('connection')->name('admin.connections.pause');
            Route::post('connections/{connection}/resume', [ServiceController::class, 'resume'])->whereNumber('connection')->name('admin.connections.resume');
            Route::post('connections/{connection}/force-sync', [ServiceController::class, 'forceSync'])->whereNumber('connection')->name('admin.connections.force-sync');
            Route::get('connections/{connection}/package-quote', [ServiceController::class, 'packageQuote'])->whereNumber('connection')->name('admin.connections.package-quote');
            Route::post('connections/{connection}/package', [ServiceController::class, 'packageChange'])->whereNumber('connection')->name('admin.connections.package');
            Route::get('tickets', [TicketController::class, 'index'])->name('admin.tickets');
            Route::post('tickets', [TicketController::class, 'store'])->name('admin.tickets.store');
            Route::post('tickets/{ticket}/assign', [TicketController::class, 'assign'])->whereNumber('ticket')->name('admin.tickets.assign');
            Route::post('tickets/{ticket}/comment', [TicketController::class, 'comment'])->whereNumber('ticket')->name('admin.tickets.comment');
            Route::post('tickets/{ticket}/close', [TicketController::class, 'close'])->whereNumber('ticket')->name('admin.tickets.close');
            Route::get('collectors', [AdminCollectorController::class, 'index'])->name('admin.collectors');
            Route::post('collectors', [AdminCollectorController::class, 'enrol'])->name('admin.collectors.enrol');
            Route::get('collectors/{user}', [AdminCollectorController::class, 'show'])->whereNumber('user')->name('admin.collectors.show');
            Route::patch('collectors/{user}', [AdminCollectorController::class, 'update'])->whereNumber('user')->name('admin.collectors.update');
            Route::post('collectors/{user}/customers', [AdminCollectorController::class, 'assign'])->whereNumber('user')->name('admin.collectors.assign');
            Route::delete('collectors/{user}/customers/{customer}', [AdminCollectorController::class, 'release'])->whereNumber(['user', 'customer'])->name('admin.collectors.release');
            Route::post('settlements/{settlement}/approve', [AdminCollectorController::class, 'approve'])->whereNumber('settlement')->name('admin.settlements.approve');
            Route::post('settlements/{settlement}/dispute', [AdminCollectorController::class, 'dispute'])->whereNumber('settlement')->name('admin.settlements.dispute');
            Route::get('devices', [AdminDeviceController::class, 'index'])->name('admin.devices');
            Route::post('devices/{device}/approve', [AdminDeviceController::class, 'approve'])->whereNumber('device')->name('admin.devices.approve');
            Route::post('devices/{device}/revoke', [AdminDeviceController::class, 'revoke'])->whereNumber('device')->name('admin.devices.revoke');
            Route::get('resellers', [ResellerController::class, 'index'])->name('admin.resellers');
            Route::post('resellers', [ResellerController::class, 'store'])->name('admin.resellers.store');
            Route::get('resellers/{reseller}', [ResellerController::class, 'show'])->whereNumber('reseller')->name('admin.resellers.show');
            Route::patch('resellers/{reseller}', [ResellerController::class, 'update'])->whereNumber('reseller')->name('admin.resellers.update');
            Route::post('resellers/{reseller}/rates', [ResellerController::class, 'rate'])->whereNumber('reseller')->name('admin.resellers.rate');
            Route::delete('resellers/{reseller}/rates/{package}', [ResellerController::class, 'rateRemove'])->whereNumber(['reseller', 'package'])->name('admin.resellers.rate.remove');
            Route::post('resellers/{reseller}/customers', [ResellerController::class, 'assign'])->whereNumber('reseller')->name('admin.resellers.assign');
            Route::delete('resellers/{reseller}/customers/{customer}', [ResellerController::class, 'release'])->whereNumber(['reseller', 'customer'])->name('admin.resellers.release');
            Route::post('resellers/{reseller}/topups', [ResellerController::class, 'topup'])->whereNumber('reseller')->name('admin.resellers.topup');
            Route::post('reseller-topups/{topup}/approve', [ResellerController::class, 'approveTopup'])->whereNumber('topup')->name('admin.resellers.topup.approve');
            Route::post('reseller-topups/{topup}/reject', [ResellerController::class, 'rejectTopup'])->whereNumber('topup')->name('admin.resellers.topup.reject');
            Route::post('resellers/{reseller}/connections/{connection}/recharge', [ResellerController::class, 'recharge'])->whereNumber(['reseller', 'connection'])->name('admin.resellers.recharge');
            Route::post('reseller-recharges/{recharge}/void', [ResellerController::class, 'voidRecharge'])->whereNumber('recharge')->name('admin.resellers.recharge.void');
            Route::post('resellers/{reseller}/logins', [ResellerController::class, 'loginAdd'])->whereNumber('reseller')->name('admin.resellers.login.add');
            Route::patch('resellers/{reseller}/logins/{user}', [ResellerController::class, 'loginActive'])->whereNumber(['reseller', 'user'])->name('admin.resellers.login.active');
            Route::post('resellers/{reseller}/logins/{user}/password', [ResellerController::class, 'loginReset'])->whereNumber(['reseller', 'user'])->name('admin.resellers.login.reset');
            Route::get('audit', [AuditController::class, 'index'])->name('admin.audit');
            Route::get('approvals', [ApprovalController::class, 'index'])->name('admin.approvals');
            Route::post('approvals/{approval}/approve', [ApprovalController::class, 'approve'])->whereAlphaNumeric('approval')->name('admin.approvals.approve');
            Route::post('approvals/{approval}/reject', [ApprovalController::class, 'reject'])->whereAlphaNumeric('approval')->name('admin.approvals.reject');
            Route::post('approvals/{approval}/cancel', [ApprovalController::class, 'cancel'])->whereAlphaNumeric('approval')->name('admin.approvals.cancel');
        });
    });

    require __DIR__.'/auth.php';
    require __DIR__.'/settings.php';
});
