<?php

namespace Tests\Feature\Auth;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * SRS §4.2, row by row, for both roles.
 */
class PermissionMatrixTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    /**
     * The SRS table: action => [permissions, admin, staff].
     *
     * @return array<string, array{list<Permission>, bool, bool}>
     */
    public static function matrix(): array
    {
        return [
            'create and edit orders, assign, reassign, unassign' => [[Permission::OrdersManage], true, true],
            'mark delivered' => [[Permission::OrdersDeliver], true, true],
            'edit the fee of an order' => [[Permission::OrdersEditFee], true, true],
            'edit the office share of an order' => [[Permission::OrdersEditShare], true, false],
            'cancel an order, and reopen it' => [[Permission::OrdersCancel, Permission::OrdersReopen], true, false],
            'print, PDF, WhatsApp the captain' => [[Permission::InvoicesPrint], true, true],
            'add and edit customers and their addresses' => [[Permission::CustomersManage], true, true],
            'record absences and returns' => [[Permission::AbsencesManage], true, true],
            'add, edit and deactivate captains' => [[Permission::CaptainsManage], true, false],
            'accounting and payments' => [[Permission::AccountingManage], true, false],
            'reports and export' => [[Permission::ReportsView], true, false],
            'settings, users and the activity log' => [[Permission::SettingsManage, Permission::UsersManage, Permission::ActivityLogsView], true, false],
        ];
    }

    /**
     * @param  list<Permission>  $permissions
     */
    #[Test]
    #[DataProvider('matrix')]
    public function each_row_of_the_matrix_holds_for_both_roles(array $permissions, bool $admin, bool $staff): void
    {
        $adminUser = User::factory()->admin()->create();
        $staffUser = User::factory()->create();

        foreach ($permissions as $permission) {
            $this->assertSame($admin, Gate::forUser($adminUser)->allows($permission->value), "admin / {$permission->value}");
            $this->assertSame($staff, Gate::forUser($staffUser)->allows($permission->value), "staff / {$permission->value}");
        }
    }

    #[Test]
    public function the_matrix_covers_every_permission(): void
    {
        $covered = collect(self::matrix())->flatMap(fn (array $row) => $row[0])->unique(fn (Permission $p) => $p->value);

        $this->assertCount(count(Permission::cases()), $covered);
    }

    #[Test]
    public function a_deactivated_user_has_no_permission(): void
    {
        $admin = User::factory()->admin()->inactive()->create();

        foreach (Permission::cases() as $permission) {
            $this->assertFalse(Gate::forUser($admin)->allows($permission->value), $permission->value);
        }

        $this->assertSame([], $admin->permissionNames());
    }

    #[Test]
    public function me_lists_the_permissions_of_each_role(): void
    {
        $this->setUpClerk();

        $staff = User::factory()->linked()->create();
        $admin = User::factory()->admin()->linked()->create();

        $this->actingAsClerkUser($staff)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('permissions', [
                'orders.manage', 'orders.deliver', 'orders.edit_fee',
                'invoices.print', 'customers.manage', 'absences.manage',
            ]);

        $this->actingAsClerkUser($admin)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonCount(count(Permission::cases()), 'permissions');
    }

    #[Test]
    public function staff_is_refused_an_admin_endpoint_on_the_server(): void
    {
        $this->setUpClerk();
        $staff = User::factory()->linked()->create();

        $this->actingAsClerkUser($staff)->getJson('/api/v1/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    }
}
