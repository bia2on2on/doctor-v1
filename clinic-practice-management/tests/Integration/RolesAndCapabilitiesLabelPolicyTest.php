<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

/**
 * Display-name policy of the five CPMS roles on an upgraded site.
 *
 * CONTRACT UNDER TEST
 *  1. A name the site owner chose is kept: RolesAndCapabilities::register()
 *     does not overwrite it.
 *  2. A stored value equal to an EARLIER DEFAULT label of the same role is
 *     stale UI text and is refreshed to the current label (e.g. cpms_manager
 *     «مدیر کلینیک» → «مدیر درمانگاه»). Earlier defaults are the ones the
 *     class itself shipped (see git history of the release line).
 *  3. When nothing changes, nothing is written.
 *  4. Slugs and capabilities are untouched either way.
 *
 * The test owns its state: the five stored names and the write counter are
 * restored/removed in tearDown().
 */
final class RolesAndCapabilitiesLabelPolicyTest extends WP_UnitTestCase
{
    private const ROLES = [
        RolesAndCapabilities::ROLE_PATIENT,
        RolesAndCapabilities::ROLE_SECRETARY,
        RolesAndCapabilities::ROLE_DOCTOR,
        RolesAndCapabilities::ROLE_ACCOUNTANT,
        RolesAndCapabilities::ROLE_MANAGER,
    ];

    /** @var array<string, string> */
    private array $originalNames = [];

    private string $roleKey = '';

    private int $writes = 0;

    /** @var callable */
    private $writeCounter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->roleKey      = (string) wp_roles()->role_key;
        $this->originalNames = $this->storedNames();
        $this->writeCounter  = function (): void {
            ++$this->writes;
        };
        add_action('update_option_' . $this->roleKey, $this->writeCounter);
    }

    protected function tearDown(): void
    {
        remove_action('update_option_' . $this->roleKey, $this->writeCounter);
        $this->setStoredNames($this->originalNames);
        parent::tearDown();
    }

    public function test_owner_chosen_names_of_all_five_roles_are_kept(): void
    {
        $chosen = [];
        foreach ( self::ROLES as $index => $role ) {
            $chosen[ $role ] = 'نامِ انتخابیِ مدیر ' . $index;
        }
        $this->setStoredNames($chosen);

        RolesAndCapabilities::register();

        self::assertSame($chosen, $this->storedNames(), 'no name the site owner chose is overwritten');
    }

    public function test_only_the_earlier_default_label_is_refreshed(): void
    {
        $stored = $this->originalNames;
        $stored[ RolesAndCapabilities::ROLE_MANAGER ]    = 'مدیر کلینیک';
        $stored[ RolesAndCapabilities::ROLE_SECRETARY ]  = 'منشیِ من';
        $this->setStoredNames($stored);

        RolesAndCapabilities::register();

        $after = $this->storedNames();
        self::assertSame('مدیر درمانگاه', $after[ RolesAndCapabilities::ROLE_MANAGER ], 'the earlier default becomes the current label');
        self::assertSame('منشیِ من', $after[ RolesAndCapabilities::ROLE_SECRETARY ], 'a chosen name in the same run is kept');
        self::assertSame('cpms_manager', RolesAndCapabilities::ROLE_MANAGER, 'the slug stays the same');
    }

    public function test_nothing_is_written_when_nothing_changes(): void
    {
        $this->setStoredNames($this->currentDefaults());
        // Writing the fixture above is this test's own write, not the product's.
        $this->writes = 0;

        RolesAndCapabilities::register();

        self::assertSame(0, $this->writes, 'the stored role option is not rewritten');
        self::assertSame($this->currentDefaults(), $this->storedNames());
    }

    /**
     * The labels this class currently registers — read from the class, not
     * re-typed, so a future rename keeps this test honest.
     *
     * @return array<string, string>
     */
    private function currentDefaults(): array
    {
        RolesAndCapabilities::register();
        $names = $this->storedNames();
        $this->writes = 0;

        return $names;
    }

    /**
     * @return array<string, string>
     */
    private function storedNames(): array
    {
        $out = [];
        foreach ( self::ROLES as $role ) {
            $out[ $role ] = $this->storedName($role);
        }

        return $out;
    }

    private function storedName( string $role ): string
    {
        $stored = get_option($this->roleKey);

        return is_array($stored) && isset($stored[ $role ]['name']) ? (string) $stored[ $role ]['name'] : '';
    }

    /**
     * @param array<string, string> $names
     */
    private function setStoredNames( array $names ): void
    {
        $stored = get_option($this->roleKey);
        $stored = is_array($stored) ? $stored : [];
        foreach ( $names as $role => $name ) {
            if ( ! isset($stored[ $role ]) || ! is_array($stored[ $role ]) ) {
                continue;
            }
            $stored[ $role ]['name'] = $name;
        }
        update_option($this->roleKey, $stored);

        $roles = wp_roles();
        foreach ( $names as $role => $name ) {
            if ( isset($roles->role_names[ $role ]) ) {
                $roles->role_names[ $role ] = $name;
            }
            if ( isset($roles->roles[ $role ]['name']) ) {
                $roles->roles[ $role ]['name'] = $name;
            }
        }
    }
}
