<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Tenancy\TenantContext;
use App\Models\Customer;
use App\Models\Entity;

/**
 * Whole features the SaaS owner hides from one customer (Platform → Customers): lab tests, and the weight scale
 * (weighbridge). While a feature is hidden, its screens, buttons, fields, reports, prints, assistant tools and API
 * calls are gone for everyone of that customer; what was recorded before stays in the database and comes back when
 * the feature is shown again.
 *
 *  lab hidden     every paddy vehicle follows the "without lab" flow (App\Domain\Gate\WeighModes): loaded, empty, slip, bill
 *  scale hidden   nothing of the weighbridge machine; a vehicle's two weights are typed on its page
 *                 (App\Domain\Gate\ManualWeighing), so paddy can still be received and billed
 *
 * One instance per request (scoped), so the flags are read once.
 */
final class TenantFeatureFlags
{
    /** Rights that exist only for the lab. */
    private const LAB_RIGHTS = ['lab.test', 'lab.decide', 'lab.limits'];

    /** Rights that exist only beside a weighbridge. weighment.capture stays: it also issues the slip. */
    private const SCALE_RIGHTS = ['weighment.override', 'weighment.manual', 'weighment.review'];

    /** @var array<string, array{lab: bool, scale: bool}> by customer */
    private array $flags = [];

    /** @var array<string, string|null> mill => customer */
    private array $customers = [];

    public function __construct(private readonly TenantContext $tenant) {}

    /** Lab tests are hidden for the mill given, else for the customer being worked in. */
    public static function hidesLabTests(?string $entityId = null): bool
    {
        return app(self::class)->current($entityId)['lab'];
    }

    /** The weight scale is hidden for the mill given, else for the customer being worked in. */
    public static function hidesWeightScale(?string $entityId = null): bool
    {
        return app(self::class)->current($entityId)['scale'];
    }

    /**
     * A customer's rights without those of the features hidden from it.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public static function filterRights(array $codes, ?string $customerId): array
    {
        return array_values(array_diff($codes, self::hiddenRights($customerId)));
    }

    /** @return list<string> the rights a customer does not have because their feature is hidden (null: the one being worked in) */
    public static function hiddenRights(?string $customerId = null): array
    {
        $self = app(self::class);
        $flags = $customerId !== null ? $self->ofCustomer($customerId) : $self->current(null);

        return [...($flags['lab'] ? self::LAB_RIGHTS : []), ...($flags['scale'] ? self::SCALE_RIGHTS : [])];
    }

    /** An English guide text about a feature hidden from this customer. */
    public static function speaksOfHidden(string $text): bool
    {
        return (self::hidesLabTests() && preg_match('/\blab(oratory)?\b/i', $text) === 1)
            || (self::hidesWeightScale() && preg_match('/\b(weighbridges?|scales?|kanta|indicator|live weight|typed by hand)\b/i', $text) === 1);
    }

    /** Read the flags again: a customer was changed. */
    public static function forget(): void
    {
        $self = app(self::class);
        $self->flags = [];
        $self->customers = [];
    }

    /** @return array{lab: bool, scale: bool} */
    private function current(?string $entityId): array
    {
        $customerId = $entityId === null ? $this->tenant->customerId() : null;
        $entityId ??= $this->tenant->entityId();
        if ($customerId === null && $entityId !== null) {
            if (! array_key_exists($entityId, $this->customers)) {
                $this->customers[$entityId] = $this->tenant->runAsSystem(fn () => Entity::query()->whereKey($entityId)->value('customer_id'));
            }
            $customerId = $this->customers[$entityId];
        }

        return $this->ofCustomer($customerId);
    }

    /** @return array{lab: bool, scale: bool} */
    private function ofCustomer(?string $customerId): array
    {
        if ($customerId === null) {
            return ['lab' => false, 'scale' => false];
        }

        return $this->flags[$customerId] ??= $this->tenant->runAsSystem(function () use ($customerId): array {
            $customer = Customer::query()->find($customerId);

            return ['lab' => (bool) $customer?->hide_lab_tests, 'scale' => (bool) $customer?->hide_weight_scale];
        });
    }
}
