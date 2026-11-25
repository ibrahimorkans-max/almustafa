<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Security\GeoIp;
use App\Domain\Tenancy\TenantContext;
use App\Models\AuthSession;
use App\Models\Device;
use App\Models\IpAllowlistEntry;
use App\Models\LoginAccount;
use App\Models\MillNetwork;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Is this sign-in (or this request of a session) on a network the person may use?
 *
 * Internet providers in Pakistan change a line's public IP many times a day, so the IP alone is a poor identity.
 * A network is trusted when any of these holds:
 *
 *   1. it is on the login's own IP list (as before);
 *   2. it is one of the mill's own networks (Security → Mill networks), for everyone of the mill;
 *   3. (unless an administrator typed an IP list for the login) the request comes from the person's own approved device (trusted, active, not reported lost) and the IP is in
 *      a country the mill works from (RICEMILL_TRUSTED_COUNTRIES, default PK) or one this person has signed in from
 *      before — so a router restart or Wi-Fi → 4G changes nothing.
 *
 * Otherwise the sign-in is held for the full check (NewNetwork: e-mail code, number, second factor). A new device,
 * a new country, a lost device all still get it. Roles listed in RICEMILL_STRICT_IP_ROLES keep the IP list only.
 */
class NetworkTrust
{
    public const ALLOWLIST = 'allowlist';

    public const MILL_NETWORK = 'mill_network';

    public const TRUSTED_DEVICE = 'trusted_device';

    public function __construct(
        private readonly IpAllowlistPolicy $allowlist,
        private readonly TenantContext $tenant,
    ) {}

    public function allows(LoginAccount $account, ?string $ip, ?string $deviceId = null, ?string $deviceUid = null): bool
    {
        return $this->reason($account, $ip, $deviceId, $deviceUid) !== null;
    }

    /** Why it is trusted (ALLOWLIST, MILL_NETWORK, TRUSTED_DEVICE), or null when it is not. */
    public function reason(LoginAccount $account, ?string $ip, ?string $deviceId = null, ?string $deviceUid = null): ?string
    {
        if ($this->allowlist->allows($account, $ip)) {
            return self::ALLOWLIST;
        }
        if ($ip !== null && $this->onMillNetwork($account, $ip)) {
            return self::MILL_NETWORK;
        }
        if (config('ricemill.auth.network_trust', 'device') !== 'device' || $this->strict($account) || $account->needsFirstSignIn() || $this->deliberateList($account)) {
            return null;
        }
        $device = $this->device($account, $deviceId, $deviceUid);
        if ($device === null) {
            return null;
        }

        return $this->countryAllowed($account, $ip) ? self::TRUSTED_DEVICE : null;
    }

    public function onMillNetwork(LoginAccount $account, string $ip): bool
    {
        if ($account->entity_id === null) {
            return false;
        }
        $cidrs = $this->tenant->runAsSystem(fn () => MillNetwork::query()->withoutGlobalScopes()
            ->where('entity_id', $account->entity_id)->pluck('cidr')->all());

        return $cidrs !== [] && IpUtils::checkIp($ip, $cidrs);
    }

    /** The two-letter country of an IP, or null when unknown (private address, no GeoIP database). */
    public function countryOf(?string $ip): ?string
    {
        $country = app(GeoIp::class)->lookup($ip)['country'] ?? null;

        return $country === null ? null : strtoupper((string) $country);
    }

    private function countryAllowed(LoginAccount $account, ?string $ip): bool
    {
        $country = $this->countryOf($ip);
        if ($country === null) {
            return true;   // a private address, or no GeoIP database: the device decides
        }
        $trusted = array_filter(array_map(fn (string $c) => strtoupper(trim($c)), explode(',', (string) config('ricemill.auth.trusted_countries', 'PK'))));
        if (in_array($country, $trusted, true)) {
            return true;
        }

        // A country this person has worked from before (a session that was let in, not one held for the check).
        return $this->tenant->runAsSystem(fn () => AuthSession::query()->withoutGlobalScopes()
            ->where('login_account_id', $account->id)->whereNull('network_pending_at')
            ->where(fn ($q) => $q->where('ip_country', $country)->orWhere('country', $country))->exists());
    }

    private function device(LoginAccount $account, ?string $deviceId, ?string $deviceUid): ?Device
    {
        if ($deviceId === null && $deviceUid === null) {
            return null;
        }

        return $this->tenant->runAsSystem(fn () => Device::query()->withoutGlobalScopes()
            ->where('login_account_id', $account->id)
            ->when($deviceId !== null, fn ($q) => $q->whereKey($deviceId), fn ($q) => $q->where('device_uid', $deviceUid))
            ->where('status', Device::STATUS_ACTIVE)->whereNotNull('trusted_at')->whereNull('reported_lost_at')
            ->first());
    }

    /**
     * An IP list an administrator typed for this login (not the networks the system added at sign-ins) is a deliberate
     * limit: the device does not override it.
     */
    private function deliberateList(LoginAccount $account): bool
    {
        return $this->tenant->runAsSystem(fn () => IpAllowlistEntry::query()->withoutGlobalScopes()->where('login_account_id', $account->id)
            ->where(fn ($q) => $q->whereNull('note')->orWhere('note', 'not like', 'Added at %'))->exists());
    }

    private function strict(LoginAccount $account): bool
    {
        $roles = array_filter(array_map('trim', explode(',', (string) config('ricemill.auth.strict_ip_roles', ''))));

        return $roles !== [] && in_array((string) $account->role?->code, $roles, true);
    }
}
