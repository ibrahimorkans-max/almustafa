<?php

declare(strict_types=1);

namespace App\Domain\Inventory;

use App\Domain\Tenancy\TenantContext;
use App\Models\Masters\Godown;
use App\Models\Masters\GodownType;
use Illuminate\Support\Facades\DB;

/**
 * The mill's own list of godown types. A mill starts with the usual ones (DEFAULTS) and may add,
 * rename or switch off types on the Godown types screen. "transit" is the system type of the
 * "In transit" godown that holds stock on the road between two godowns.
 */
final class GodownTypes
{
    public const TRANSIT = 'transit';

    public const PRODUCTION_FLOOR = 'production_floor';

    /** code => name. The first four are the types godowns had before the list could be edited. */
    public const DEFAULTS = [
        'godown' => 'Godown',
        'silo' => 'Silo',
        'yard' => 'Open yard',
        'bin' => 'Bin',
        'paddy' => 'Paddy godown',
        'raw_material' => 'Raw material godown',
        self::PRODUCTION_FLOOR => 'Production floor',
        'finished_rice' => 'Finished rice godown',
        'short_green' => 'Short green godown',
        'by_product' => 'By-product godown',
        'waste' => 'Waste godown',
        'general_store' => 'General store',
        self::TRANSIT => 'Transit warehouse',
    ];

    public function __construct(private readonly TenantContext $tenant) {}

    /** Adds the default types the mill does not have yet (never changes or removes one). */
    public function ensureDefaults(): void
    {
        $entityId = $this->tenant->entityId();
        if ($entityId === null) {
            return;
        }
        $have = GodownType::query()->pluck('code')->all();
        foreach (array_diff_key(self::DEFAULTS, array_flip($have)) as $code => $name) {
            DB::transaction(fn () => GodownType::query()->firstOrCreate(['code' => $code], ['name' => $name]));
        }
    }

    /** @return array<string, string> code => name, active types only (plus $keep, so an edit form still shows a switched-off type) */
    public function options(?string $keep = null): array
    {
        $this->ensureDefaults();
        $rows = GodownType::query()->where(fn ($q) => $q->where('status', 'active')->when($keep, fn ($q) => $q->orWhere('code', $keep)))
            ->where('code', '<>', self::TRANSIT)->orderBy('name')->pluck('name', 'code')->all();

        return $rows === [] ? array_diff_key(self::DEFAULTS, [self::TRANSIT => true]) : $rows;
    }

    /** @return list<string> */
    public function codes(): array
    {
        $codes = $this->tenant->entityId() === null ? [] : GodownType::query()->pluck('code')->all();

        return array_values(array_unique([...array_keys(self::DEFAULTS), ...$codes]));
    }

    public function name(string $code): string
    {
        $name = $this->tenant->entityId() === null ? null : GodownType::query()->where('code', $code)->value('name');

        return (string) ($name ?? self::DEFAULTS[$code] ?? ucfirst(str_replace('_', ' ', $code)));
    }

    /**
     * The mill's "In transit" godown: stock dispatched from one godown and not yet received at the other
     * sits here, so it is counted once, never lost and never doubled. Made the first time it is needed.
     */
    public function transitGodown(): Godown
    {
        $found = Godown::query()->where('is_system', true)->where('type', self::TRANSIT)->first();
        if ($found !== null) {
            return $found;
        }

        return DB::transaction(function (): Godown {
            $godown = new Godown(['code' => 'TRANSIT', 'name' => 'In transit', 'type' => self::TRANSIT, 'status' => 'active']);
            $godown->forceFill(['is_system' => true, 'description' => 'Stock dispatched from one godown and not yet received at the other.']);
            if (Godown::query()->where('code', 'TRANSIT')->exists()) {
                $godown->code = 'TRANSIT-SYS';
            }
            $godown->save();

            return $godown;
        });
    }
}
