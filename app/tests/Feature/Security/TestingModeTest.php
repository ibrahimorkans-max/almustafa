<?php

declare(strict_types=1);

use App\Domain\Auth\AuthContextBinder;
use App\Domain\Auth\IpAllowlistPolicy;
use App\Domain\Security\TestingMode;
use App\Domain\Settings\SettingsService;
use App\Domain\Shared\BusinessRuleViolation;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\SecuritySettings;
use App\Filament\Pages\TwoFactor;
use App\Models\IpAllowlistEntry;
use App\Models\LoginAccount;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\Make;

beforeEach(function () {
    $this->entity = Make::entity('TST');
    Make::reset();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function tmSwitch(bool $on): void
{
    Make::reset();   // as the server command does it: nobody signed in
    Make::system(fn () => app(TestingMode::class)->switch($on));
}

function tmSignIn(LoginAccount $account, string $password = Make::PASSWORD): mixed
{
    return Livewire::test(Login::class)->fillForm(['username' => $account->username, 'password' => $password])->call('authenticate');
}

it('is off at first, and stops the 2FA step only while it is on', function () {
    $admin = Make::account($this->entity, 'SUPER_ADMIN');
    expect(TestingMode::active())->toBeFalse();
    tmSignIn($admin)->assertSet('awaitingCode', true);
    expect(auth('web')->check())->toBeFalse();

    tmSwitch(true);
    tmSignIn($admin, 'wrong-password')->assertHasFormErrors(['username']);   // the password is always needed
    expect(auth('web')->check())->toBeFalse();
    tmSignIn($admin)->assertHasNoFormErrors()->assertRedirect();
    expect(auth('web')->id())->toBe($admin->id);
    auth('web')->logout();

    tmSwitch(false);
    tmSignIn($admin)->assertSet('awaitingCode', true);
    expect(auth('web')->check())->toBeFalse();
});

it('stops the enrolment, first sign-in, contact, network and area checks, and brings them back', function () {
    config(['ricemill.auth.first_sign_in_check' => true, 'ricemill.auth.require_security_contact' => true]);
    $admin = Make::account($this->entity, 'SUPER_ADMIN', ['mfa' => false]);
    Make::system(function () use ($admin): void {
        $admin->forceFill(['first_sign_in_completed_at' => null])->save();
        app(SettingsService::class)->put(SettingsService::SIGN_IN_AREA, 'on', $this->entity->id);
    });
    $admin = Make::system(fn () => LoginAccount::query()->withoutGlobalScopes()->with(['role', 'person'])->find($admin->id));
    expect($admin->needsFirstSignIn())->toBeTrue()->and($admin->mfaRequired())->toBeTrue()->and($admin->missingSecurityContact())->toBeTrue();

    tmSwitch(true);
    expect($admin->needsFirstSignIn())->toBeFalse()->and($admin->mfaRequired())->toBeFalse()->and($admin->missingSecurityContact())->toBeFalse()
        ->and($admin->inSecurityCheck())->toBeFalse();
    Make::system(fn () => IpAllowlistEntry::query()->create(['entity_id' => $this->entity->id, 'login_account_id' => $admin->id, 'cidr' => '203.0.113.7/32']));
    expect(Make::system(fn () => app(IpAllowlistPolicy::class)->allows($admin, '198.51.100.9')))->toBeTrue();
    $this->actingAs($admin, 'web')->withSession(Make::webSession($admin))->get('/admin')->assertOk()->assertSee('Testing mode is on');

    tmSwitch(false);
    config(['ricemill.auth.first_sign_in_check' => false]);
    expect(Make::system(fn () => app(IpAllowlistPolicy::class)->allows($admin, '198.51.100.9')))->toBeFalse()->and($admin->mfaRequired())->toBeTrue();
});

it('sends a role without 2FA back to the set-up page once it is off', function () {
    $admin = Make::account($this->entity, 'SUPER_ADMIN', ['mfa' => false]);
    $this->actingAs($admin, 'web')->withSession(Make::webSession($admin));
    tmSwitch(true);
    $this->get('/admin')->assertOk();
    tmSwitch(false);
    $this->get('/admin')->assertRedirect(TwoFactor::getUrl());
});

it('does nothing on the live system, even when the setting is there, and ends by itself', function () {
    tmSwitch(true);
    expect(TestingMode::active())->toBeTrue();
    $env = app()->environment();
    app()->detectEnvironment(fn () => 'production');
    try {
        expect(TestingMode::active())->toBeFalse()->and(fn () => tmSwitch(true))->toThrow(BusinessRuleViolation::class, 'live');
        $this->artisan('security:testing-mode', ['state' => 'on'])->assertFailed();
    } finally {
        app()->detectEnvironment(fn () => $env);
    }
    expect(TestingMode::active())->toBeTrue();
    $this->travel(TestingMode::HOURS * 60 + 1)->minutes();
    expect(TestingMode::active())->toBeFalse();

    // A far-off date written by hand does not keep it on.
    Make::system(fn () => app(SettingsService::class)->put(SettingsService::TESTING_MODE_UNTIL, now()->addYear()->toIso8601ZuluString()));
    app()->forgetScopedInstances();
    expect(TestingMode::active())->toBeFalse();
});

it('is switched by the platform admin only', function () {
    $admin = Make::account($this->entity, 'SUPER_ADMIN');
    $this->actingAs($admin, 'web')->withSession(Make::webSession($admin));
    expect(SecuritySettings::canAccess())->toBeFalse();

    Make::reset();
    $platform = Make::platformAdmin(Make::platformOffice());
    $this->actingAs($platform, 'web')->withSession(Make::webSession($platform));
    app(AuthContextBinder::class)->bind($platform);
    Livewire::test(SecuritySettings::class)->assertActionVisible('testingMode')->callAction('testingMode');
    expect(TestingMode::active())->toBeTrue();
    Livewire::test(SecuritySettings::class)->callAction('testingMode');
    expect(TestingMode::active())->toBeFalse();
});
