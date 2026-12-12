<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class CreateAdminCommand extends Command
{
    protected $signature = 'app:create-admin';

    protected $description = 'Create the single administrator account for the application';

    public function handle(): int
    {
        if (User::query()->where('role', UserRole::Admin)->exists()) {
            $this->error('An administrator account already exists.');

            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Name'));
        $phone = PhoneNumber::normalize((string) $this->ask('Phone'));
        $password = (string) $this->secret('Password');
        $passwordConfirmation = (string) $this->secret('Confirm password');

        $validator = Validator::make([
            'name' => $name,
            'phone' => $phone,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'regex:/^09\d{9}$/', Rule::unique('users', 'phone')],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'phone.regex' => 'The phone number must be a valid Iranian mobile number in 09xxxxxxxxx format.',
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($name, $phone, $password): void {
                if (User::query()->where('role', UserRole::Admin)->lockForUpdate()->exists()) {
                    throw new RuntimeException('An administrator account already exists.');
                }

                $user = new User;
                $user->name = $name;
                $user->phone = $phone;
                $user->password = $password;
                $user->role = UserRole::Admin;
                $user->is_active = true;
                $user->save();
            });
        } catch (QueryException|RuntimeException $exception) {
            Log::warning('Administrator creation failed.', [
                'exception' => $exception::class,
            ]);

            $this->error('Unable to create the administrator account. An administrator may already exist or the phone number is in use.');

            return self::FAILURE;
        } catch (Throwable $exception) {
            Log::error('Administrator creation failed unexpectedly.', [
                'exception' => $exception::class,
            ]);

            $this->error('Unable to create the administrator account.');

            return self::FAILURE;
        }

        $this->info("Administrator account created for {$name} ({$phone}).");

        return self::SUCCESS;
    }
}
