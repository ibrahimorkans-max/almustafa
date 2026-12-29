<?php

declare(strict_types=1);

namespace App\Filament\Resources\Platform;

use App\Domain\Audit\AuditLogger;
use App\Domain\Saas\Billing;
use App\Domain\Saas\CustomerAccess;
use App\Domain\Saas\PaymentPage;
use App\Domain\Saas\PlanLimits;
use App\Domain\Saas\PlatformCompany;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Platform\CustomerResource\Pages;
use App\Filament\Support\Units;
use App\Models\Customer;
use App\Models\Entity;
use App\Models\LoginAccount;
use App\Models\Plan;
use App\Support\Locales;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;
use Filament\Tables\Actions\BulkAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * The platform admin's customers (SaaS): every company using the system, its plan, its trial and its
 * usage. New customers are opened here (or sign up themselves); a trial is extended, an account
 * activated once paid, or paused — its people are signed out and can't sign in until it is reactivated.
 */
class CustomerResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = Customer::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationGroup = 'Platform';

    protected static ?string $navigationLabel = 'Customers';

    protected static ?string $slug = 'platform/customers';

    protected static ?int $navigationSort = 10;

    public const STATUSES = [
        Customer::TRIAL => 'Free trial',
        Customer::ACTIVE => 'Active',
        Customer::PAST_DUE => 'Payment due (read-only)',
        Customer::SUSPENDED => 'Blocked',
        Customer::CANCELLED => 'Closed',
    ];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof LoginAccount && $user->isPlatformAdmin();
    }

    public static function canViewAny(): bool
    {
        return static::canAccess();
    }

    public static function canCreate(): bool
    {
        return static::canAccess();
    }

    public static function canView(Model $record): bool
    {
        return static::canAccess();
    }

    public static function canEdit(Model $record): bool
    {
        return static::canAccess();
    }

    public static function canDelete(Model $record): bool
    {
        return false;   // a customer is closed, never removed: its records stay
    }

    /** @return array<string, string> */
    public static function planOptions(): array
    {
        return Plan::query()->orderBy('sort')->pluck('name', 'id')->all();
    }

    public const LIFETIME_NOTE = 'Active for good: no trial end, no more invoices, never read-only or paused for a bill. You can still pause it yourself.';

    /** @return list<Component> */
    public static function lifetimeForm(): array
    {
        return [
            TextInput::make('paid')->label(__('Paid once (Rs)'))->regex(Units::DECIMAL_2)
                ->default(fn (?Customer $record) => ($p = $record?->plan?->price_paise_lifetime) ? number_format($p / 100, 2, '.', '') : null)
                ->helperText(__('The one-time amount for lifetime access (the plan\'s lifetime price). Empty: given free.')),
            TextInput::make('note')->label(__('Why (kept in the history)'))->required()->maxLength(300)->placeholder(__('Founding customer')),
            Toggle::make('cancel_open')->label(__('Cancel its open invoices'))->default(true),
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function giveLifetime(Customer $customer, array $data): void
    {
        SaasInvoiceResource::run(fn (LoginAccount $by) => app(Billing::class)->grantLifetime($customer, $by, (string) $data['note'], (bool) ($data['cancel_open'] ?? false),
            filled($data['paid'] ?? null) ? Units::rupeesToPaise((string) $data['paid']) : null),
            "{$customer->name} has lifetime access.");
    }

    /** @param  array<string, mixed>  $data */
    public static function endLifetime(Customer $customer, array $data): void
    {
        SaasInvoiceResource::run(fn (LoginAccount $by) => app(Billing::class)->revokeLifetime($customer, $by, (string) $data['note']),
            "Lifetime access ended for {$customer->name}.");
    }

    public const TRIAL_NOTE = 'A free trial of any length for this company and all its mills, from today. Its people use the whole plan until it ends; then they see only the payment page.';

    public static function canSetTrial(Customer $customer): bool
    {
        return ! $customer->isLifetime() && $customer->status !== Customer::CANCELLED && ! self::holdsPlatform($customer);
    }

    /** @return list<Component> */
    public static function trialForm(): array
    {
        return [TextInput::make('days')->label(__('Trial days from today'))->integer()->minValue(1)->maxValue(365)
            ->default((int) config('ricemill.saas.trial_days', 14))->required()->suffix('days')];
    }

    /** @param  array<string, mixed>  $data */
    public static function setTrial(Customer $customer, array $data): void
    {
        $days = (int) $data['days'];
        $customer->update(['status' => Customer::TRIAL, 'trial_ends_at' => now('Asia/Karachi')->addDays($days)->endOfDay()->utc()]);
        app(AuditLogger::class)->record('saas.customer.trial_set', $customer, null, null, ['days' => $days]);
        app(CustomerAccess::class)->forget();
        Notification::make()->success()->title(__(':name: free trial of :days days, until :y.', ['name' => $customer->name, 'days' => $days, 'y' => $customer->trial_ends_at?->timezone('Asia/Karachi')->format('d M Y')]))->send();
    }

    /** Customers only: the product's own company (the product owner's office) is not one. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereNotIn('id', PlatformCompany::customerIds());
    }

    /** The platform's own company: never paused or closed from here. */
    public static function holdsPlatform(Customer $customer): bool
    {
        return LoginAccount::query()->where('is_platform_admin', true)
            ->whereIn('entity_id', Entity::query()->where('customer_id', $customer->id)->select('id'))->exists();
    }

    public static function form(Form $form): Form
    {
        return $form->columns(2)->schema([
            Section::make(__('Company'))->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(160),
                TextInput::make('alias')->label(__('Alias (only you see it)'))->maxLength(120)->helperText(__('Your own name for this account; the customer never sees it.')),
                TextInput::make('contact_name')->label(__('Contact person'))->maxLength(120),
                TextInput::make('phone')->tel()->maxLength(20),
                TextInput::make('email')->email()->maxLength(160),
                Toggle::make('payment_page')->label(__('Shows the payment page'))->helperText(__('Counts when the payment page is shown to selected customers only.')),
                Toggle::make('hide_lab_tests')->label(__('Hides lab tests'))->helperText(__('This customer sees no lab test screens or related functionality.')),
                Toggle::make('hide_weight_scale')->label(__('Hides weight scale'))->helperText(__('This customer sees no weight scale screens or related functionality.')),
                Textarea::make('address')->maxLength(500),
                Textarea::make('notes')->maxLength(2000),
            ]),
            Section::make(__('Subscription'))->columns(3)->schema([
                Select::make('plan_id')->label(__('Plan'))->options(fn () => self::planOptions())->placeholder(__('No plan: everything')),
                Select::make('status')->options(Locales::options(self::STATUSES))->required()->native(false)
                    ->disableOptionWhen(fn (string $value, ?Customer $record) => $record !== null && in_array($value, [Customer::SUSPENDED, Customer::CANCELLED], true) && self::holdsPlatform($record))
                    ->helperText(__('Paused or closed: its people are signed out and cannot sign in.')),
                DateTimePicker::make('trial_ends_at')->label(__('Trial ends'))->seconds(false)->visible(fn ($get) => $get('status') === Customer::TRIAL),
            ]),
        ]);
    }

    /**
     * Ticks or unticks "Payment page" for the customers chosen; showing it to selected customers starts at once.
     *
     * @param  Collection<int, Customer>  $records
     */
    public static function paymentPage(Collection $records, bool $show): void
    {
        foreach ($records as $customer) {
            $customer->update(['payment_page' => $show]);
        }
        if (PaymentPage::mode() !== 'selected') {
            PaymentPage::setMode('selected');
        }
        app(AuditLogger::class)->record('saas.payment_page.'.($show ? 'shown' : 'hidden'), null, null, null, ['customers' => $records->pluck('code')->all()]);
        Notification::make()->success()->title('Payment page '.($show ? 'shown to ' : 'hidden from ').$records->count().' customer(s).')
            ->body(__('The payment page is now shown only to the customers ticked.'))->send();
    }

    public static function table(Table $table): Table
    {
        $usage = fn (Customer $r, string $key) => app(PlanLimits::class)->usage($r->id)[$key];

        return $table
            ->defaultSort('code')
            ->recordUrl(fn (Customer $r) => static::getUrl('view', ['record' => $r]))
            ->columns([
                TextColumn::make('code')->searchable()->sortable(),
                TextColumn::make('name')->description(fn (Customer $r) => trim(($r->contact_name ?? '').' '.($r->phone ?? '')))->searchable()->wrap(),
                TextColumn::make('alias')->label(__('Alias'))->placeholder('—')->searchable()->color('primary')->weight('medium'),
                ToggleColumn::make('payment_page')->label(__('Payment page'))->tooltip(__('Shown to this customer when the payment page is for selected customers only'))
                    ->visible(fn () => PaymentPage::mode() === 'selected'),
                ToggleColumn::make('hide_lab_tests')->label(__('Hide lab tests'))->tooltip(__('This customer sees no lab test functionality at all.')),
                ToggleColumn::make('hide_weight_scale')->label(__('Hide weight scale'))->tooltip(__('This customer sees no weight scale functionality at all.')),
                TextColumn::make('plan.name')->label(__('Plan'))->placeholder(__('Everything')),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state, Customer $r) => match (true) {
                        $r->isLifetime() && $state === Customer::ACTIVE => 'Lifetime',
                        $r->trialEnded() => 'Trial ended',
                        $state === Customer::TRIAL => 'Trial · '.$r->trialDaysLeft().' days left',
                        default => self::STATUSES[$state] ?? $state,
                    })
                    ->color(fn (string $state, Customer $r) => match (true) {
                        $r->isLifetime() && $state === Customer::ACTIVE => 'primary',
                        $r->trialEnded() => 'danger',
                        $state === Customer::ACTIVE => 'success',
                        $state === Customer::TRIAL => 'info',
                        $state === Customer::PAST_DUE => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('mills')->label(__('Mills'))->state(fn (Customer $r) => $usage($r, 'mills')),
                TextColumn::make('users')->label(__('Users'))->state(fn (Customer $r) => $usage($r, 'users')),
                TextColumn::make('vehicles')->label(__('Vehicles this month'))->state(fn (Customer $r) => $usage($r, 'vehicles')),
                TextColumn::make('created_at')->label(__('Since'))->date('d M Y')->sortable(),
            ])
            ->filters([SelectFilter::make('status')->options(Locales::options(self::STATUSES))])
            ->bulkActions([
                BulkAction::make('showPayment')->label(__('Show the payment page'))->icon('heroicon-o-eye')
                    ->action(fn (Collection $records) => self::paymentPage($records, true)),
                BulkAction::make('hidePayment')->label(__('Hide the payment page'))->icon('heroicon-o-eye-slash')
                    ->action(fn (Collection $records) => self::paymentPage($records, false)),
            ])
            ->actions([
                // Block / Unblock right on the row: a blocked company sees only the payment page and nothing of its data.
                Action::make('suspend')->label(__('Block'))->icon('heroicon-o-no-symbol')->color('danger')->button()->size('sm')
                    ->visible(fn (Customer $r) => ! in_array($r->status, [Customer::SUSPENDED, Customer::CANCELLED], true) && ! self::holdsPlatform($r))
                    ->modalHeading(fn (Customer $r) => "Block {$r->name}?")
                    ->modalDescription(__('Its people are sent to the payment page at once and see none of their data, on the web, the app, shared links and messages, until you unblock it. Nothing is deleted.'))
                    ->modalSubmitActionLabel(__('Block'))
                    ->form([TextInput::make('reason')->label(__('Why (kept in the history)'))->required()->minLength(5)->maxLength(300)])
                    ->action(function (Customer $r, array $data): void {
                        $r->update(['status' => Customer::SUSPENDED]);
                        app(AuditLogger::class)->record('saas.customer.paused', $r, null, null, ['reason' => $data['reason']]);
                        app(CustomerAccess::class)->forget();
                        Notification::make()->success()->title(__(':name is blocked.', ['name' => $r->name]))->send();
                    }),
                Action::make('unblock')->label(__('Unblock'))->icon('heroicon-o-lock-open')->color('success')->button()->size('sm')
                    ->visible(fn (Customer $r) => $r->status === Customer::SUSPENDED)
                    ->requiresConfirmation()->modalHeading(fn (Customer $r) => "Unblock {$r->name}?")
                    ->modalDescription(__('Its people can sign in and work again at once.'))->modalSubmitActionLabel(__('Unblock'))
                    ->action(function (Customer $r): void {
                        $r->update(['status' => Customer::ACTIVE, 'trial_ends_at' => null]);
                        app(AuditLogger::class)->record('saas.customer.unblocked', $r);
                        app(CustomerAccess::class)->forget();
                        Notification::make()->success()->title(__(':name is unblocked.', ['name' => $r->name]))->send();
                    }),
                EditAction::make()->after(fn () => app(PlanLimits::class)->forget()),
                ActionGroup::make([
                    Action::make('extendTrial')->label(__('Set trial period'))->icon('heroicon-o-clock')
                        ->visible(fn (Customer $r) => self::canSetTrial($r))
                        ->modalDescription(self::TRIAL_NOTE)->form(self::trialForm())
                        ->action(fn (Customer $r, array $data) => self::setTrial($r, $data)),
                    Action::make('activate')->label(__('Activate (paid)'))->icon('heroicon-o-check-circle')->color('success')
                        ->visible(fn (Customer $r) => ! in_array($r->status, [Customer::ACTIVE, Customer::SUSPENDED], true))   // blocked: Unblock
                        ->modalDescription(__('Its people can sign in and use their plan in full.'))
                        ->form([Toggle::make('invoice')->label(__('Issue this month\'s invoice now'))->default(fn (Customer $r) => $r->status === Customer::TRIAL)])
                        ->action(function (Customer $r, array $data): void {
                            $r->update(['status' => Customer::ACTIVE, 'trial_ends_at' => null]);
                            $invoice = ($data['invoice'] ?? false) ? app(Billing::class)->issueMonthly($r->refresh(), CarbonImmutable::now('Asia/Karachi')) : null;
                            Notification::make()->success()->title("{$r->name} is active.".($invoice ? " Invoice {$invoice->number} issued." : ''))->send();
                        }),
                    Action::make('lifetime')->label(__('Give lifetime access'))->icon('heroicon-o-sparkles')->color('primary')
                        ->visible(fn (Customer $r) => ! $r->isLifetime() && ! self::holdsPlatform($r))
                        ->modalDescription(self::LIFETIME_NOTE)->form(self::lifetimeForm())
                        ->action(fn (Customer $r, array $data) => self::giveLifetime($r, $data)),
                    Action::make('endLifetime')->label(__('End lifetime access'))->icon('heroicon-o-x-mark')->color('gray')
                        ->visible(fn (Customer $r) => $r->isLifetime())
                        ->modalDescription(__('It stays active and is billed again from the next monthly run.'))
                        ->form([TextInput::make('note')->label(__('Why'))->required()->maxLength(300)])
                        ->action(fn (Customer $r, array $data) => self::endLifetime($r, $data)),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageCustomers::route('/'), 'view' => Pages\ViewCustomer::route('/{record}')];
    }
}
