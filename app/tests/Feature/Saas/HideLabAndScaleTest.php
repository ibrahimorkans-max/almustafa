<?php

declare(strict_types=1);

use App\Domain\Accounts\PurchaseBillService;
use App\Domain\Auth\AuthContextBinder;
use App\Domain\Gate\GateService;
use App\Domain\Gate\ManualWeight;
use App\Domain\Gate\SlipRenderer;
use App\Domain\Gate\WeighModes;
use App\Filament\Pages\ConnectWeighbridge;
use App\Filament\Pages\FeaturesGuide;
use App\Filament\Pages\LabQueuePage;
use App\Filament\Pages\LabTestEntryPage;
use App\Filament\Pages\LiveWeightPage;
use App\Filament\Pages\ManualWeighingPage;
use App\Filament\Resources\Gate\DeductionRuleResource;
use App\Filament\Resources\Gate\GateEntryResource;
use App\Filament\Resources\Gate\GateEntryResource\Pages\ViewGateEntry;
use App\Filament\Resources\Gate\LabParameterResource;
use App\Filament\Resources\Gate\ScaleResource;
use App\Filament\Resources\Gate\WeighmentCheckResource;
use App\Filament\Resources\Platform\CustomerResource;
use App\Filament\Resources\Platform\CustomerResource\Pages\ManageCustomers;
use App\Models\Customer;
use App\Models\LoginAccount;
use App\Support\TenantFeatureFlags;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\AccountsFixtures;
use Tests\Support\GateFixtures;
use Tests\Support\Make;

beforeEach(function () {
    $this->f = new AccountsFixtures(Make::entity('HLS'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function hlsHide(object $t, bool $lab, bool $scale): void
{
    Make::system(fn () => Customer::query()->findOrFail($t->f->entity->customer_id)->forceFill(['hide_lab_tests' => $lab, 'hide_weight_scale' => $scale])->save());
    TenantFeatureFlags::forget();
}

function hlsSignIn(object $t, LoginAccount $account): void
{
    app(AuthContextBinder::class)->bind($account);
    $t->actingAs($account, 'web')->withSession(Make::webSession($account));
    $t->f->as($account);
}

it('hides every lab screen and right while the lab is hidden, and brings them back', function () {
    hlsSignIn($this, $this->f->owner);
    $lab = fn () => [LabQueuePage::canAccess(), LabTestEntryPage::canAccess(), LabParameterResource::canViewAny(), DeductionRuleResource::canViewAny()];
    expect($lab())->toBe([true, true, true, true]);

    hlsHide($this, true, false);
    hlsSignIn($this, $this->f->owner);
    expect($lab())->toBe([false, false, false, false])
        ->and(auth('web')->user()->hasPermission('lab.test'))->toBeFalse()
        ->and(ScaleResource::canViewAny())->toBeTrue()
        ->and(WeighModes::effective($this->f->entity->id)['modes'] ?? WeighModes::enabled($this->f->entity->id))->toBe([WeighModes::NO_LAB]);
    $this->get(LabQueuePage::getUrl())->assertForbidden();
    Livewire::test(FeaturesGuide::class)->assertOk()->assertDontSeeText('lab test');

    hlsHide($this, false, false);
    hlsSignIn($this, $this->f->owner);
    expect($lab())->toBe([true, true, true, true]);
});

it('hides every weighbridge screen while the scale is hidden', function () {
    hlsHide($this, false, true);
    hlsSignIn($this, $this->f->owner);
    expect([ScaleResource::canViewAny(), WeighmentCheckResource::canViewAny(), LiveWeightPage::canAccess(), ConnectWeighbridge::canAccess(), ManualWeighingPage::canAccess()])
        ->toBe([false, false, false, false, false])
        ->and(LabQueuePage::canAccess())->toBeTrue();
    $this->get(LiveWeightPage::getUrl())->assertForbidden();
});

it('receives and bills paddy with typed weights only when both are hidden', function () {
    hlsHide($this, true, true);
    hlsSignIn($this, $this->f->owner);
    $gate = app(GateService::class);
    $e = $gate->arrive(['registration_no' => 'MNA211234', 'sauda_id' => $this->f->sauda->id, 'bag_count' => 400]);
    expect($e->weigh_mode)->toBe(WeighModes::NO_LAB);

    $page = $this->get(GateEntryResource::getUrl('view', ['record' => $e]))->assertOk();
    $page->assertDontSeeText('Lab test')->assertDontSeeText('eighbridge')->assertDontSeeText('Moisture');
    Livewire::test(ViewGateEntry::class, ['record' => $e->id])->assertOk()->assertSee('Enter weight');

    app(ManualWeight::class)->record($e->fresh(), 'gross', '25480');
    $gate->markUnloaded($e->fresh(), godown: $this->f->inv->silo);
    app(ManualWeight::class)->record($e->fresh(), 'tare', '10230');
    $this->f->inv->gate->settle($gate, $e->fresh());
    $gate->issueSlip($e->fresh());
    $e = $e->fresh();
    expect($e->net_kg)->toBe('15250.000')->and(app(SlipRenderer::class)->pdf($e))->toStartWith('%PDF');

    $bill = $this->f->billFor($e);   // drafted by the slip
    $this->f->as($this->f->accountant);
    expect(app(PurchaseBillService::class)->post($bill)->status)->toBe('posted')->and($bill->fresh()->net_paise)->toBeGreaterThan(0);

    hlsSignIn($this, $this->f->owner);
    foreach (['/', 'gate/vehicle-register', 'gate/gate-entries'] as $path) {
        $response = $this->get('/admin/'.ltrim($path, '/'));
        if ($response->status() === 200) {
            $response->assertDontSeeText('Lab test')->assertDontSeeText('Weighbridge');
        }
    }
});

it('keeps the weighbridge working, up to the purchase bill, when only the lab is hidden', function () {
    hlsHide($this, true, false);
    hlsSignIn($this, $this->f->owner);
    expect([ScaleResource::canViewAny(), LiveWeightPage::canAccess(), ConnectWeighbridge::canAccess(), WeighmentCheckResource::canViewAny()])->toBe([true, true, true, true]);

    $gate = app(GateService::class);
    $scale = $this->f->inv->gate->scale;
    $e = $gate->arrive(['registration_no' => 'MNA211234', 'sauda_id' => $this->f->sauda->id, 'bag_count' => 400]);
    $gate->recordWeighment($e, 'gross', '25480', $scale, GateFixtures::readings('25480'), str_repeat('a', 64));
    $gate->markUnloaded($e->fresh(), godown: $this->f->inv->silo);
    $gate->recordWeighment($e->fresh(), 'tare', '10230', $scale, GateFixtures::readings('10230'), str_repeat('a', 64));
    $this->f->inv->gate->settle($gate, $e->fresh());
    $gate->issueSlip($e->fresh());
    $this->get(GateEntryResource::getUrl('view', ['record' => $e]))->assertOk()->assertDontSeeText('Lab test')->assertDontSeeText('Moisture');

    expect($e->fresh()->net_kg)->toBe('15250.000')->and($this->f->billFor($e->fresh())->net_paise)->toBeGreaterThan(0);
});

it('is switched per customer by the SaaS owner only, and leaves other customers alone', function () {
    // The platform's own company is not in the list of customers.
    $office = Make::entity('PLT');
    Make::system(fn () => $office->forceFill(['customer_id' => Make::customer('OWN')->id])->save());
    $platform = Make::platformAdmin($office);
    $customer = Make::system(fn () => Customer::query()->findOrFail($this->f->entity->customer_id));
    $this->actingAs($platform, 'web')->withSession(Make::webSession($platform));
    $this->f->as($platform);
    Livewire::test(ManageCustomers::class)->assertOk()
        ->call('updateTableColumnState', 'hide_lab_tests', (string) $customer->getKey(), true)
        ->call('updateTableColumnState', 'hide_weight_scale', (string) $customer->getKey(), true);
    $customer = Make::system(fn () => $customer->fresh());
    expect((bool) $customer->hide_lab_tests)->toBeTrue()->and((bool) $customer->hide_weight_scale)->toBeTrue();

    $other = Make::system(fn () => Customer::query()->whereKeyNot($customer->id)->first()) ?? Make::customer('OTH');
    expect(TenantFeatureFlags::hiddenRights($customer->id))->toContain('lab.test', 'weighment.manual')
        ->and(TenantFeatureFlags::hiddenRights($other->id))->toBe([]);

    hlsSignIn($this, $this->f->owner);
    expect(CustomerResource::canAccess())->toBeFalse();
    $this->get(CustomerResource::getUrl())->assertForbidden();
});
