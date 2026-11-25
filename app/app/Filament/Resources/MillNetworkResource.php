<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\MillNetworkResource\Pages;
use App\Models\LoginAccount;
use App\Models\MillNetwork;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The mill's own internet lines: a sign-in from one of them is trusted for everyone of the mill, on any device
 * (App\Domain\Auth\NetworkTrust). Everywhere else, a person's own approved device is trusted whatever its IP.
 */
class MillNetworkResource extends Resource
{
    use TranslatesResourceLabels;

    protected static ?string $model = MillNetwork::class;

    protected static ?string $navigationIcon = 'heroicon-o-wifi';

    protected static ?string $navigationGroup = 'Security';

    protected static ?string $navigationLabel = 'Mill networks';

    protected static ?string $modelLabel = 'mill network';

    protected static ?string $slug = 'mill-networks';

    protected static ?int $navigationSort = 45;

    private static function may(): bool
    {
        $me = Filament::auth()->user();

        return $me instanceof LoginAccount && $me->hasPermission('settings.manage');
    }

    public static function canViewAny(): bool
    {
        return self::may();
    }

    public static function canCreate(): bool
    {
        return self::may();
    }

    public static function canEdit(Model $record): bool
    {
        return self::may();
    }

    public static function canDelete(Model $record): bool
    {
        return self::may();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('label')->label(__('Name'))->required()->maxLength(120)->placeholder(__('Mill office PTCL line')),
            TextInput::make('cidr')->label(__('IP address or range'))->required()->maxLength(64)
                ->placeholder('39.45.112.10 or 39.45.112.0/24')
                ->helperText(fn () => __('Your IP now').': '.request()->ip())
                ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                    $ip = explode('/', (string) $value)[0];
                    if (filter_var($ip, FILTER_VALIDATE_IP) === false || ! IpUtils::checkIp($ip, (string) $value)) {
                        $fail(__('Type an IP address (39.45.112.10) or a range (39.45.112.0/24).'));
                    }
                })
                ->dehydrateStateUsing(fn (?string $state) => trim((string) $state)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('label')->label(__('Name'))->searchable(),
                TextColumn::make('cidr')->label(__('IP address or range'))->fontFamily('mono'),
                TextColumn::make('created_at')->label(__('Added'))->since(),
            ])
            ->actions([EditAction::make(), DeleteAction::make()])
            ->emptyStateHeading(__('No mill networks'))
            ->emptyStateDescription(__('People still sign in from their own approved devices on any internet line. Add the mill\'s lines to trust every device there.'));
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageMillNetworks::route('/')];
    }
}
