<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * The first role (full access) and the system's manager, to sign in the first time.
     * Change the password from the users page after the first sign-in.
     */
    public function run(): void
    {
        $role = Role::firstOrCreate(['name' => 'مدير النظام'], ['type' => 'full', 'permissions' => null]);

        // The default account (found whatever the case, so an older admin@kaidnews.com takes this spelling)
        $admin = User::findByEmail('admin@kaidNews.com');
        if ($admin) {
            $admin->email = 'admin@kaidNews.com';
            $admin->save();
        } else {
            $admin = new User([
                'email' => 'admin@kaidNews.com',
                'first_name' => 'مدير',
                'last_name' => 'النظام',
                'position' => 'مدير النظام',
                'role_id' => $role->id,
                'status' => 'active',
            ]);
            $admin->setPasswordWithCopy('admin123');
            $admin->save();
        }
    }
}
