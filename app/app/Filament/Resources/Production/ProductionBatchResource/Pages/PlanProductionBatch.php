<?php

declare(strict_types=1);

namespace App\Filament\Resources\Production\ProductionBatchResource\Pages;

use App\Domain\Production\BatchWorkflow;
use App\Domain\Shared\BusinessRuleViolation;
use App\Filament\Concerns\TranslatesLabels;
use App\Filament\Resources\Inventory\RequisitionResource;
use App\Filament\Resources\Production\ProductionBatchResource;
use App\Filament\Support\Units;
use App\Models\LoginAccount;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Plans a batch that goes through approval and posting: nothing moves in stock until an approver posts
 * the completed batch (App\Domain\Production\BatchWorkflow).
 */
class PlanProductionBatch extends CreateRecord
{
    use TranslatesLabels;

    protected static string $resource = ProductionBatchResource::class;

    protected static ?string $title = 'Plan a production batch';

    protected static bool $canCreateAnother = false;

    public bool $submitNow = true;

    public static function canAccess(array $parameters = []): bool
    {
        $me = Filament::auth()->user();

        return $me instanceof LoginAccount && $me->hasPermission('production.log');
    }

    protected function authorizeAccess(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function form(Form $form): Form
    {
        $people = fn () => LoginAccount::query()->with(['person', 'role'])->where('status', LoginAccount::STATUS_ACTIVE)->get()
            ->filter(fn (LoginAccount $a) => $a->hasPermission('production.log'))
            ->mapWithKeys(fn (LoginAccount $a) => [$a->id => ($a->person->full_name ?? $a->username).' ('.$a->role->name.')']);

        return $form->columns(3)->schema([
            Placeholder::make('number')->label(__('Production batch number'))->content(__('Given automatically when the batch is saved')),
            DateTimePicker::make('opened_at')->label(__('Production date'))->default(now())->seconds(false)->required(),
            TextInput::make('shift')->label(__('Production shift'))->maxLength(30)->datalist(['Day', 'Night', 'A', 'B', 'C']),
            Select::make('paddy_product_id')->label(__('Paddy (variety)'))->required()->preload()->live()
                ->relationship('paddy', 'name', fn (Builder $query) => $query->where('category', 'paddy')->where('status', 'active')),
            Select::make('source_godown_id')->label(__('Paddy source godown'))->required()->live()->searchable()
                ->options(fn () => RequisitionResource::godownOptions())
                ->helperText(fn (Get $get) => ProductionBatchResource::availableText($get('paddy_product_id'), $get('source_godown_id'))),
            Select::make('floor_godown_id')->label(__('Production floor'))->searchable()->live()
                ->options(fn () => RequisitionResource::godownOptions())
                ->helperText(fn (Get $get) => $get('floor_godown_id')
                    ? ProductionBatchResource::availableText($get('paddy_product_id'), $get('floor_godown_id')).' — '.__('move paddy here with a stock transfer before milling.')
                    : __('If the mill floor is a place of its own, choose it; paddy is moved there by a stock transfer.')),
            TextInput::make('planned_kg')->label(__('Planned paddy quantity (kg)'))->required()->regex(Units::DECIMAL_3),
            TextInput::make('moisture_percent')->label(__('Moisture %'))->numeric()->minValue(0)->maxValue(60),
            TextInput::make('machine')->label(__('Machine / line'))->maxLength(60),
            Select::make('operator_login_account_id')->label(__('Operator'))->searchable()->options($people)->default(fn () => Filament::auth()->id()),
            Select::make('supervisor_login_account_id')->label(__('Supervisor'))->searchable()->options($people),
            TextInput::make('line')->label(__('Mill / branch unit'))->maxLength(60),
            Textarea::make('notes')->label(__('Remarks'))->maxLength(2000)->columnSpanFull(),
        ]);
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('submit')->label(__('Save and send for approval'))->action(function (): void {
                $this->submitNow = true;
                $this->create();
            }),
            Action::make('draft')->label(__('Save as draft'))->color('gray')->action(function (): void {
                $this->submitNow = false;
                $this->create();
            }),
            $this->getCancelFormAction(),
        ];
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(BatchWorkflow::class)->plan($data, $this->submitNow);
        } catch (BusinessRuleViolation $e) {
            throw ValidationException::withMessages(['data.planned_kg' => $e->getMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return ProductionBatchResource::getUrl('view', ['record' => $this->record]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return $this->submitNow ? __('Batch sent for approval') : __('Batch saved as a draft');
    }
}
