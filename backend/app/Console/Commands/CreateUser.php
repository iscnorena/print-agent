<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\Business;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('user:create
    {name : Display name, e.g. "Mostrador"}
    {email : Used to log in}
    {--business= : Subdomain of the business the operator works for (optional when there is only one)}
    {--superadmin : Platform owner: manages every business instead of working one}')]
#[Description('Create an operator who can log in to the web panel, or reset an existing one\'s password')]
class CreateUser extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $email = strtolower($this->argument('email'));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("Not a valid email: {$email}");

            return self::FAILURE;
        }

        $user = User::firstWhere('email', $email);

        // Resetting a password keeps the account's role and business unless the
        // command explicitly asks to change them.
        $changesAccess = $user === null || $this->option('superadmin') || $this->option('business') !== null;

        $business = null;
        if ($changesAccess && ! $this->option('superadmin')) {
            $business = Business::forCommand($this->option('business'));
            if ($business === null) {
                $this->error('Business not found. Pass --business=<subdomain> or --superadmin.');

                return self::FAILURE;
            }
        }

        if ($user !== null && ! $this->confirm("User {$email} already exists. Change its password?")) {
            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (min. 8 characters)');
        if (strlen($password) < 8) {
            $this->error('The password must have at least 8 characters.');

            return self::FAILURE;
        }
        if ($password !== $this->secret('Repeat the password')) {
            $this->error('The passwords do not match.');

            return self::FAILURE;
        }

        $user ??= new User(['email' => $email]);
        $user->name = $this->argument('name');
        $user->password = $password;
        if ($changesAccess) {
            $user->role = $business === null ? UserRole::Superadmin : UserRole::Operator;
            $user->business()->associate($business);
        }
        $user->save();

        $loginUrl = $user->business?->url('/login') ?? rtrim(config('app.url'), '/').'/login';
        $this->info("User {$email} saved. Log in at {$loginUrl}");

        return self::SUCCESS;
    }
}
