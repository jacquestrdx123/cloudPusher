<?php

use App\Filament\Resources\DeviceTokens\Pages\CreateDeviceToken;
use App\Filament\Resources\UserGroups\Pages\EditUserGroup;
use App\Filament\Resources\UserGroups\RelationManagers\UsersRelationManager;
use App\Models\Company;
use App\Models\User;
use App\Models\UserGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    Filament::bootCurrentPanel();

    $this->company = Company::factory()->create();
    $this->group = UserGroup::factory()->create(['company_id' => $this->company->id]);
    $this->member = User::factory()->forCompany($this->company)->create();
    $this->outsider = User::factory()->forCompany(Company::factory()->create())->create();

    $this->actingAs(User::factory()->admin()->create());
    Filament::setTenant($this->company);
});

it('attaches a company member to a user group', function () {
    Livewire::test(UsersRelationManager::class, [
        'ownerRecord' => $this->group,
        'pageClass' => EditUserGroup::class,
    ])
        ->assertOk()
        ->callAction(TestAction::make('attach')->table(), ['recordId' => $this->member->getKey()])
        ->assertHasNoFormErrors();

    expect($this->group->users()->whereKey($this->member->getKey())->exists())->toBeTrue();
});

it('does not attach a user of another company to a user group', function () {
    Livewire::test(UsersRelationManager::class, [
        'ownerRecord' => $this->group,
        'pageClass' => EditUserGroup::class,
    ])
        ->callAction(TestAction::make('attach')->table(), ['recordId' => $this->outsider->getKey()])
        ->assertHasFormErrors(['recordId']);

    expect($this->group->users()->count())->toBe(0);
});

it('offers only company members when registering a device token', function () {
    Livewire::test(CreateDeviceToken::class)
        ->assertOk()
        ->assertSee($this->member->name)
        ->assertDontSee($this->outsider->name);
});
