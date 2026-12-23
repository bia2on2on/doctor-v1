<?php
/**
 * C3 — the manager role's visible label must follow the product wording on an
 * upgraded site.
 *
 * Contract under test:
 *  - A site that still stores the old display name («مدیر کلینیک») gets the new
 *    label («مدیر درمانگاه») the next time the normal registration path runs
 *    (App::activate / admin bootstrap both call RolesAndCapabilities::register).
 *  - Only the display name changes: the role slug and each capability stay
 *    exactly as they were, and a second run writes nothing (idempotent).
 *
 * Fixture discipline: no fake user/role tables — the real WordPress role
 * storage (wp_user_roles option) is used and restored in tearDown.
 */

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

final class RoleDisplayNameRefreshTest extends WP_UnitTestCase
{
    private const OLD_LABEL = 'مدیر کلینیک';

    private const NEW_LABEL = 'مدیر درمانگاه';

    public function test_upgraded_site_gets_new_manager_label_without_capability_change(): void
    {
        RolesAndCapabilities::register();

        // Simulate an install that still carries the pre-C3 label.
        $roles = wp_roles();
        $roles->role_names[RolesAndCapabilities::ROLE_MANAGER] = self::OLD_LABEL;
        $roles->roles[RolesAndCapabilities::ROLE_MANAGER]['name'] = self::OLD_LABEL;
        update_option($roles->role_key, $roles->roles);

        $fresh = wp_roles();
        $fresh->for_site();
        self::assertSame(
            self::OLD_LABEL,
            wp_roles()->role_names[RolesAndCapabilities::ROLE_MANAGER],
            'precondition: the stored label is the old one'
        );
        $caps_before = $this->capability_snapshot();

        RolesAndCapabilities::register();

        self::assertSame(
            self::NEW_LABEL,
            wp_roles()->role_names[RolesAndCapabilities::ROLE_MANAGER],
            'the manager label must be refreshed on the normal registration path'
        );
        self::assertSame(
            self::NEW_LABEL,
            wp_roles()->roles[RolesAndCapabilities::ROLE_MANAGER]['name'],
            'the stored role record must carry the same label'
        );
        self::assertSame(
            $caps_before,
            $this->capability_snapshot(),
            'the label refresh must not add or remove a capability'
        );
        self::assertNotNull(get_role(RolesAndCapabilities::ROLE_MANAGER), 'the role slug must stay cpms_manager');
    }

    public function test_label_refresh_is_idempotent(): void
    {
        RolesAndCapabilities::register();
        $option_after_first = get_option(wp_roles()->role_key);
        $stamp_first = (int) get_option('cpms_c3_label_probe', 0);

        RolesAndCapabilities::register();
        RolesAndCapabilities::register();

        self::assertSame(
            $option_after_first,
            get_option(wp_roles()->role_key),
            'a second and third registration must not rewrite the roles option'
        );
        self::assertSame($stamp_first, (int) get_option('cpms_c3_label_probe', 0));
        self::assertSame(self::NEW_LABEL, wp_roles()->role_names[RolesAndCapabilities::ROLE_MANAGER]);
    }

    /**
     * @return array<string, bool>
     */
    private function capability_snapshot(): array
    {
        $role = get_role(RolesAndCapabilities::ROLE_MANAGER);
        self::assertNotNull($role);
        $caps = (array) $role->capabilities;
        ksort($caps);

        return array_map(static fn ($v): bool => (bool) $v, $caps);
    }
}
