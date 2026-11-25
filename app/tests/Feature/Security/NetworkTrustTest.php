<?php

declare(strict_types=1);

use App\Domain\Auth\AuthContextBinder;
use App\Domain\Auth\DeviceInfo;
use App\Domain\Auth\IpAllowlistPolicy;
use App\Domain\Auth\LoginService;
use App\Domain\Auth\NetworkTrust;
use App\Domain\Auth\NewNetwork;
use App\Domain\Tenancy\TenantContext;
use App\Http\Middleware\EnsureWebAuthSession;
use App\Models\AuditLog;
use App\Models\AuthSession;
use App\Models\IpAllowlistEntry;
use App\Models\LoginAccount;
use App\Models\MillNetwork;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\Make;

/*
 * Internet providers change a line's IP many times a day: a person's own approved device is trusted on any IP in a
 * trusted country; a new device, a new country, a deliberate IP list or a strict role still get the check.
 */

const NT_HOME = '39.45.112.10';     // where the person verified before (PK)
const NT_NEW = '39.46.200.7';       // the same provider after a router restart (PK)
const NT_ABROAD = '94.200.10.10';   // another country (AE)

beforeEach(function () {
    Mail::fake();
    config(['ricemill.auth.first_sign_in_check' => true, 'ricemill.security.super_admin_require_ip_allowlist' => true]);
    // The country of each address, without a GeoIP database.
    app()->bind(NetworkTrust::class, fn () => new class(app(IpAllowlistPolicy::class), app(TenantContext::class)) extends NetworkTrust
    {
        public function countryOf(?string $ip): ?string
        {
            return match ($ip) {
                NT_ABROAD => 'AE',
                null => null,
                default => str_starts_with($ip, '39.') ? 'PK' : null,
            };
        }
    });
    $this->entity = Make::entity('NTR');
    $this->owner = ntAccount($this->entity, 'OWNER');
    $this->device = Make::trustedDevice($this->owner, $this->uid = (string) Str::uuid());
});

function ntAccount($entity, string $role, string $note = 'Added at a sign-in from a new network (01 Nov 2026)'): LoginAccount
{
    $a = Make::account($entity, $role, ['mfa' => true]);
    Make::system(function () use ($a, $entity, $note): void {
        LoginAccount::query()->withoutGlobalScopes()->whereKey($a->id)->toBase()->update(['first_sign_in_completed_at' => now(),
            'email' => strtolower($a->username).'@example.com', 'email_verified_at' => now()]);
        IpAllowlistEntry::query()->create(['entity_id' => $entity->id, 'login_account_id' => $a->id, 'cidr' => '39.45.112.0/24', 'note' => $note]);
    });

    return ntFresh($a);
}

function ntFresh(LoginAccount $a): LoginAccount
{
    return Make::system(fn () => LoginAccount::query()->withoutGlobalScopes()->with(['role', 'person', 'entity'])->findOrFail($a->id));
}

/** A web session from an address on a device, held when the network is not trusted (as the sign-in page does). */
function ntSession(LoginAccount $a, string $ip, string $uid): AuthSession
{
    app(AuthContextBinder::class)->bind($a);
    $s = app(LoginService::class)->completeLogin($a, AuthSession::CHANNEL_WEB, new DeviceInfo($uid, 'web', 'Chrome'), $ip, 'pest', true);
    if (! app(NewNetwork::class)->allowed($a, $ip, $s->device_id)) {
        app(NewNetwork::class)->hold($s);
    }
    Make::reset();

    return Make::system(fn () => AuthSession::query()->withoutGlobalScopes()->findOrFail($s->id));
}

it('lets the person\'s own approved device sign in from a new IP without any check', function () {
    // The password check lets it through with no hold and no "new network" record.
    app(LoginService::class)->verifyPassword($this->owner->username, Make::PASSWORD, NT_NEW, $this->uid, newNetworkCheck: true);
    Make::reset();
    $s = ntSession(ntFresh($this->owner), NT_NEW, $this->uid);

    expect($s->network_pending_at)->toBeNull()
        ->and(Make::system(fn () => app(NetworkTrust::class)->reason(ntFresh($this->owner), NT_NEW, $s->device_id)))->toBe(NetworkTrust::TRUSTED_DEVICE)
        // Nothing was added to the IP list: the device, not the address, is what is trusted.
        ->and(Make::system(fn () => IpAllowlistEntry::query()->withoutGlobalScopes()->where('login_account_id', $this->owner->id)->count()))->toBe(1);
});

it('still holds a new device, a lost device and a new country for the full check', function () {
    expect(ntSession(ntFresh($this->owner), NT_NEW, (string) Str::uuid())->network_pending_at)->not->toBeNull();          // new device
    expect(ntSession(ntFresh($this->owner), NT_ABROAD, $this->uid)->network_pending_at)->not->toBeNull();                 // new country

    Make::system(fn () => $this->device->newQuery()->withoutGlobalScopes()->whereKey($this->device->id)->toBase()->update(['reported_lost_at' => now()]));
    expect(Make::system(fn () => app(NetworkTrust::class)->allows(ntFresh($this->owner), NT_NEW, $this->device->id)))->toBeFalse(); // lost
});

it('trusts a country the person has worked from before', function () {
    Make::system(fn () => AuthSession::query()->withoutGlobalScopes()->where('login_account_id', $this->owner->id)->delete());
    $before = ntSession(ntFresh($this->owner), NT_HOME, $this->uid);
    Make::system(fn () => AuthSession::query()->withoutGlobalScopes()->whereKey($before->id)->toBase()->update(['ip_country' => 'AE']));

    expect(Make::system(fn () => app(NetworkTrust::class)->allows(ntFresh($this->owner), NT_ABROAD, $this->device->id)))->toBeTrue();
});

it('keeps an IP list an administrator typed, and strict roles, on the list only', function () {
    $clerk = ntAccount($this->entity, 'ACCOUNTANT', note: 'Office only');
    $device = Make::trustedDevice($clerk, (string) Str::uuid());
    expect(Make::system(fn () => app(NetworkTrust::class)->allows(ntFresh($clerk), NT_NEW, $device->id)))->toBeFalse();

    config(['ricemill.auth.strict_ip_roles' => 'OWNER,SUPER_ADMIN']);
    expect(Make::system(fn () => app(NetworkTrust::class)->allows(ntFresh($this->owner), NT_NEW, $this->device->id)))->toBeFalse();

    config(['ricemill.auth.strict_ip_roles' => '', 'ricemill.auth.network_trust' => 'ip']);
    expect(Make::system(fn () => app(NetworkTrust::class)->allows(ntFresh($this->owner), NT_NEW, $this->device->id)))->toBeFalse();
});

it('trusts the mill\'s own networks for everyone, on any device', function () {
    Make::system(fn () => (new MillNetwork)->forceFill(['entity_id' => $this->entity->id, 'cidr' => '39.46.200.0/24', 'label' => 'Mill PTCL'])->save());

    expect(ntSession(ntFresh($this->owner), NT_NEW, (string) Str::uuid())->network_pending_at)->toBeNull()
        ->and(Make::system(fn () => app(NetworkTrust::class)->reason(ntFresh($this->owner), NT_NEW)))->toBe(NetworkTrust::MILL_NETWORK);
});

it('keeps the session going when the IP changes on an approved device, and notes it', function () {
    $s = ntSession(ntFresh($this->owner), NT_HOME, $this->uid);
    $web = [EnsureWebAuthSession::SESSION_KEY => $s->id];

    $this->actingAs(ntFresh($this->owner), 'web')->withSession($web)->withServerVariables(['REMOTE_ADDR' => NT_NEW])->get('/admin')->assertOk();

    expect(Make::system(fn () => AuthSession::query()->withoutGlobalScopes()->find($s->id)))
        ->revoked_at->toBeNull()->ip->toBe(NT_NEW)->network_pending_at->toBeNull()
        ->and(Make::system(fn () => AuditLog::query()->withoutGlobalScopes()->where('action', 'auth.session.ip_changed')->exists()))->toBeTrue();
});

it('asks for the check on the same screen — not a sign-out — when the IP moves to a network that is not trusted', function () {
    $s = ntSession(ntFresh($this->owner), NT_HOME, $this->uid);
    expect($s->network_pending_at)->toBeNull();
    $web = [EnsureWebAuthSession::SESSION_KEY => $s->id];

    // Another country: the approved device alone is not enough.
    $this->actingAs(ntFresh($this->owner), 'web')->withSession($web)->withServerVariables(['REMOTE_ADDR' => NT_ABROAD])
        ->get('/admin')->assertRedirect('/admin/new-network');

    expect(Make::system(fn () => AuthSession::query()->withoutGlobalScopes()->find($s->id)))
        ->revoked_at->toBeNull()->network_pending_at->not->toBeNull();
});

it('keeps an approved phone working over the API when its mobile network changes IP', function () {
    $phone = 'phone-'.Str::random(12);   // Make::apiTokens approves this phone for the Owner
    $headers = Make::apiHeaders(Make::apiTokens($this->owner, $phone), $phone);

    $this->withServerVariables(['REMOTE_ADDR' => NT_NEW])->getJson('/api/v1/auth/me', $headers)->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => NT_ABROAD])->getJson('/api/v1/auth/me', $headers)->assertUnauthorized();
});
