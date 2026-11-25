<?php

declare(strict_types=1);

namespace App\Filament\Resources\Masters;

use App\Domain\Inventory\GodownTypes;
use App\Domain\Tenancy\TenantContext;
use App\Filament\Concerns\TranslatesResourceLabels;
use App\Filament\Resources\Masters\Concerns\MasterResourceHelpers;
use App\Filament\Resources\Masters\GodownTypeResource\Pages;
use App\Models\Masters\Godown;
use App\Models\Masters\GodownType;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;

/** The mill's own kinds of godown (paddy godown, production floor, finished rice …). */
class GodownTypeResource extends Resource
{
    use MasterResourceHelpers, TranslatesResourceLabels {
        MasterResourceHelpers::getNavigationGroup insteadof \App\Filament\Concerns\TranslatesResourceLabels;
    }

    protected static ?string $model = GodownType::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $navigationIcon = 'heroicon-o-tag';

    protected static ?string $navigationLabel = 'Godown types';

    protected static ?string $modelLabel = 'godown type';

    protected static ?string $slug = 'godown-types';

    protected static ?int $navigationSort = 61;

    public static function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('code')->required()->maxLength(30)->regex('/^[a-z0-9_]+$/')
                ->helperText(__('Small letters, digits and _ (for example cold_store). Cannot be changed later.'))
                ->disabledOn('edit')
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('entity_id', app(TenantContext::class)->entityId())),
            TextInput::make('name')->required()->maxLength(80),
            Textarea::make('description')->rows(2)->maxLength(1000),
            Select::make('status')->options(['active' => __('Active'), 'inactive' => __('Inactive')])->default('active')->required()
                ->helperText(__('An inactive type is not offered for new godowns; godowns of that type keep it.')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function ($query) {
                app(GodownTypes::class)->ensureDefaults();

                return $query;
            })
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('code')->fontFamily('mono'),
                TextColumn::make('godowns')->label(__('Godowns'))->alignEnd()
                    ->state(fn (GodownType $record) => Godown::query()->where('type', $record->code)->where('is_system', false)->count()),
                TextColumn::make('description')->limit(60)->placeholder('—'),
                TextColumn::make('status')->badge(),
            ])
            ->defaultSort('name')
            ->actions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageGodownTypes::route('/')];
    }
}
