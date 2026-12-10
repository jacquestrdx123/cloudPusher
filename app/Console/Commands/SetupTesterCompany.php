<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\PushNotification;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Signature('testers:company
    {name : Name of the isolated company the testers sign in to}
    {emails* : Email address of each tester}')]
#[Description('Create or refresh an isolated company with one sign-in per external tester')]
class SetupTesterCompany extends Command
{
    public function handle(): int
    {
        $name = trim((string) $this->argument('name'));
        $slug = Str::slug($name);

        /** @var array<int, string> $emails */
        $emails = collect((array) $this->argument('emails'))
            ->map(fn (string $email): string => Str::lower(trim($email)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($slug === '') {
            $this->components->error('Provide a company name.');

            return self::FAILURE;
        }

        foreach ($emails as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $this->components->error("{$email} is not a valid email address.");

                return self::FAILURE;
            }

            if ($this->belongsToRealUser($email, $slug)) {
                $this->components->error("{$email} belongs to a user outside {$name}. Remove it and try again.");

                return self::FAILURE;
            }
        }

        $password = Str::password(16, symbols: false);

        /** @var array<int, array{0: string, 1: string}> $rows */
        $rows = DB::transaction(function () use ($name, $slug, $emails, $password): array {
            $company = Company::query()->firstOrCreate(['slug' => $slug], ['name' => $name]);
            $company->update(['is_active' => true]);

            $rows = [];

            foreach ($emails as $email) {
                $tester = $this->tester($company, $email, $password);
                $this->welcome($company, $tester);

                $rows[] = [$email, (string) $tester->phone];
            }

            return $rows;
        });

        $this->components->info("Tester company ready: {$name} ({$slug})");
        $this->table(['Tester', 'Mobile number (sign-in)'], $rows);
        $this->components->twoColumnDetail('Password (all accounts)', $password);
        $this->components->warn('The password is shown once and changes every time this command runs.');

        return self::SUCCESS;
    }

    private function belongsToRealUser(string $email, string $slug): bool
    {
        return User::query()
            ->where('email', $email)
            ->where(fn ($query) => $query
                ->where('is_admin', true)
                ->orWhereHas('companies', fn ($companies) => $companies->where('slug', '!=', $slug)))
            ->exists();
    }

    private function tester(Company $company, string $email, string $password): User
    {
        $user = User::query()->firstOrNew(['email' => $email]);

        $user->fill([
            'name' => $user->name ?: Str::before($email, '@'),
            'phone' => $user->phone ?: $this->unusedPhone(),
            'password' => $password,
        ])->save();

        $company->users()->syncWithoutDetaching([$user->id => ['is_company_admin' => false]]);

        return $user;
    }

    /**
     * A number outside any real mobile range, so a tester account can never receive an SMS meant for a real person.
     */
    private function unusedPhone(): string
    {
        do {
            $phone = '+27000'.random_int(1000000, 9999999);
        } while (User::query()->where('phone', $phone)->exists());

        return $phone;
    }

    /**
     * Give a new tester one unread notification so the inbox is not empty on first sign-in.
     */
    private function welcome(Company $company, User $tester): void
    {
        $alreadyWelcomed = UserNotification::query()
            ->where('company_id', $company->id)
            ->where('user_id', $tester->id)
            ->exists();

        if ($alreadyWelcomed) {
            return;
        }

        $title = 'Welcome to cloudPusher';
        $body = 'Notifications from your company arrive here. Use the Send tab to message another tester.';

        $pushNotification = PushNotification::query()->firstOrCreate(
            ['company_id' => $company->id, 'title' => $title],
            [
                'target_type' => PushNotification::TARGET_BROADCAST,
                'body' => $body,
                'data' => [],
                'channels' => ['push'],
                'status' => PushNotification::STATUS_SENT,
                'recipients_count' => 0,
            ],
        );

        UserNotification::query()->create([
            'company_id' => $company->id,
            'user_id' => $tester->id,
            'push_notification_id' => $pushNotification->id,
            'title' => $title,
            'body' => $body,
            'data' => [],
            'channel' => 'fcm',
            'delivered_at' => now(),
        ]);
    }
}
