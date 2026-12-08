<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Bootstrap\App;
use ReflectionClass;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * RESTORE-STEP4-1 W8: the restore drop filter selects physical names with the WordPress prefix.
 *
 * Dump names come from SHOW TABLES (BackupSqlDumper::tables), so a CPMS table is `<prefix>cpms_*`.
 * The restore closure in BackupService::restoreApply() calls BackupService::tables_to_drop(); this
 * focused test reaches the filter through reflection, while RestoreApplyOrchestratorTest covers apply.
 * Names that reach the drop line: physical names that start with `<prefix>cpms_`.
 * Names that do not reach it: other WordPress tables (`<prefix>options`) and bare `cpms_*` names.
 */
final class RestorePhysicalPrefixFilterTest extends WP_UnitTestCase {

    /**
     * Reached guard: BackupService::tables_to_drop() keeps only names that start with the stem.
     * Fails without: the old bare `cpms_` check would select no physical table (wp_cpms_* does not start with cpms_).
     */
    public function test_physical_cpms_tables_reach_the_drop_line_and_other_tables_do_not(): void {
        $method = new ReflectionMethod(BackupService::class, 'tables_to_drop');
        $method->setAccessible(true);
        $service = ( new ReflectionClass(BackupService::class) )->newInstanceWithoutConstructor();

        $tables = [
            [ 'name' => 'wp_cpms_patients' ],
            [ 'name' => 'wp_cpms_visits' ],
            [ 'name' => 'wp_options' ],
            [ 'name' => 'cpms_bare_legacy' ],
        ];

        $selected = $method->invoke($service, $tables, 'wp_cpms_');

        self::assertSame(
            [ 'wp_cpms_patients', 'wp_cpms_visits' ],
            $selected,
            'physical wp_cpms_* names reach the drop line; wp_options and a bare cpms_ name do not'
        );
        self::assertNotSame(
            [],
            $method->invoke($service, [ [ 'name' => 'wp_cpms_patients' ] ], 'wp_cpms_'),
            'positive control: a physical CPMS table is selected'
        );
    }

    /**
     * Reached guard: the stem used by restoreApply() is the live dbPrefix() plus `cpms_`.
     * Fails without: a stem that ignores the prefix would select none of the dumped physical names.
     */
    public function test_live_prefix_stem_selects_the_dumped_physical_names(): void {
        $db      = App::db();
        $stem    = $db->dbPrefix() . 'cpms_';
        $method  = new ReflectionMethod(BackupService::class, 'tables_to_drop');
        $method->setAccessible(true);
        $service = ( new ReflectionClass(BackupService::class) )->newInstanceWithoutConstructor();

        $physical = $db->table('cpms_clinics');
        self::assertSame( $stem . 'clinics', $physical, 'fixture: physical names carry the live prefix' );
        self::assertSame(
            [ $physical ],
            $method->invoke($service, [ [ 'name' => $physical ], [ 'name' => $db->dbPrefix() . 'options' ] ], $stem)
        );
    }
}
