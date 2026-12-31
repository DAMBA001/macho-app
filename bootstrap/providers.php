<?php

use App\Providers\AccountSecurityServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\BillingServiceProvider;
use App\Providers\Modules\DeveloperServiceProvider;
use App\Providers\Modules\ExchangeServiceProvider;
use App\Providers\Modules\FoundationServiceProvider;
use App\Providers\Modules\HotspotServiceProvider;
use App\Providers\Modules\ImportsServiceProvider;
use App\Providers\Modules\InvoicingServiceProvider;
use App\Providers\Modules\MessagingServiceProvider;
use App\Providers\Modules\NetworkServiceProvider;
use App\Providers\Modules\OperationsServiceProvider;
use App\Providers\Modules\PackagesServiceProvider;
use App\Providers\Modules\PaymentsServiceProvider;
use App\Providers\Modules\PlatformServiceProvider;
use App\Providers\Modules\PortalServiceProvider;
use App\Providers\Modules\RadiusServiceProvider;
use App\Providers\Modules\ReportingServiceProvider;
use App\Providers\Modules\SessionsServiceProvider;
use App\Providers\Modules\StaffServiceProvider;
use App\Providers\Modules\SubscribersServiceProvider;
use App\Providers\Modules\SupportServiceProvider;
use App\Providers\Modules\VouchersServiceProvider;
use App\Providers\Modules\WorkspaceServiceProvider;
use App\Providers\MonitoringServiceProvider;

return [
    AppServiceProvider::class,
    AccountSecurityServiceProvider::class,
    BillingServiceProvider::class,
    FoundationServiceProvider::class,
    WorkspaceServiceProvider::class,
    StaffServiceProvider::class,
    PackagesServiceProvider::class,
    SubscribersServiceProvider::class,
    NetworkServiceProvider::class,
    RadiusServiceProvider::class,
    SessionsServiceProvider::class,
    PaymentsServiceProvider::class,
    MessagingServiceProvider::class,
    InvoicingServiceProvider::class,
    HotspotServiceProvider::class,
    VouchersServiceProvider::class,
    PortalServiceProvider::class,
    SupportServiceProvider::class,
    OperationsServiceProvider::class,
    ReportingServiceProvider::class,
    ExchangeServiceProvider::class,
    ImportsServiceProvider::class,
    DeveloperServiceProvider::class,
    PlatformServiceProvider::class,
    MonitoringServiceProvider::class,
];
