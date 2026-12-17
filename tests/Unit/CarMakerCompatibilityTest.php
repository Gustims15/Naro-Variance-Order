<?php

namespace Tests\Unit;

use App\Enums\ActivityEvent;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Support\Audit\AuditService;
use App\Support\Exports\ExportDataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class CarMakerCompatibilityTest extends TestCase
{
    public function test_old_activity_codes_and_old_json_are_still_readable(): void
    {
        $event = ActivityEvent::from('customers.edit');
        self::assertSame(ActivityEvent::CarMakerEdited, $event);
        self::assertSame('Master CarMaker', ActivityEvent::modules()[$event->module()]);
        $audit = new AuditService;
        $before = $audit->activityValues($event, ['CustomerName' => 'A']);
        $after = $audit->activityValues($event, ['CarMakerName' => 'B']);
        self::assertSame(['CarMakerName' => 'A'], $before);
        self::assertSame([['label' => 'Nama CarMaker', 'before' => 'A', 'after' => 'B']],
            $audit->activityChanges($before, $after));
    }

    public function test_permission_codes_and_existing_role_rules_are_unchanged(): void
    {
        self::assertSame('manage-customers', Permission::ManageCarMakers->value);
        self::assertSame('delete-customers', Permission::DeleteCarMakers->value);
        foreach ([Permission::ManageCarMakers, Permission::DeleteCarMakers] as $permission) {
            self::assertTrue($permission->allows(UserRole::SuperAdmin));
            self::assertTrue($permission->allows(UserRole::Staff));
            self::assertFalse($permission->allows(UserRole::Admin));
        }
    }

    public function test_export_sql_uses_renamed_physical_column(): void
    {
        $sql = (new ReflectionMethod(ExportDataProvider::class, 'sql'))->invoke(new ExportDataProvider);
        self::assertStringContainsString('v.CarMakerId = ?', $sql);
        self::assertStringNotContainsString('v.CustomerId', $sql);
    }
}
