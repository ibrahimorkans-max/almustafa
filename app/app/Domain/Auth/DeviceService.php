<?php

declare(strict_types=1);

namespace App\Domain\Auth;

use App\Domain\Approvals\Actions\TrustDevice;
use App\Domain\Approvals\ApprovalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Auth\Exceptions\AuthenticationFailed;
use App\Domain\Security\SecurityNotifier;
use App\Domain\Security\TestingMode;
use App\Domain\Settings\SettingsService;
use App\Domain\Tenancy\TenantContext;
use App\Models\ApprovalRequest;
use App\Models\AuthSession;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Entity;
use App\Models\LoginAccount;
use App\Models\Role;
use Illuminate\Support\Facades\DB;

final class DeviceService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ApprovalService $approvals,
        private readonly SessionService $sessions,
    ) {}

    /**
     * Finds or registers the device for this account and decides whether it may sign in.
     *
     * @param  bool  $web  a web sign-in: a device not approved yet goes on and the session is held until the code sent
     *                     to the login's e-mail proves it (NewNetwork), instead of waiting for another Owner
     *
     * @throws AuthenticationFailed
     */
    public function resolveForLogin(LoginAccount $account, DeviceInfo $info, ?string $ip, bool $web = false, bool $proven = false): Device
    {
        $device = Device::query()
            ->where('login_account_id', $account->id)
            ->where('device_uid', $info->uid)
            ->first();

        if ($device === null) {
            // Gate agents must be registered by an administrator first (they hold a signing key).
            if ($info->platform === 'agent') {
                $this->audit->record('auth.login.blocked', $account, meta: ['reason' => 'agent_not_registered']);

                throw new AuthenticationFailed(AuthenticationFailed::DEVICE_NOT_ALLOWED, 'agent_not_registered', 403);
            }
            $this->assertBelowLimit($account);
            $device = Device::query()->create([
                'entity_id' => $account->entity_id,
                'login_account_id' => $account->id,
                'device_uid' => $info->uid,
                'name' => $info->name,
                'platform' => $info->platform,
                'status' => Device::STATUS_ACTIVE,
            ]);
        }

        if (! $device->isUsable()) {
            $this->audit->record('auth.login.blocked', $account, meta: ['reason' => 'device_'.$device->status, 'device_id' => $device->id]);

            throw new AuthenticationFailed(AuthenticationFailed::DEVICE_NOT_ALLOWED, 'device_'.$device->status, 403);
        }

        if (! $device->isTrusted() && $this->requiresTrustedDevice($account, $device)) {
            $this->handleUntrustedDevice($account, $device, $web, $proven);
        }

        // A phone's browser and its installed app share the device cookie: once signed in from the app, it is the app.
        if ($info->platform === 'pwa' && $device->platform === 'web') {
            $device->forceFill(['platform' => 'pwa', 'name' => $info->name ?? $device->name]);
        }
        $device->forceFill(['last_seen_at' => now(), 'last_ip' => $ip])->save();

        return $device;
    }

    public function revoke(Device $device, string $reason): void
    {
        DB::transaction(function () use ($device, $reason): void {
            $device->status = Device::STATUS_REVOKED;
            $device->save();
            $this->sessions->revokeForDevice($device, 'device_revoked');
            $this->audit->record('device.revoked', $device, meta: ['reason' => $reason]);
        });
    }

    /**
     * The device keeps its sessions so it can receive the instruction: every API call then
     * answers 403 wipe_required until the device deletes its local data and acknowledges.
     */
    public function requestWipe(Device $device, string $reason): void
    {
        DB::transaction(function () use ($device, $reason): void {
            $device->status = Device::STATUS_WIPE_PENDING;
            $device->wipe_requested_at = now();
            $device->wipe_requested_by = app(ActorContext::class)->accountId();
            $device->save();
            $this->audit->record('device.wipe_requested', $device, meta: ['reason' => $reason]);
        });
    }

    /**
     * Lost or stolen: phones, PWA and gate PCs get a wipe of their encrypted local data at their next
     * sync (until then every API call answers wipe_required, so no data can be read through it); a
     * browser-only device is revoked. Optionally the user is signed out on every other device too.
     */
    public function markLost(Device $device, string $reason, bool $signOutEverywhere): void
    {
        DB::transaction(function () use ($device, $reason, $signOutEverywhere): void {
            $device->forceFill(['reported_lost_at' => now()])->save();
            if (in_array($device->platform, ['android', 'ios', 'pwa', 'agent'], true) && $device->status === Device::STATUS_ACTIVE) {
                $this->requestWipe($device, 'reported lost: '.$reason);
            } elseif ($device->isUsable()) {
                $this->revoke($device, 'reported lost: '.$reason);
            }
            $others = 0;
            if ($signOutEverywhere) {
                $sessions = AuthSession::query()->where('login_account_id', $device->login_account_id)
                    ->whereNull('revoked_at')->where('device_id', '!=', $device->id)->get();
                $sessions->each(fn (AuthSession $s) => $this->sessions->revoke($s, 'device_lost'));
                $others = $sessions->count();
            }
            $this->audit->record('device.reported_lost', $device, meta: ['reason' => $reason, 'other_sessions_ended' => $others]);
        });

        $owner = $device->loginAccount;
        app(SecurityNotifier::class)->owners($device->entity_id, 'Device reported lost: '.($device->name ?? $device->device_uid),
            'Device of '.($owner->username ?? 'unknown').' reported lost by '.(app(ActorContext::class)->account()->username ?? 'system')
            .". Reason: {$reason}. Its local data will be wiped at its next sync."
            .($signOutEverywhere ? ' The user was signed out on all other devices.' : ''));
    }

    /** Called by the device after it erased its local data. Ends all its sessions. */
    public function acknowledgeWipe(Device $device): void
    {
        DB::transaction(function () use ($device): void {
            $device->status = Device::STATUS_WIPED;
            $device->wiped_at = now();
            $device->save();
            $this->sessions->revokeForDevice($device, 'wiped');
            $this->audit->record('device.wiped', $device);
        });
    }

    /**
     * Registers a gate agent PC for an account and returns its request-signing secret.
     * The secret is shown exactly once; only its encrypted form is stored.
     *
     * @return array{device: Device, secret: string}
     */
    public function registerAgent(LoginAccount $account, string $deviceUid, string $name): array
    {
        return DB::transaction(function () use ($account, $deviceUid, $name): array {
            $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $device = Device::query()->create([
                'entity_id' => $account->entity_id,
                'login_account_id' => $account->id,
                'device_uid' => $deviceUid,
                'name' => $name,
                'platform' => 'agent',
                'status' => Device::STATUS_ACTIVE,
            ]);
            $device->forceFill(['signing_secret' => $secret, 'trusted_at' => now(), 'trusted_by' => app(ActorContext::class)->accountId()])->save();
            $this->audit->record('device.agent_registered', $device, meta: ['login_account_id' => $account->id]);

            return ['device' => $device, 'secret' => $secret];
        });
    }

    public function trust(Device $device, ?string $trustedBy, string $how): void
    {
        $device->trusted_at = now();
        $device->trusted_by = $trustedBy;
        $device->save();
        $this->audit->record('device.trusted', $device, meta: ['how' => $how]);
    }

    /**
     * Either trusts the device (first device during installation) or files a
     * maker-checker request for another Owner and refuses the login.
     *
     * @throws AuthenticationFailed
     */
    /**
     * Owners always (when configured); everyone else by the mill's rule under Security → Sign-in
     * rules: "everyone" (except attendance-only employees, whose phone HR approves), "selected"
     * accounts, or off. Registered gate agents are trusted when they are registered.
     */
    public function requiresTrustedDevice(LoginAccount $account, ?Device $device = null): bool
    {
        if (TestingMode::active()) {
            return false;
        }
        if ($account->isOwner()) {
            return (bool) config('ricemill.security.super_admin_require_trusted_device');
        }
        if ($device?->platform === 'agent') {
            return false;
        }

        return match (app(SettingsService::class)->trustedDevicesMode($account->entity_id)) {
            'everyone' => ! in_array($account->role?->code, (array) config('ricemill.security.trusted_devices_exempt_roles'), true),
            'selected' => $account->require_trusted_device,
            default => false,
        };
    }

    /** The devices a person has in use (not revoked or wiped); gate agents are not counted. */
    public static function devicesInUse(LoginAccount $account): int
    {
        return Device::query()->where('login_account_id', $account->id)->where('platform', '!=', 'agent')
            ->where('status', Device::STATUS_ACTIVE)->count();
    }

    /** A new device is refused once the person has as many as the mill allows (0: no limit; the product owner is never limited). */
    private function assertBelowLimit(LoginAccount $account): void
    {
        $limit = (int) app(SettingsService::class)->get(SettingsService::MAX_DEVICES, $account->entity_id);
        if ($limit <= 0 || TestingMode::active() || $account->isPlatformAdmin() || self::devicesInUse($account) < $limit) {
            return;
        }
        $this->audit->record('auth.login.blocked', $account, meta: ['reason' => 'device_limit', 'limit' => $limit]);

        throw new AuthenticationFailed(AuthenticationFailed::DEVICE_LIMIT, 'device_limit', 403);
    }

    private function handleUntrustedDevice(LoginAccount $account, Device $device, bool $web = false, bool $proven = false): void
    {
        $hasTrusted = Device::query()->where('login_account_id', $account->id)->whereNotNull('trusted_at')->exists();

        // Installation only: the very first Owner device, so somebody can sign in at all.
        if (! $hasTrusted && $account->isOwner() && config('ricemill.security.bootstrap_trust_first_device')) {
            $this->trust($device, null, 'bootstrap_first_device');

            return;
        }
        // SaaS: a new customer's first Owner has nobody to approve its first device; the same "installation"
        // rule, once per customer (until any of its Owners has a trusted device).
        if (! $hasTrusted && $account->isOwner() && ! $account->isPlatformAdmin() && $account->customerId() !== null
            && ! $this->ownersApproveDevices($account->customerId())) {
            $this->trust($device, null, 'customer_first_device');

            return;
        }

        // A new person's first sign-in opens no screen until the e-mail is confirmed; this device is approved
        // then (FirstSignIn::complete), while it is still their only one.
        if (! $hasTrusted && $account->needsFirstSignIn()) {
            $this->audit->record('device.first_sign_in_admitted', $device);

            return;
        }
        // The person typed a right code from their own authenticator app at this sign-in: that proves the device.
        if ($proven && $account->hasMfa()) {
            $this->trust($device, null, 'proved_by_authenticator');
            // An approval asked for at an earlier try is no longer needed: withdrawn in the person's own name.
            ApprovalRequest::query()->where('action', TrustDevice::KEY)->where('status', ApprovalRequest::STATUS_PENDING)->get()
                ->filter(fn (ApprovalRequest $r) => ($r->payload['device_id'] ?? null) === $device->id)
                ->each(fn (ApprovalRequest $r) => $this->approvals->cancel($r, $account));

            return;
        }
        // A web sign-in by somebody with an e-mail on the login: the code sent there approves the device (the session
        // is held until then, LoginService::completeLogin). Nobody else has to approve it.
        if ($web && app(NewNetwork::class)->canProveDevice($account)) {
            $this->audit->record('device.held_for_email_code', $device);

            return;
        }

        $pending = ApprovalRequest::query()
            ->where('action', TrustDevice::KEY)
            ->where('status', ApprovalRequest::STATUS_PENDING)
            ->get()
            ->contains(fn (ApprovalRequest $r) => ($r->payload['device_id'] ?? null) === $device->id);

        if (! $pending) {
            $this->approvals->submitFor($account, TrustDevice::KEY, ['device_id' => $device->id],
                ($account->isOwner() ? 'Trust new Owner device' : 'Trust new device')." '".($device->name ?? $device->platform)."' for {$account->username}",
                'Automatic request: sign-in attempt from an untrusted device', systemInitiated: true);
        }

        $this->audit->record('auth.login.blocked', $account, meta: ['reason' => 'device_not_trusted', 'device_id' => $device->id]);

        throw new AuthenticationFailed(AuthenticationFailed::DEVICE_PENDING_APPROVAL, 'device_not_trusted', 403);
    }

    /**
     * Whether the customer's Owners approve new Owner devices: always for the first installation, and for a
     * customer opened by sign-up or the platform once any of its active Owners has a trusted device.
     */
    private function ownersApproveDevices(string $customerId): bool
    {
        return app(TenantContext::class)->runAsSystem(fn () => Customer::query()->whereKey($customerId)->whereNull('source')->exists()   // the first installation: Owners approve
            || Device::query()->whereNotNull('trusted_at')
                ->whereIn('login_account_id', LoginAccount::query()->where('status', LoginAccount::STATUS_ACTIVE)
                    ->whereIn('entity_id', Entity::query()->where('customer_id', $customerId)->select('id'))
                    ->whereIn('role_id', Role::query()->where('is_super_admin', true)->select('id'))->select('id'))
                ->exists());
    }
}
