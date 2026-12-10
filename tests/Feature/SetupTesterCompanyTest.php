<?php

use App\Models\Company;
use App\Models\User;
use App\Models\UserNotification;

/**
 * Run the command and return the password it generated.
 *
 * @param  array<int, string>  $emails
 */
function runTesterCompany(array $emails = ['tester-one@example.com', 'tester-two@example.com']): string
{
    $exitCode = Artisan::call('testers:company', ['name' => '12testers', 'emails' => $emails]);

    expect($exitCode)->toBe(0);

    preg_match('/Password \(all accounts\)[ .]+([A-Za-z0-9]{16})\s/', Artisan::output(), $matches);

    return $matches[1] ?? '';
}

it('creates the company with a regular member per tester who can sign in', function () {
    $password = runTesterCompany();

    $company = Company::where('slug', '12testers')->firstOrFail();
    $tester = User::where('email', 'tester-one@example.com')->firstOrFail();

    expect($company->name)->toBe('12testers')
        ->and($company->is_active)->toBeTrue()
        ->and($company->users()->count())->toBe(2)
        ->and($tester->isCompanyAdminOf($company))->toBeFalse()
        ->and($tester->phone)->toStartWith('+27000')
        ->and(UserNotification::where('user_id', $tester->id)->whereNull('read_at')->count())->toBe(1);

    test()->postJson(route('api.v1.auth.login'), ['phone' => $tester->phone, 'password' => $password])
        ->assertSuccessful()
        ->assertJsonPath('user.id', $tester->id);
});

it('lists every tester with a mobile number to sign in with', function () {
    Artisan::call('testers:company', [
        'name' => '12testers',
        'emails' => ['tester-one@example.com', 'tester-two@example.com'],
    ]);

    $output = Artisan::output();

    expect(User::count())->toBe(2);

    foreach (User::all() as $tester) {
        expect($output)->toContain($tester->email)->toContain($tester->phone);
    }
});

it('keeps mobile numbers and adds new testers when run again', function () {
    $first = runTesterCompany();
    $phone = User::where('email', 'tester-one@example.com')->value('phone');

    $second = runTesterCompany(['Tester-One@example.com', 'tester-two@example.com', 'tester-three@example.com']);

    $company = Company::where('slug', '12testers')->firstOrFail();
    $tester = User::where('email', 'tester-one@example.com')->firstOrFail();

    expect($second)->not->toBe($first)
        ->and(Company::where('slug', '12testers')->count())->toBe(1)
        ->and($company->users()->count())->toBe(3)
        ->and($tester->phone)->toBe($phone)
        ->and(UserNotification::where('user_id', $tester->id)->count())->toBe(1);

    test()->postJson(route('api.v1.auth.login'), ['phone' => $phone, 'password' => $first])
        ->assertUnprocessable();
    test()->postJson(route('api.v1.auth.login'), ['phone' => $phone, 'password' => $second])
        ->assertSuccessful();
});

it('refuses an email that belongs to a user of another company', function () {
    $otherCompany = Company::factory()->create();
    $realUser = User::factory()->forCompany($otherCompany)->create([
        'email' => 'real@example.com',
        'password' => 'original-password',
    ]);

    test()->artisan('testers:company', ['name' => '12testers', 'emails' => ['tester-one@example.com', 'real@example.com']])
        ->assertFailed();

    expect(Company::where('slug', '12testers')->exists())->toBeFalse()
        ->and(User::where('email', 'tester-one@example.com')->exists())->toBeFalse()
        ->and($realUser->fresh()->belongsToCompany($otherCompany))->toBeTrue()
        ->and(Hash::check('original-password', $realUser->fresh()->password))->toBeTrue();
});

it('refuses an invalid email address', function () {
    test()->artisan('testers:company', ['name' => '12testers', 'emails' => ['not-an-email']])
        ->assertFailed();

    expect(User::count())->toBe(0);
});
