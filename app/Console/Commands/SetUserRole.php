<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class SetUserRole extends Command
{
    protected $signature = 'inventory:set-role {usr_nom : User name} {role : employee|admin}';
    protected $description = 'Give a user the employee or admin role (admins: back-office, corrections, user management)';

    public function handle(): int
    {
        $role = $this->argument('role');
        if (!in_array($role, User::ROLES, true)) {
            $this->error('Role must be one of: ' . implode(', ', User::ROLES));
            return self::INVALID;
        }
        $users = User::where('usr_nom', $this->argument('usr_nom'))->get();
        if ($users->count() !== 1) {
            $this->error($users->isEmpty() ? 'No user with this name.' : 'Several users share this name; fix the names first.');
            return self::FAILURE;
        }
        $user = $users->first();
        $user->usr_role = $role;
        $user->save();
        if ($role !== User::ROLE_ADMIN) {
            // Losing admin rights takes effect immediately.
            $user->tokens()->delete();
        }
        $this->info("{$user->usr_nom} (#{$user->usr_no}) is now {$role}.");
        return self::SUCCESS;
    }
}
