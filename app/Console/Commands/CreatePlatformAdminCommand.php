<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Safely creates or updates a Platform Super Admin without running demo seeders.
 * Reads the password from config('app.admin_seed_password') (ADMIN_SEED_PASSWORD)
 * or prompts interactively with hidden input. Never prints or logs the password.
 */
class CreatePlatformAdminCommand extends Command
{
    protected $signature = 'platform:create-admin
        {--email=platform@skaleup.test : Platform admin login email}
        {--name=Scalenow Platform Admin : Display name}';

    protected $description = 'Safely create or update a Platform Super Admin account (reads ADMIN_SEED_PASSWORD or prompts securely)';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->option('email')));
        $name = trim((string) $this->option('name')) ?: 'Scalenow Platform Admin';

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Invalid email address.');

            return self::FAILURE;
        }

        $password = (string) (config('app.admin_seed_password') ?? '');
        if ($password === '') {
            if (! $this->input->isInteractive() || (bool) $this->option('no-interaction')) {
                $this->error('ADMIN_SEED_PASSWORD environment variable is required in non-interactive mode.');

                return self::FAILURE;
            }
            $password = (string) $this->secret('Enter platform admin password (minimum 8 characters)');
            $confirm = (string) $this->secret('Confirm platform admin password');
            if ($password !== $confirm) {
                $this->error('Passwords do not match.');

                return self::FAILURE;
            }
        }

        if (mb_strlen($password) < 8) {
            $this->error('Password must be at least 8 characters long.');

            return self::FAILURE;
        }

        $existing = User::where('email', $email)->first();
        if ($existing && ! $existing->is_platform_admin && $existing->business_id !== null) {
            $this->error("Email {$email} belongs to a seller shop account and cannot be promoted here.");

            return self::FAILURE;
        }

        $user = $existing ?? new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'business_id' => null,
            'role' => 'admin',
            'is_platform_admin' => true,
            'is_owner' => false,
            'staff_active' => true,
            'email_verified_at' => $user->email_verified_at ?? now(),
            'password' => Hash::make($password),
        ]);
        $user->save();

        $action = $existing ? 'updated' : 'created';
        $this->info("Platform admin {$action}: {$user->email} (id={$user->id}).");
        $this->line('Recommendation: change the password from Profile & Password after first login.');

        return self::SUCCESS;
    }
}
