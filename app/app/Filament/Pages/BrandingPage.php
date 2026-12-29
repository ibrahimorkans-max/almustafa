<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Audit\AuditLogger;
use App\Domain\Documents\PaperSize;
use App\Domain\Settings\SettingsService;
use App\Domain\Shared\BusinessRuleViolation;
use App\Domain\Tenancy\TenantContext;
use App\Filament\Concerns\TranslatesLabels;
use App\Models\Entity;
use App\Models\LoginAccount;
use App\Support\Locales;
use App\Support\TenantFeatureFlags;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Print & branding: how the working mill looks on every slip, invoice, voucher and report: its names
 * (English and Urdu), tagline, address and contacts, tax numbers, logo and small emblem, two colours,
 * invoice terms, a note on weighment slips, a footer line, and the bank account on its sales invoices.
 * Each customer's mills print as themselves.
 *
 * @property Form $form
 */
class BrandingPage extends Page implements HasForms
{
    use InteractsWithForms;
    use TranslatesLabels;

    protected static ?string $navigationIcon = 'heroicon-o-paint-brush';

    protected static ?string $navigationGroup = 'Administration';

    protected static ?string $navigationLabel = 'Print & branding';

    protected static ?string $title = 'Print & branding';

    protected static ?string $slug = 'branding';

    protected static ?int $navigationSort = 6;

    protected static string $view = 'filament.pages.branding';

    private const IMAGE_TYPES = ['image/png', 'image/jpeg'];

    /** The mill's columns this page edits. */
    private const FIELDS = [
        'legal_name', 'name_ur', 'tagline', 'address', 'city', 'province', 'phone', 'email', 'website', 'ntn', 'strn',
        'color_primary', 'color_accent', 'invoice_terms', 'slip_note', 'footer_note', 'bank_title', 'bank_name', 'bank_account', 'bank_iban',
    ];

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof LoginAccount && ($user->hasPermission('entity.manage') || $user->hasPermission('entity.edit_own'));
    }

    /** The working mill; null when an Owner is in "All firms" mode. */
    public function mill(): ?Entity
    {
        $id = app(TenantContext::class)->entityId();

        return $id === null ? null : Entity::query()->find($id);
    }

    public function mount(): void
    {
        $mill = $this->mill();
        if ($mill !== null) {
            abort_unless(Gate::allows('update', $mill), 403);
            $settings = app(SettingsService::class);
            $papers = [];
            foreach (array_keys(PaperSize::KINDS) as $kind) {
                $papers['paper_'.$kind] = $settings->get('print.paper.'.$kind, $mill->id);
            }
            [$w, $h] = PaperSize::custom($mill->id);
            $this->form->fill(['legal_name' => $mill->legal_name ?: $mill->name] + $mill->only(self::FIELDS) + $papers
                + ['custom_width' => (string) $w, 'custom_height' => (string) $h]);
        }
    }

    public function form(Form $form): Form
    {
        $hex = ['regex:/^#[0-9a-fA-F]{6}$/'];

        return $form->statePath('data')->schema([
            Section::make(__('Name and contacts'))->columns(2)->schema([
                TextInput::make('legal_name')->label(__('Name on documents'))->required()->maxLength(160),
                TextInput::make('name_ur')->label(__('Name in Urdu'))->maxLength(160)->extraInputAttributes(['dir' => 'rtl']),
                TextInput::make('tagline')->label(__('Tagline'))->maxLength(160)->placeholder(__('Quality rice since 1985')),
                TextInput::make('phone')->tel()->maxLength(40),
                TextInput::make('email')->email()->maxLength(160),
                TextInput::make('website')->maxLength(160)->placeholder('www.example.com'),
                Textarea::make('address')->maxLength(300)->rows(2),
                TextInput::make('city')->maxLength(80),
                TextInput::make('province')->maxLength(40),
                TextInput::make('ntn')->label(__('NTN'))->maxLength(20),
                TextInput::make('strn')->label(__('STRN (only if registered for sales tax)'))->maxLength(20),
            ]),
            Section::make(__('Logo and colours'))->columns(2)->schema([
                Placeholder::make('logo_now')->label(__('Logo now'))->content(fn () => $this->preview($this->mill()?->logo_path, '64px')),
                Placeholder::make('emblem_now')->label(__('Small emblem now'))->content(fn () => $this->preview($this->mill()?->emblem_path, '48px')),
                FileUpload::make('logo')->label(__('New logo (wide, for A4 letterheads)'))->storeFiles(false)
                    ->acceptedFileTypes(self::IMAGE_TYPES)->maxSize(20480)->helperText(__('PNG or JPG (a photo from a phone is made smaller first). A clear background prints best.')),
                FileUpload::make('emblem')->label(__('New small emblem (square, for slips and receipts)'))->storeFiles(false)
                    ->acceptedFileTypes(self::IMAGE_TYPES)->maxSize(20480)->helperText(__('Empty: the logo is used.')),
                Toggle::make('remove_logo')->label(__('Remove the logo')),
                Toggle::make('remove_emblem')->label(__('Remove the emblem')),
                Placeholder::make('sales_logo_now')->label(__('Logo for selling now'))->content(fn () => $this->preview($this->mill()?->sales_logo_path, '64px')),
                FileUpload::make('sales_logo')->label(__('New logo for selling (sales invoices, gate passes for sales, dispatch orders, sale saudas)'))->storeFiles(false)
                    ->acceptedFileTypes(self::IMAGE_TYPES)->maxSize(20480)->helperText(__('Empty: the logo above is used on selling documents too. Every other document uses the logo above.')),
                Toggle::make('remove_sales_logo')->label(__('Remove the logo for selling')),
                ColorPicker::make('color_primary')->label(__('Main colour'))->rules($hex)->helperText(__('Title bars, names and totals')),
                ColorPicker::make('color_accent')->label(__('Second colour'))->rules($hex)->helperText(__('Lines and highlights')),
            ]),
            Section::make(__('Text on documents'))->schema([
                Textarea::make('invoice_terms')->label(__('Terms on sales invoices'))->maxLength(1500)->rows(3)
                    ->helperText(TenantFeatureFlags::hidesWeightScale() ? __('Empty: the standard terms (payment days, weights from the slip).') : __('Empty: the standard terms (payment days, weights from the weighbridge slip).')),
                TextInput::make('slip_note')->label(__('Note on weighment and vehicle slips'))->maxLength(300)
                    ->placeholder(__('Keep this slip until payment. Complaints within 24 hours.')),
                TextInput::make('footer_note')->label(__('Footer line on every document'))->maxLength(200)
                    ->placeholder(__('Thank you for your business')),
            ]),
            Section::make(__('Paper per document'))->columns(3)
                ->description(__('Each kind of document prints on its own paper on every computer. Empty: the paper chosen on that computer (top bar), else the document\'s own size.'))
                ->schema([
                    ...array_map(fn (string $kind, string $label) => Select::make('paper_'.$kind)->label($label)->options(Locales::options(PaperSize::OPTIONS))->placeholder(__('As chosen on the computer')),
                        array_keys(PaperSize::KINDS), PaperSize::KINDS),
                    TextInput::make('custom_width')->label(__('Custom paper width (mm)'))->integer()->minValue(40)->maxValue(420),
                    TextInput::make('custom_height')->label(__('Custom paper height (mm)'))->integer()->minValue(40)->maxValue(1200),
                ]),
            Section::make(__('Bank account on sales invoices'))->columns(2)->schema([
                TextInput::make('bank_title')->label(__('Account title'))->maxLength(120),
                TextInput::make('bank_name')->label(__('Bank and branch'))->maxLength(120),
                TextInput::make('bank_account')->label(__('Account number'))->maxLength(40),
                TextInput::make('bank_iban')->label(__('IBAN'))->maxLength(40)->regex('/^[A-Za-z0-9 ]*$/'),
            ]),
        ]);
    }

    public function save(): void
    {
        $mill = $this->mill();
        abort_if($mill === null, 404);
        abort_unless(Gate::allows('update', $mill), 403);
        $data = $this->form->getState();

        try {
            $files = [];
            foreach (['logo' => 'logo_path', 'emblem' => 'emblem_path', 'sales_logo' => 'sales_logo_path'] as $field => $column) {
                if ($data['remove_'.$field] ?? false) {
                    $files[$column] = null;
                }
                $upload = $data[$field] ?? null;
                $upload = is_array($upload) ? (reset($upload) ?: null) : $upload;
                if ($upload instanceof TemporaryUploadedFile) {
                    $files[$column] = $this->storeImage($mill, $field, $upload);
                }
            }
        } catch (BusinessRuleViolation $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        // Blank text is stored as empty (the default applies).
        $fields = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v,
            array_intersect_key($data, array_flip(self::FIELDS)));
        $old = $mill->only(['logo_path', 'emblem_path', 'sales_logo_path']);
        $mill->fill($fields + $files)->save();
        $settings = app(SettingsService::class);
        foreach (array_keys(PaperSize::KINDS) as $kind) {
            // Empty ('') = the paper chosen on each computer; written only when it changes.
            $paper = isset(PaperSize::OPTIONS[(string) ($data['paper_'.$kind] ?? '')]) ? (string) $data['paper_'.$kind] : '';
            if ($paper !== (string) $settings->get('print.paper.'.$kind, $mill->id)) {
                $settings->put('print.paper.'.$kind, $paper, $mill->id);
            }
        }
        if (filled($data['custom_width'] ?? null) && filled($data['custom_height'] ?? null)) {
            $settings->put('print.custom_paper', ((int) $data['custom_width']).'x'.((int) $data['custom_height']), $mill->id);
        }
        foreach ($files as $column => $path) {   // the replaced file goes
            if ($old[$column] !== null && $old[$column] !== $path) {
                Storage::disk('local')->delete($old[$column]);
            }
        }
        app(AuditLogger::class)->record('entity.branding.updated', $mill, null, null, ['files' => array_keys($files)]);
        $this->mount();   // the form again, with the files and remove switches cleared
        Notification::make()->success()->title(__('Saved. Every document printed from now on uses these details.'))->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')->label(__('Preview a document'))->icon('heroicon-o-eye')->color('gray')
                ->visible(fn () => $this->mill() !== null)
                ->url(fn () => route('filament.admin.branding.preview'), shouldOpenInNewTab: true),
        ];
    }

    /** Checks the file really is a PNG or JPEG picture (not just named so) and keeps it privately. */
    private function storeImage(Entity $mill, string $kind, TemporaryUploadedFile $file): string
    {
        $info = @getimagesize($file->getRealPath());
        if ($info === false || ! in_array($info['mime'], self::IMAGE_TYPES, true)) {
            throw new BusinessRuleViolation('The '.$kind.' must be a PNG or JPG picture.');
        }
        $ext = $info['mime'] === 'image/png' ? 'png' : 'jpg';
        $path = "branding/{$mill->id}/{$kind}-".now()->format('YmdHis').".{$ext}";
        Storage::disk('local')->put($path, (string) file_get_contents($file->getRealPath()));

        return $path;
    }

    private function preview(?string $path, string $height): HtmlString
    {
        if ($path === null || ! Storage::disk('local')->exists($path)) {
            return new HtmlString('<span class="text-sm text-gray-500">None</span>');
        }
        $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';

        return new HtmlString('<img src="data:'.$mime.';base64,'.base64_encode((string) Storage::disk('local')->get($path))
            .'" style="max-height: '.$height.'; max-width: 240px;" alt="">');
    }
}
