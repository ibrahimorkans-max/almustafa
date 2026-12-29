<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Audit\AuditLogger;
use App\Domain\Auth\AuthContextBinder;
use App\Domain\Auth\IpAllowlistPolicy;
use App\Domain\Auth\NetworkTrust;
use App\Domain\Auth\NewNetwork;
use App\Domain\Auth\SessionService;
use App\Domain\Saas\CustomerAccess;
use App\Domain\Saas\PaymentGate;
use App\Domain\Security\Lockdown;
use App\Domain\Security\SignInArea;
use App\Domain\Security\TestingMode;
use App\Domain\Tenancy\TenantContext;
use App\Filament\Pages\PaymentRequiredPage;
use App\Models\AuthSession;
use App\Models\LoginAccount;
use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after Filament's Authenticate middleware on every panel request:
 *  - the web session must map to a live auth_sessions row (revocation, absolute + idle expiry);
 *  - IP allowlist is re-checked;
 *  - Owner's working entity is applied;
 *  - a new user's first sign-in, accounts that must enroll 2FA or change their password are confined to those pages.
 */
final class EnsureWebAuthSession
{
    public const SESSION_KEY = 'auth_session_id';

    public const WORKING_ENTITY_KEY = 'working_entity_id';

    /** The only screen of a sign-in held for a new network (App\Domain\Auth\NewNetwork). */
    public const NEW_NETWORK_ROUTE = 'filament.admin.pages.new-network';

    /** Route names reachable while 2FA enrollment / password change is pending. */
    private const ALWAYS_ALLOWED = [
        'filament.admin.auth.logout',
        'filament.admin.pages.two-factor',
        'filament.admin.pages.change-password',
        'filament.admin.pages.first-sign-in',
        'filament.admin.pages.security-email',
    ];

    public function __construct(
        private readonly SessionService $sessions,
        private readonly AuthContextBinder $binder,
        private readonly IpAllowlistPolicy $ipAllowlist,
        private readonly TenantContext $tenant,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $account = Filament::auth()->user();
        if (! $account instanceof LoginAccount) {
            return $next($request);
        }

        $sessionId = $request->session()->get(self::SESSION_KEY);
        $session = $sessionId === null ? null
            : $this->tenant->runAsSystem(fn () => AuthSession::query()->find($sessionId));
        $ownSession = $session !== null && $session->login_account_id === $account->id;

        // Establish context first, so even the sign-out path below writes inside the right entity.
        $working = $account->isOwner() ? $request->session()->get(self::WORKING_ENTITY_KEY) : null;
        $this->binder->bind($account, $ownSession ? $session : null, $ownSession ? $session->device_id : null, $working);

        if (! $account->isActive()) {
            return $this->endSession($request, $ownSession ? $session : null, 'account_'.$account->status,
                $account->isAccessWithdrawn() ? 'Access disabled, contact your administrator.' : null);
        }

        if (app(Lockdown::class)->blocks($account)) {
            return $this->endSession($request, $ownSession ? $session : null, 'lockdown', Lockdown::MESSAGE);
        }

        if (app(CustomerAccess::class)->signInBlocked($account)) {
            return $this->endSession($request, $ownSession ? $session : null, 'customer_cancelled', app(CustomerAccess::class)->message('cancelled'));
        }

        $idle = (int) config('ricemill.auth.web_idle_minutes');
        if (! $ownSession || ! $this->sessions->isUsable($session, $idle)) {
            return $this->endSession($request, $ownSession ? $session : null, 'expired_or_revoked');
        }

        // Signed in from a new network or a device not approved yet: held on "Verify this sign-in", with no rights,
        // until the e-mail code (or, for a network, an approval) proves it.
        $held = ($session->network_pending_at !== null || $session->device_pending_at !== null) && ! TestingMode::active();
        if ($held) {
            $request->attributes->set(NewNetwork::HELD, true);
            if (! $request->is('livewire/*')) {
                $route = $request->route()?->getName();
                if ($route !== self::NEW_NETWORK_ROUTE && $route !== 'filament.admin.auth.logout') {
                    return redirect()->route(self::NEW_NETWORK_ROUTE);
                }
            }
        } elseif ($request->ip() !== $session->ip) {
            // The IP changed during the session (router restart, Wi-Fi → 4G …).
            $trust = app(NetworkTrust::class);
            if ($trust->allows($account, $request->ip(), $session->device_id)) {
                $this->tenant->runAsSystem(fn () => AuthSession::query()->withoutGlobalScopes()->whereKey($session->id)->toBase()->update(['ip' => $request->ip()]));
                app(AuditLogger::class)->record('auth.session.ip_changed', $account, meta: ['session_id' => $session->id, 'from' => $session->ip, 'to' => $request->ip(),
                    'why' => $trust->reason($account, $request->ip(), $session->device_id)]);
            } elseif (app(NewNetwork::class)->possible($account)) {
                // Not ended: held on "Verify this sign-in" until the person proves it, then the work goes on.
                $this->tenant->runAsSystem(fn () => AuthSession::query()->withoutGlobalScopes()->whereKey($session->id)->toBase()
                    ->update(['ip' => $request->ip(), 'code_proven_at' => null]));
                $session->forceFill(['ip' => $request->ip(), 'code_proven_at' => null]);
                app(NewNetwork::class)->hold($session);
                if (! $request->is('livewire/*')) {
                    return redirect()->route(self::NEW_NETWORK_ROUTE);
                }
                $request->attributes->set(NewNetwork::HELD, true);
            } else {
                $this->sessions->revoke($session, 'ip_not_allowed');

                return $this->endSession($request, null, 'ip_not_allowed');
            }
        }

        // "Only inside the mill": the session's own last position (reported by the page every few minutes)
        // must be recent and inside the mill; otherwise it ends here.
        $area = app(SignInArea::class);
        if ($area->enforced($account)) {
            $fresh = $session->location_at !== null && $session->location_at->gt(now()->subMinutes(SignInArea::STALE_MINUTES));
            if (! $fresh || ! $area->inside($area->mills($account), (float) $session->latitude, (float) $session->longitude, $session->location_accuracy_m)) {
                $this->sessions->revoke($session, SignInArea::OUTSIDE);

                return $this->endSession($request, null, SignInArea::OUTSIDE, SignInArea::message($fresh ? SignInArea::OUTSIDE : SignInArea::LOCATION_NEEDED));
            }
        }

        $this->sessions->touch($session);
        if ($held) {
            return $next($request);   // only the new-network screen (no rights), nothing else asked yet
        }

        $route = $request->route()?->getName();
        $livewire = $request->is('livewire/*');
        if (! $livewire && ! in_array($route, self::ALWAYS_ALLOWED, true)) {
            // A new user first confirms an e-mail address and gives their own details (FirstSignInPage).
            if ($account->needsFirstSignIn()) {
                return redirect()->route('filament.admin.pages.first-sign-in');
            }
            if ($account->mfaRequired() && ! $account->hasMfa()) {
                return redirect()->route('filament.admin.pages.two-factor');
            }
            if ($account->must_change_password) {
                return redirect()->route('filament.admin.pages.change-password');
            }
            // The SaaS owner, Owners and Super Admins must have an e-mail (every security code goes there) and a mobile.
            if ($account->missingSecurityContact()) {
                return redirect()->route('filament.admin.pages.security-email');
            }
        }

        // SaaS: the free trial is over: the payment page, and nothing else.
        if (app(CustomerAccess::class)->paymentDue($account) !== null && ! PaymentGate::allows($request)) {
            if ($livewire) {
                abort(403, 'Payment is needed before this can be used.');
            }

            return redirect(PaymentRequiredPage::getUrl());
        }
        // Blocked: signed in, but no screen with the company's data opens (the start page explains).
        if (app(CustomerAccess::class)->blocked($account) && ! PaymentGate::allowsBlocked($request)) {
            if ($livewire) {
                abort(403, 'This account is blocked.');
            }

            return redirect(Filament::getUrl());
        }

        return $next($request);
    }

    private function endSession(Request $request, ?AuthSession $session, string $reason, ?string $message = null): Response
    {
        if ($session !== null && $session->revoked_at === null) {
            $this->sessions->revoke($session, $reason);
        }

        Filament::auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($message !== null) {
            Notification::make()->title($message)->danger()->persistent()->send();
        }

        return redirect()->to(Filament::getLoginUrl());
    }
}
