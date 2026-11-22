<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * SEC-29: admin write actions (store/update/...) were not covered by the
 * per-action staff permissions declared in controller constructors.
 */
class StaffWritePermissionTest extends TestCase
{
    use DatabaseTransactions;

    private function staffWith(array $permissions): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $role = Role::create(['name' => 'Test role ' . Str::random(8), 'guard_name' => 'web']);
        $role->givePermissionTo($permissions);

        $staff = $this->makeUser('staff');
        $staff->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $staff->fresh();
    }

    public function test_view_only_staff_cannot_create_staff_accounts(): void
    {
        $staff = $this->staffWith(['view_all_staffs']);

        $this->actingAs($staff)->post('/admin/staffs', [
            'name' => 'Escalated', 'email' => 'escalated@example.test', 'password' => 'Password123!', 'role_id' => 1,
        ])->assertForbidden();

        $this->assertFalse(User::where('email', 'escalated@example.test')->exists());
    }

    public function test_view_only_staff_cannot_update_staff_accounts(): void
    {
        $staff = $this->staffWith(['view_all_staffs']);
        $target = $this->makeUser('staff');

        $this->actingAs($staff)->put('/admin/staffs/' . $target->id, ['name' => 'Renamed'])->assertForbidden();
        $this->assertNotSame('Renamed', $target->fresh()->name);
    }

    public function test_staff_with_create_permission_can_reach_store(): void
    {
        $staff = $this->staffWith(['view_all_staffs', 'add_staff']);

        $response = $this->actingAs($staff)->post('/admin/staffs', []);

        $this->assertNotSame(403, $response->getStatusCode());
    }

    public function test_view_permission_still_allows_listing(): void
    {
        $this->actingAs($this->staffWith(['view_all_staffs']))->get('/admin/staffs')->assertOk();
    }

    public function test_admin_is_not_affected(): void
    {
        $admin = $this->makeUser('admin');
        $admin->assignRole('Super Admin');

        $this->assertNotSame(403, $this->actingAs($admin)->post('/admin/staffs', [])->getStatusCode());
    }
}
