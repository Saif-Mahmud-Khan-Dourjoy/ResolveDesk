<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Creates an administrator account from the terminal.
 *
 *   php artisan users:create-admin
 *
 * Why: there is no public registration page, and the DatabaseSeeder only creates
 * DEMO users (all with the password "password"). On a new production server this
 * command creates the FIRST real administrator; that admin then creates every
 * other user through the Users page.
 *
 * The same validation rules as UserController@store are used, and the password
 * is never printed or logged.
 */
class CreateAdminUser extends Command
{
    /** What you type after "php artisan". */
    protected $signature = 'users:create-admin';

    /** Shown in "php artisan list". */
    protected $description = 'Create an administrator account (for the first login on a new server)';

    public function handle(): int
    {
        // 1. Ask the questions. secret() hides what you type (like a password field).
        $data = [
            'name' => $this->ask('Name'),
            'email' => $this->ask('Email'),
            'password' => $this->secret('Password (min 8 characters)'),
        ];

        // 2. Validate before touching the database ("unique:users,email" runs a SELECT).
        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE; // exit code 1: nothing was saved
        }

        // 3. Create the user. The 'hashed' cast in the User model turns the plain
        //    password into a bcrypt hash automatically, so no Hash::make() here.
        //    SQL: INSERT INTO users (name, email, password, role, is_active, ...) VALUES (...)
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        // 4. Confirm (never print the password).
        $this->info("Administrator {$user->email} was created. You can now log in.");

        return self::SUCCESS; // exit code 0
    }
}
