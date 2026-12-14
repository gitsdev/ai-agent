<?php

namespace Database\Seeders;

use App\Enums\Role as RoleEnum;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    /** Permission => roles that receive it. */
    private const MATRIX = [
        'users.manage' => [RoleEnum::Admin],
        'settings.manage' => [RoleEnum::Admin],
        'sources.manage' => [RoleEnum::Admin],
        'sources.approve' => [RoleEnum::Admin],
        'ai.budget.manage' => [RoleEnum::Admin],
        'ai.usage.view' => [RoleEnum::Admin, RoleEnum::Manager],
        'audit.view' => [RoleEnum::Admin],
        'lead_lists.manage' => [RoleEnum::Admin, RoleEnum::Manager, RoleEnum::Researcher],
        'discovery.run' => [RoleEnum::Admin, RoleEnum::Manager, RoleEnum::Researcher],
        'leads.review' => [RoleEnum::Admin, RoleEnum::Manager, RoleEnum::Researcher],
        'leads.export' => [RoleEnum::Admin, RoleEnum::Manager],
        'campaigns.manage' => [RoleEnum::Admin, RoleEnum::Manager, RoleEnum::Researcher],
        'campaigns.approve' => [RoleEnum::Admin, RoleEnum::Manager],
        'compliance.manage' => [RoleEnum::Admin],
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (RoleEnum::cases() as $role) {
            Role::findOrCreate($role->value, 'web');
        }

        foreach (self::MATRIX as $permission => $roles) {
            $perm = Permission::findOrCreate($permission, 'web');
            foreach ($roles as $role) {
                Role::findByName($role->value, 'web')->givePermissionTo($perm);
            }
        }
    }
}
