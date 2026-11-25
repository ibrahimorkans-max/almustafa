<?php

declare(strict_types=1);

namespace App\Models\Masters;

use App\Domain\Inventory\GodownTypes;
use App\Models\LoginAccount;
use Illuminate\Validation\Rule;

/**
 * @property string $code
 * @property string $name
 * @property string $type
 * @property string|null $capacity_kg
 * @property string|null $address
 * @property string $status
 * @property string|null $description
 * @property string|null $responsible_person
 * @property string|null $contact_number
 * @property list<string>|null $allowed_categories product categories it may hold (null = any)
 * @property bool $is_system the mill's "In transit" godown
 */
class Godown extends MasterModel
{
    public const SYNC_TYPE = 'godown';

    /** The types godowns had before each mill kept its own list (App\Domain\Inventory\GodownTypes). */
    public const TYPES = ['godown', 'silo', 'yard', 'bin'];

    protected $fillable = ['code', 'name', 'type', 'capacity_kg', 'address', 'status', 'description', 'responsible_person', 'contact_number', 'allowed_categories'];

    protected function casts(): array
    {
        return ['capacity_kg' => 'decimal:3', 'version' => 'integer', 'archived_at' => 'datetime', 'allowed_categories' => 'array', 'is_system' => 'boolean'];
    }

    public static function writeRules(?MasterModel $existing): array
    {
        return [
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9._-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(app(GodownTypes::class)->codes())],
            'capacity_kg' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,3})?$/'],
            'address' => ['nullable', 'string', 'max:500'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'description' => ['nullable', 'string', 'max:1000'],
            'responsible_person' => ['nullable', 'string', 'max:120'],
            'contact_number' => ['nullable', 'string', 'max:30'],
            'allowed_categories' => ['nullable', 'array'],
            'allowed_categories.*' => [Rule::in(Product::CATEGORIES)],
        ];
    }

    public static function writableFields(): array
    {
        return ['code', 'name', 'type', 'capacity_kg', 'address', 'status', 'description', 'responsible_person', 'contact_number', 'allowed_categories'];
    }

    /** May this godown hold the product? (A godown with no list holds anything.) */
    public function accepts(Product $product): bool
    {
        $allowed = $this->allowed_categories;

        return $allowed === null || $allowed === [] || in_array($product->category, $allowed, true);
    }

    public function typeName(): string
    {
        return app(GodownTypes::class)->name($this->type);
    }

    public function toSyncArray(LoginAccount $viewer): array
    {
        return $this->syncEnvelope() + [
            'code' => $this->code, 'name' => $this->name, 'type' => $this->type,
            'capacity_kg' => $this->capacity_kg, 'status' => $this->status,
        ];
    }
}
