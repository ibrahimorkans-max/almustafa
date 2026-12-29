<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Security\TestingMode;
use App\Domain\Settings\SettingsService;
use App\Filament\Concerns\TranslatesLabels;
use App\Models\LoginAccount;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Global settings (Owner only).
 *
 * @property Form $form
 */
class SecuritySettings extends Page implements HasForms
{
    use InteractsWithForms;
    use TranslatesLabels;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'Platform';

    protected static ?string $title = 'Settings';

    protected static ?int $navigationSort = 90;

    protected static string $view = 'filament.pages.security-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        // Sign-in for every customer: the platform admin's.
        return $user instanceof LoginAccount && $user->isPlatformAdmin() && $user->hasPermission('settings.manage');
    }

    public function mount(): void
    {
        $this->form->fill(['login_mode' => app(SettingsService::class)->loginMode()]);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Radio::make('login_mode')
                ->label(__('Login mode'))
                ->options([
                    SettingsService::LOGIN_MODE_MULTI_ACCOUNT => __('Separate login per entity (each account has its own username, password and 2FA)'),
                    SettingsService::LOGIN_MODE_SWITCHER => __('Single login with entity switcher (a person can switch between their accounts)'),
                ])
                ->required(),
        ])->statePath('data');
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        $on = TestingMode::active();

        return [
            Action::make('testingMode')
                ->label($on ? __('Testing mode: ON (switch off)') : __('Testing mode: OFF (switch on)'))
                ->icon($on ? 'heroicon-o-shield-exclamation' : 'heroicon-o-shield-check')->color($on ? 'danger' : 'gray')
                ->visible(fn () => TestingMode::available() && static::canAccess())
                ->requiresConfirmation()
                ->modalHeading($on ? __('Switch testing mode off?') : __('Switch testing mode on?'))
                ->modalDescription($on ? __('Every sign-in check works again at once.')
                    : __('For :hours hours anybody with a username and password signs in without 2FA, e-mail code, approved device, network or location check. Passwords and rights stay. Use it only for testing.', ['hours' => TestingMode::HOURS]))
                ->action(function () use ($on): void {
                    abort_unless(static::canAccess(), 403);
                    app(TestingMode::class)->switch(! $on);
                    Notification::make()->title($on ? __('Testing mode is off') : __('Testing mode is on'))->success()->send();
                    $this->redirect(static::getUrl());
                }),
        ];
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        app(SettingsService::class)->put(SettingsService::LOGIN_MODE, $this->form->getState()['login_mode']);
        Notification::make()->title(__('Settings saved'))->success()->send();
    }
}
