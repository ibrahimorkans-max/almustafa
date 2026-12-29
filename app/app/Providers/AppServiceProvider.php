<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Access\PermissionCatalog;
use App\Domain\Auth\ActorContext;
use App\Domain\Auth\ApiTokenGuard;
use App\Domain\Auth\AuthContextBinder;
use App\Domain\Auth\SessionService;
use App\Domain\Auth\TenantAwareUserProvider;
use App\Domain\Banking\Mailbox;
use App\Domain\Banking\ProviderMailbox;
use App\Domain\Gate\GatePolicy;
use App\Domain\Gate\WeighModes;
use App\Domain\Hr\Attendance\DeviceClock;
use App\Domain\Hr\Attendance\IntegrityVerifier;
use App\Domain\Hr\Attendance\UnconfiguredIntegrityVerifier;
use App\Domain\Messaging\SenderIdentities;
use App\Domain\Ops\OpsAlerts;
use App\Domain\Saas\CustomerAccess;
use App\Domain\Saas\DataVisibility;
use App\Domain\Saas\PlanLimits;
use App\Domain\Security\TestingMode;
use App\Domain\Sync\SyncRegistry;
use App\Domain\Tenancy\Exceptions\MissingTenantContext;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Usage\MeterOutsideCalls;
use App\Filament\Pages\SwitchContext;
use App\Filament\Support\FieldRules;
use App\Http\Middleware\EnsureWebAuthSession;
use App\Http\Middleware\RequireWorkingEntityForCreate;
use App\Livewire\PrefillCreateFormHook;
use App\Livewire\PrintScreenHook;
use App\Models\Accounts;
use App\Models\Alert;
use App\Models\AuthSession;
use App\Models\Claims\Claim;
use App\Models\DailyWages;
use App\Models\Documents\DocumentTemplate;
use App\Models\Documents\GeneratedDocument;
use App\Models\Gate\DeductionRule;
use App\Models\Gate\GateEntry;
use App\Models\Gate\LabParameter;
use App\Models\Gate\Scale;
use App\Models\Hr;
use App\Models\Inventory;
use App\Models\LoginAccount;
use App\Models\Masters;
use App\Models\Pricing\MarkupSetting;
use App\Models\Pricing\PriceList;
use App\Models\Procurement\PaddyRequirement;
use App\Models\Procurement\Quote;
use App\Models\Procurement\Sauda;
use App\Models\Production;
use App\Models\Sales\DispatchOrder;
use App\Models\Sales\SalesBill;
use App\Policies;
use App\Support\TenantFeatureFlags;
use Filament\Actions\StaticAction;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\FileUpload;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\BaseFilter;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\ComponentHookRegistry;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Livewire wires up component hooks when it boots, which is before this provider boots: register
        // them here, or real requests never see them (tests reboot Livewire and would hide that).
        ComponentHookRegistry::register(PrintScreenHook::class);
        ComponentHookRegistry::register(PrefillCreateFormHook::class);
        // The real mailboxes (Gmail, Outlook, IMAP); tests bind a fake.
        $this->app->booted(fn () => DataVisibility::register());
        $this->app->bind(Mailbox::class, ProviderMailbox::class);

        // Per request / per job state (flushed between Octane requests and queue jobs).
        $this->app->scoped(TestingMode::class);
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(GatePolicy::class);
        $this->app->scoped(WeighModes::class);
        $this->app->scoped(TenantFeatureFlags::class);
        $this->app->scoped(SenderIdentities::class);
        $this->app->scoped(PlanLimits::class);
        $this->app->scoped(CustomerAccess::class);
        $this->app->scoped(ActorContext::class);
        $this->app->scoped(SyncRegistry::class);
        $this->app->scoped(DeviceClock::class);
        $this->app->singleton(Google2FA::class);
        // Play Integrity / App Attest verification needs the mill's own credentials; until then: "unverified".
        $this->app->bindIf(IntegrityVerifier::class, UnconfiguredIntegrityVerifier::class);
    }

    public function boot(): void
    {
        // Every upload: a photo is made smaller on the device before it is sent (at most 2000 pixels a side), so a
        // phone camera's 5–12 MB picture goes up as a few hundred KB, quickly and within the limits, even on mobile
        // data. Small pictures and PDFs are sent as they are.
        FileUpload::configureUsing(fn (FileUpload $upload) => $upload
            ->imageResizeMode('contain')->imageResizeTargetWidth('2000')->imageResizeTargetHeight('2000')->imageResizeUpscale(false));

        // Only the configured proxy may say who the visitor is (TRUSTED_PROXIES); nobody else's
        // X-Forwarded-For is believed, so a visitor cannot pretend to be on the mill's network.
        $proxies = (array) config('ricemill.security.trusted_proxies', []);
        if ($proxies !== []) {
            TrustProxies::at($proxies);
            TrustProxies::withHeaders(SymfonyRequest::HEADER_X_FORWARDED_FOR | SymfonyRequest::HEADER_X_FORWARDED_HOST
                | SymfonyRequest::HEADER_X_FORWARDED_PORT | SymfonyRequest::HEADER_X_FORWARDED_PROTO);
        }

        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
        Model::preventAccessingMissingAttributes(! $this->app->isProduction());
        // Times are stored in UTC; every screen shows them in Pakistan time unless a column says otherwise.
        TextColumn::configureUsing(fn (TextColumn $column) => $column->timezone('Asia/Karachi'));
        TextEntry::configureUsing(fn (TextEntry $entry) => $entry->timezone('Asia/Karachi'));
        // Every form field: plain text only, a sensible length, and e-mail / phone / CNIC formats by name.
        FieldRules::register();
        // Every label (fields, columns, filters, buttons, record details) in the chosen language: the English text is
        // the key in lang/<code>.json, and a label made from a field's name ("Registration no") is looked up too.
        foreach ([Component::class, \Filament\Infolists\Components\Component::class, Column::class,
            BaseFilter::class, StaticAction::class] as $component) {
            $component::configureUsing(fn ($c) => method_exists($c, 'translateLabel') ? $c->translateLabel() : null);
        }

        $this->registerAuth();
        $this->registerRateLimits();
        $this->registerQueueContextReset();
        $this->registerUsageMeter();
        $this->registerOpsAlerts();
        $this->registerFriendlyContextErrors();

        Password::defaults(fn () => Password::min((int) config('ricemill.auth.password_min_length'))
            ->letters()->mixedCase()->numbers()->symbols());
    }

    private function registerAuth(): void
    {
        Auth::provider('tenant-eloquent', fn ($app, array $config) => new TenantAwareUserProvider(
            $app['hash'],
            $config['model'],
            $app->make(TenantContext::class),
            $app->make(AuthContextBinder::class),
        ));

        Auth::viaRequest('ricemill-token', fn (Request $request) => $this->app->make(ApiTokenGuard::class)($request));

        // Master data lives in App\Models\Masters, outside policy auto-discovery.
        foreach ([
            Masters\Party::class => Policies\Masters\PartyPolicy::class,
            Masters\Vehicle::class => Policies\Masters\VehiclePolicy::class,
            Masters\Driver::class => Policies\Masters\DriverPolicy::class,
            Masters\Product::class => Policies\Masters\ProductPolicy::class,
            Masters\PaddyVariety::class => Policies\Masters\PaddyVarietyPolicy::class,
            Masters\Brand::class => Policies\Masters\BrandPolicy::class,
            Masters\Godown::class => Policies\Masters\GodownPolicy::class,
            Masters\TaxRate::class => Policies\Masters\TaxRatePolicy::class,
            Masters\PartyBankAccount::class => Policies\PartyBankAccountPolicy::class,
            PaddyRequirement::class => Policies\Phase3\PaddyRequirementPolicy::class,
            Quote::class => Policies\Phase3\QuotePolicy::class,
            Sauda::class => Policies\Phase3\SaudaPolicy::class,
            GateEntry::class => Policies\Phase3\GateEntryPolicy::class,
            Scale::class => Policies\Phase3\ScalePolicy::class,
            DeductionRule::class => Policies\Phase3\DeductionRulePolicy::class,
            LabParameter::class => Policies\Phase3\LabParameterPolicy::class,
            Inventory\StockBalance::class => Policies\Phase4\StockBalancePolicy::class,
            Inventory\StockEntry::class => Policies\Phase4\StockEntryPolicy::class,
            Inventory\Requisition::class => Policies\Phase4\RequisitionPolicy::class,
            Inventory\StockCount::class => Policies\Phase4\StockCountPolicy::class,
            Inventory\PaddyStockEntry::class => Policies\Phase4\PaddyStockEntryPolicy::class,
            Production\ProductionBatch::class => Policies\Phase4\ProductionBatchPolicy::class,
            Inventory\PaddyLot::class => Policies\Production\PaddyLotPolicy::class,
            Inventory\StockMovement::class => Policies\Production\StockMovementPolicy::class,
            Masters\GodownType::class => Policies\Production\GodownTypePolicy::class,
            Production\OutturnStandard::class => Policies\Phase4\OutturnStandardPolicy::class,
            Alert::class => Policies\Phase4\AlertPolicy::class,
            Accounts\Voucher::class => Policies\Phase5\VoucherPolicy::class,
            Accounts\PurchaseBill::class => Policies\Phase5\PurchaseBillPolicy::class,
            Accounts\Payment::class => Policies\Phase5\PaymentPolicy::class,
            Accounts\BankFile::class => Policies\Phase5\BankFilePolicy::class,
            Accounts\BankStatementLine::class => Policies\Phase5\BankStatementLinePolicy::class,
            Accounts\PeriodLock::class => Policies\Phase5\PeriodLockPolicy::class,
            Accounts\LedgerAccount::class => Policies\Phase5\LedgerAccountPolicy::class,
            DispatchOrder::class => Policies\Phase6\DispatchOrderPolicy::class,
            SalesBill::class => Policies\Phase6\SalesBillPolicy::class,
            Claim::class => Policies\Phase7\ClaimPolicy::class,
            PriceList::class => Policies\Phase7\PriceListPolicy::class,
            MarkupSetting::class => Policies\Phase7\MarkupSettingPolicy::class,
            Hr\Employee::class => Policies\Hr\EmployeePolicy::class,
            Hr\Department::class => Policies\Hr\HrMasterPolicy::class,
            Hr\Designation::class => Policies\Hr\HrMasterPolicy::class,
            Hr\SalaryComponent::class => Policies\Hr\SalaryComponentPolicy::class,
            Hr\SalaryStructure::class => Policies\Hr\SalaryStructurePolicy::class,
            Hr\EmployeeDocument::class => Policies\Hr\EmployeeDocumentPolicy::class,
            // Read with hr.employee.view; punches and device requests are never edited through forms.
            Hr\AttendanceLog::class => Policies\Hr\EmployeeDocumentPolicy::class,
            Hr\EmployeeDevice::class => Policies\Hr\EmployeeDocumentPolicy::class,
            Hr\Site::class => Policies\Hr\HrMasterPolicy::class,
            Hr\Shift::class => Policies\Hr\HrMasterPolicy::class,
            Hr\Holiday::class => Policies\Hr\HrMasterPolicy::class,
            Hr\LeaveType::class => Policies\Hr\HrMasterPolicy::class,
            Hr\LeaveRequest::class => Policies\Hr\LeaveRequestPolicy::class,
            Hr\LeaveLedgerEntry::class => Policies\Hr\EmployeeDocumentPolicy::class,
            Hr\Advance::class => Policies\Hr\PayrollPolicy::class,
            Hr\PieceWorkEntry::class => Policies\Hr\PieceWorkPolicy::class,
            Hr\AllowanceRule::class => Policies\Hr\PayrollRulePolicy::class,
            Hr\PayAdjustment::class => Policies\Hr\PayrollPolicy::class,
            Hr\PayrollRun::class => Policies\Hr\PayrollPolicy::class,
            Hr\PayrollItem::class => Policies\Hr\PayrollPolicy::class,
            Hr\Reimbursement::class => Policies\Hr\ReimbursementPolicy::class,
            Hr\ContractorBill::class => Policies\Hr\ContractorBillPolicy::class,
            Accounts\ExpenseCategory::class => Policies\Hr\ExpenseCategoryPolicy::class,
            Accounts\Expense::class => Policies\Hr\ExpenseCategoryPolicy::class,
            Accounts\PaperRecord::class => Policies\Accounts\PaperRecordPolicy::class,
            Accounts\ExpenseBudget::class => Policies\Hr\ExpenseCategoryPolicy::class,
            Accounts\RecurringExpense::class => Policies\Hr\RecurringExpensePolicy::class,
            GeneratedDocument::class => Policies\Hr\DocumentPolicy::class,
            DocumentTemplate::class => Policies\Hr\DocumentTemplatePolicy::class,
            DailyWages\DailyWageCategory::class => Policies\DailyWages\DailyWageMasterPolicy::class,
            DailyWages\DailyWageGroup::class => Policies\DailyWages\DailyWageMasterPolicy::class,
            DailyWages\DailyWageSheet::class => Policies\DailyWages\DailyWageSheetPolicy::class,
        ] as $model => $policy) {
            Gate::policy($model, $policy);
        }

        // Permission codes ("deal.approve") are answered from the account's role grants.
        Gate::before(function ($user, string $ability): ?bool {
            if ($user instanceof LoginAccount && PermissionCatalog::exists($ability)) {
                return $user->hasPermission($ability);
            }

            return null;
        });

        // Web logout ends the matching auth session.
        Event::listen(Logout::class, function (Logout $event): void {
            $request = request();
            $sessionId = $request->hasSession() ? $request->session()->get(EnsureWebAuthSession::SESSION_KEY) : null;
            if ($sessionId === null || ! $event->user instanceof LoginAccount) {
                return;
            }

            $session = $this->app->make(TenantContext::class)->runAsSystem(fn () => AuthSession::query()->find($sessionId));
            if ($session !== null && $session->login_account_id === $event->user->getAuthIdentifier()) {
                $this->app->make(SessionService::class)->revoke($session, 'logout');
            }
        });
    }

    private function registerRateLimits(): void
    {
        RateLimiter::for('api-login', fn (Request $request) => [
            Limit::perMinute(20)->by('ip:'.$request->ip()),
            Limit::perMinute(5)->by('user:'.mb_strtolower((string) $request->input('username')).'|'.$request->ip()),
        ]);

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)
            ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));
    }

    /**
     * Long-running workers must never carry one job's entity into the next. A job on the
     * `sync` connection runs inline inside the current request, whose context must survive it.
     */
    /** Every outside call (HTTP) and every e-mail sent is recorded as service usage (App\Domain\Usage). */
    private function registerUsageMeter(): void
    {
        Event::listen([ResponseReceived::class, ConnectionFailed::class, MessageSent::class], MeterOutsideCalls::class);
    }

    private function registerQueueContextReset(): void
    {
        $reset = function (JobProcessing|JobProcessed $event): void {
            if ($event->connectionName === 'sync') {
                return;
            }
            $this->app->make(TenantContext::class)->clear();
            $this->app->make(ActorContext::class)->clear();
        };

        Event::listen(JobProcessing::class, $reset);
        Event::listen(JobProcessed::class, $reset);
    }

    /**
     * A button pressed by an Owner in "All firms" mode that has to write into one firm explains
     * itself instead of showing an error page. Nothing is written; the rule itself stays.
     */
    private function registerFriendlyContextErrors(): void
    {
        \Livewire\on('exception', function ($component, Throwable $e, callable $stopPropagation): void {
            if ($e instanceof MissingTenantContext) {
                Notification::make()->title(RequireWorkingEntityForCreate::MESSAGE)->warning()->persistent()
                    ->actions([NotificationAction::make('switch')->label('Switch entity')->url(SwitchContext::getUrl())])
                    ->send();
                $stopPropagation();
            }
        });
    }

    /** A failed scheduled task or queued job alerts the Owners / Super Admins (ops monitoring). */
    private function registerOpsAlerts(): void
    {
        $alert = fn (string $what, string $detail) => $this->app->make(OpsAlerts::class)->raise('ops_failure', 'critical',
            mb_substr("Failed: {$what}", 0, 200), mb_substr($detail, 0, 1000), ['task' => $what]);

        Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event) use ($alert): void {
            if ($event->task->exitCode !== null && $event->task->exitCode !== 0) {
                $alert((string) ($event->task->description ?? $event->task->command), "Exit code {$event->task->exitCode}. See storage/logs.");
            }
        });
        Event::listen(ScheduledTaskFailed::class, fn (ScheduledTaskFailed $event) => $alert(
            (string) ($event->task->description ?? $event->task->command), $event->exception->getMessage()));
        Event::listen(JobFailed::class, fn (JobFailed $event) => $alert($event->job->resolveName(), $event->exception->getMessage()));
    }
}
