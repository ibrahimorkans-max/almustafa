<?php

declare(strict_types=1);

namespace App\Filament\Resources\Masters;

use App\Domain\Inventory\GodownTypes;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Pages\GodownStockPage;
use App\Filament\Resources\Masters\Concerns\MasterResourceHelpers;
use App\Filament\Resources\Masters\GodownResource\Pages;
use App\Models\Masters\Godown;
use App\Models\Masters\Product;
use App\Support\Locales;
use App\Support\Values\Weight;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class GodownResource extends Resource
{
    use MasterResourceHelpers, TranslatesResourceLabels {
        MasterResourceHelpers::getNavigationGroup insteadof \App\Filament\Concerns\TranslatesResourceLabels;
    }

    protected static ?string $model = Godown::class;

    protected static ?string $recordTitleAttribute = 'name';

    /** Found by the search box in the top bar (partial match, this mill only, and only for people who may open the list). */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'code'];
    }

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Godowns / silos';

    protected static ?int $navigationSort = 60;

    public static function form(Form $form): Form
    {
        return $form->columns(2)->schema([
            static::codeInput('godowns'),
            TextInput::make('name')->required()->maxLength(120),
            Select::make('type')->label(__('Godown type'))
                ->options(fn (?Godown $record) => Locales::options(app(GodownTypes::class)->options($record?->type)))
                ->default('godown')->required()->searchable()
                ->helperText(__('The list is the mill\'s own: add types on the Godown types screen.')),
            TextInput::make('capacity_kg')->label(__('Storage capacity (kg)'))->regex('/^\d{1,12}(\.\d{1,3})?$/')
                ->helperText(__('Stored in kilograms. 1 maund = 40 kg, 1 ton = 1000 kg.')),
            Textarea::make('address')->label(__('Location'))->rows(2)->maxLength(500),
            Textarea::make('description')->rows(2)->maxLength(1000),
            TextInput::make('responsible_person')->label(__('Responsible person'))->maxLength(120),
            TextInput::make('contact_number')->label(__('Contact number'))->tel()->maxLength(30),
            Section::make(__('Allowed products'))->description(__('Tick the kinds of product this godown may hold. None ticked: any product.'))
                ->collapsible()->collapsed()->columnSpanFull()->schema([
                    CheckboxList::make('allowed_categories')->hiddenLabel()->columns(2)
                        ->options(Locales::options(Product::CATEGORY_LABELS)),
                ]),
            Select::make('status')->options(['active' => __('Active'), 'inactive' => __('Inactive')])->default('active')->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->searchable()->sortable(),
                TextColumn::make('name')->searchable()->description(fn (Godown $record) => $record->responsible_person),
                TextColumn::make('type')->badge()->formatStateUsing(fn (string $state) => __(app(GodownTypes::class)->name($state))),
                TextColumn::make('capacity_kg')->label(__('Capacity (ton)'))
                    ->formatStateUsing(fn (?string $state) => $state === null ? '—' : Weight::kg($state)->in('ton')),
                TextColumn::make('contact_number')->label(__('Contact'))->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->badge(),
                static::updatedColumn(),
            ])
            ->defaultSort('code')
            ->filters([
                SelectFilter::make('type')->label(__('Godown type'))->options(fn () => app(GodownTypes::class)->options()),
                SelectFilter::make('status')->options(['active' => __('Active'), 'inactive' => __('Inactive')]),
            ])
            ->actions([
                Action::make('stock')->label(__('Stock'))->icon('heroicon-o-cube')->color('gray')
                    ->url(fn (Godown $record) => GodownStockPage::getUrl(['godown' => $record->id]))
                    ->visible(fn () => GodownStockPage::canAccess()),
                EditAction::make()->visible(fn (Godown $record) => ! $record->is_system),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageGodowns::route('/')];
    }
}
