<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeviceResource\Pages;

use App\Domain\Access\RoleTemplates;
use App\Domain\Auth\DeviceService;
use App\Domain\Gate\AgentPairing;
use App\Domain\Shared\BusinessRuleViolation;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\DeviceResource;
use App\Models\Gate\Scale;
use App\Models\LoginAccount;
use App\Support\TenantFeatureFlags;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Str;

class ListDevices extends ListRecords
{
    use TranslatesLabels;

    protected static string $resource = DeviceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pairAgent')->label(__('Pair a weighbridge PC'))->icon('heroicon-o-qr-code')
                ->visible(fn () => (Filament::auth()->user()?->can('device.manage') ?? false) && ! TenantFeatureFlags::hidesWeightScale())
                ->modalHeading(__('Pair a weighbridge PC'))->modalSubmitActionLabel(__('Make pairing code'))
                ->modalDescription(__('Gives a one-time code. On the PC run the set-up (or: ricemill-agent pair), type the ERP address and this code: the PC receives its login, device and weighbridge by itself. Nothing else to copy.'))
                ->form([
                    Select::make('scale_id')->label(__('Weighbridge'))->required()
                        ->options(fn () => Scale::query()->orderBy('code')->get()->mapWithKeys(fn (Scale $s) => [$s->id => "{$s->code} - {$s->name}"]))
                        ->default(fn () => Scale::query()->count() === 1 ? Scale::query()->value('id') : null),
                    Select::make('login_account_id')->label(__('PC login'))->placeholder(__('Make a new login just for this PC (recommended)'))
                        ->options(fn () => LoginAccount::query()->with('role')->where('is_machine', true)->get()
                            ->filter(fn (LoginAccount $a) => $a->role->code === RoleTemplates::GATE_OPERATOR)
                            ->mapWithKeys(fn (LoginAccount $a) => [$a->id => $a->username]))
                        ->helperText(__('Leave empty for a new PC. To pair the same PC again, choose its login: it gets a new password that only the PC knows. People\'s logins are never listed.')),
                    TextInput::make('name')->label(__('PC name'))->required()->default('Weighbridge PC')->maxLength(120),
                ])
                ->action(function (array $data, Action $action): void {
                    try {
                        $r = app(AgentPairing::class)->issue($data['scale_id'], $data['login_account_id'] ?? null, $data['name']);
                    } catch (BusinessRuleViolation $e) {
                        Notification::make()->title(__('No code made'))->body(e($e->getMessage()))->danger()->persistent()->send();
                        $action->halt();

                        return;
                    } catch (\Throwable $e) {
                        // Never a silent failure: the office sees that it did not work, the details go to the log.
                        report($e);
                        Notification::make()->title(__('No code made'))->body(__('Something went wrong on the ERP; it is written in the log. Try again, or tell your provider.'))
                            ->danger()->persistent()->send();
                        $action->halt();

                        return;
                    }
                    // The address as this browser reaches the ERP: that is what the PC must type too.
                    $server = request()->getSchemeAndHttpHost() ?: rtrim((string) config('app.url'), '/');
                    // Notification bodies take a string (rendered as sanitized HTML), not an HtmlString.
                    Notification::make()->title('Pairing code: '.$r['code'])
                        ->body('On the weighbridge PC, in the agent folder, run the set-up and type:<br>ERP address: <b>'.e($server)
                            .'</b><br>Pairing code: <b>'.e($r['code']).'</b><br>It works once, until '.e($r['expires_at']->format('H:i'))
                            .'. PC login: '.e($r['username']).($r['new_login'] ? ' (new)' : '').'.')
                        ->persistent()->success()->send();
                }),
            Action::make('registerAgent')->label(__('Register by hand'))->color('gray')->icon('heroicon-o-cpu-chip')
                ->visible(fn () => (Filament::auth()->user()?->can('device.manage') ?? false) && ! TenantFeatureFlags::hidesWeightScale())
                ->modalDescription(__('Creates a device for the weighbridge PC and shows its signing secret ONCE. Put it in the agent\'s config file; it cannot be shown again.'))
                ->form([
                    Select::make('login_account_id')->label(__('Agent login account'))->required()
                        ->options(fn () => LoginAccount::query()->with('role')->where('status', 'active')->get()
                            ->filter(fn (LoginAccount $a) => $a->role->code === 'GATE_OPERATOR')
                            ->mapWithKeys(fn (LoginAccount $a) => [$a->id => $a->username])),
                    TextInput::make('name')->label(__('PC name'))->required()->default('Weighbridge PC')->maxLength(120),
                ])
                ->action(function (array $data): void {
                    $account = LoginAccount::query()->findOrFail($data['login_account_id']);
                    $uid = 'agent-'.Str::lower(Str::random(24));
                    ['secret' => $secret] = app(DeviceService::class)->registerAgent($account, $uid, $data['name']);

                    Notification::make()->title(__('Gate agent registered — copy these now'))
                        ->body(__('device_uid: :uid
signing_secret: :secret', ['uid' => $uid, 'secret' => $secret]))
                        ->persistent()->warning()->send();
                }),
        ];
    }
}
