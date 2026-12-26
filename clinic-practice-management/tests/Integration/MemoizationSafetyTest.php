<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\RestoreBarrierStore;
use ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * Memoization safety — per-request caches must never serve stale data.
 *
 * The 085 patch added per-request memos to four classes:
 *  - RestoreBarrierStore::$is_set_memo
 *  - SystemClinicResolver::$cached / $cached_failure
 *  - MembershipRepository::$active_for_user_cache
 *  - OrganizationClinicProvisioningService::$org_rows_cache
 *
 * Each memo is cleared at shutdown (PHP_INT_MAX hook in App.php), but the
 * task requires proof that a data change *during the same request* is not
 * served from a stale memo — for both revoke (membership/permission) and
 * add (clinic) scenarios, and across a switch of the current user.
 */
final class MemoizationSafetyTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private int $org = 0;
    private int $actor = 0;
    private int $secondActor = 0;
    private int $clinicOne = 0;
    private int $membershipId = 0;
    private int $memberUser = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static function (): array {
            return App::migrations()->migrate();
        });
        App::resetScope();

        $this->org = (int) (App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_organizations') . ' ORDER BY id LIMIT 1'
        ) ?? 0);

        $this->actor = self::factory()->user->create(['role' => 'administrator']);
        $this->secondActor = self::factory()->user->create(['role' => 'subscriber']);
        $this->memberUser = self::factory()->user->create(['role' => 'subscriber']);

        // Grant the actor organization_manager membership so provisioning is authorized.
        $db = App::db();
        $now = $db->nowUtcSql();
        $db->insert('cpms_organization_memberships', [
            'organization_id' => $this->org,
            'wp_user_id' => $this->actor,
            'role_key' => 'organization_manager',
            'status' => 'active',
            'created_by_wp_user_id' => $this->actor,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        wp_set_current_user($this->actor);

        // Create exactly one clinic (via provisioning) so SystemClinicResolver can resolve.
        $provisioning = App::organization_clinic_provisioning_service();
        $result = $provisioning->provision(
            $this->actor,
            $this->org,
            'Memo Clinic',
            'memo-clinic-' . substr(md5((string) $this->actor), 0, 8),
            'UTC'
        );
        $this->clinicOne = (int) $result['clinic_id'];

        // Activate the clinic so memberships can be created.
        App::db()->update(
            'cpms_clinics',
            ['status' => 'active'],
            ['id' => $this->clinicOne]
        );

        // Create a membership for the member user.
        $membershipRepo = new MembershipRepository(App::db());
        $inserted = $membershipRepo->insert([
            'clinic_id'   => $this->clinicOne,
            'wp_user_id'  => $this->memberUser,
            'role_key'    => 'doctor',
            'status'      => 'active',
            'created_at'  => App::db()->nowUtcSql(),
        ]);
        self::assertTrue($inserted, 'membership insert should succeed');
        $this->membershipId = (int) (App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_clinic_memberships') .
            ' WHERE wp_user_id = %d ORDER BY id LIMIT 1',
            [$this->memberUser]
        ) ?? 0);
    }

    protected function tearDown(): void
    {
        // Clear all memos so they don't leak into other tests.
        RestoreBarrierStore::flush_memo();
        SystemClinicResolver::flush();
        MembershipRepository::flush_active_cache();
        OrganizationClinicProvisioningService::flush_org_cache();
        delete_option(RestoreBarrierStore::OPTION);
        parent::tearDown();
    }

    public function test_direct_write_to_clinic_name_invalidates_joined_membership_rows(): void {
        global $wpdb;
        $repo = new MembershipRepository( App::db() );
        $before = $repo->active_for_user( $this->memberUser );
        self::assertNotEmpty( $before );
        self::assertSame( 1, $wpdb->update( App::db()->table( 'cpms_clinics' ), [ 'name' => 'Fixture renamed' ], [ 'id' => $this->clinicOne ] ) );
        $after = $repo->active_for_user( $this->memberUser );
        self::assertSame( 'Fixture renamed', $after[0]['clinic_name'] );
    }

    /**
     * Revoking a membership (setting status to inactive) must NOT be served
     * from the active_for_user_cache within the same request.
     */
    public function test_revoked_membership_not_served_from_stale_cache(): void
    {
        $membershipRepo = new MembershipRepository(App::db());

        // 1. Prime the cache: user has an active membership.
        $activeBefore = $membershipRepo->active_for_user($this->memberUser);
        self::assertNotEmpty($activeBefore, 'member should have active membership before revocation');

        // 2. Revoke the membership within the same request.
        $revoked = $membershipRepo->update(
            ['status' => 'inactive'],
            ['id' => $this->membershipId]
        );
        self::assertSame(1, $revoked, 'revocation should update exactly one row');

        // 3. The cache must NOT return the stale active result.
        $activeAfter = $membershipRepo->active_for_user($this->memberUser);
        self::assertEmpty($activeAfter, 'revoked membership must NOT be served from stale cache');
    }

    /**
     * Revoking a permission (removing a capability) must flush the
     * active_for_user_cache so the next read re-queries the DB.
     */
    public function test_revoked_permission_not_served_from_stale_cache(): void
    {
        $membershipRepo = new MembershipRepository(App::db());

        // 1. Prime the cache.
        $activeBefore = $membershipRepo->active_for_user($this->memberUser);
        self::assertNotEmpty($activeBefore, 'member should have active membership before permission revoke');

        // 2. Remove a capability within the same request — this must flush the cache.
        $membershipRepo->remove_capability($this->membershipId, 'cpms_doctor_panel');

        // 3. Verify the cache was flushed: the static property must be null.
        $reflection = new \ReflectionProperty(MembershipRepository::class, 'active_for_user_cache');
        $reflection->setAccessible(true);
        self::assertNull($reflection->getValue(), 'remove_capability must flush the active_for_user_cache');

        // 4. Re-prime and verify the next call re-queries the DB.
        $activeAfter = $membershipRepo->active_for_user($this->memberUser);
        self::assertNotEmpty($activeAfter, 'membership is still active after capability removal');
    }

    /**
     * Adding a clinic within the same request must NOT be served
     * from the SystemClinicResolver cache (which would still return the
     * cached scope or cached failure).
     */
    public function test_added_clinic_not_served_from_stale_system_resolver_cache(): void
    {
        // The migration creates one clinic; setUp adds another via provision().
        // If count is already > 1, the resolver is in failure mode — prime
        // the failure cache, then add a clinic and verify the count changed.
        SystemClinicResolver::flush();
        $countBefore = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinics')
        );

        if ($countBefore === 1) {
            // Prime the success cache.
            $scope = SystemClinicResolver::resolve(App::db());
            self::assertSame($this->clinicOne, (int) $scope->clinicId, 'should resolve to the single clinic');
        } else {
            // Prime the failure cache.
            $threw = false;
            try {
                SystemClinicResolver::resolve(App::db());
            } catch (ScopeRequiredException) {
                $threw = true;
            }
            self::assertTrue($threw, 'multiple clinics should raise ScopeRequiredException');
        }

        // 2. Add another clinic within the same request.
        $provisioning = App::organization_clinic_provisioning_service();
        $result = $provisioning->provision(
            $this->actor,
            $this->org,
            'Memo Clinic Two',
            'memo-clinic-two-' . substr(md5((string) $this->actor . '2'), 0, 8),
            'UTC'
        );
        $secondClinic = (int) $result['clinic_id'];
        self::assertNotSame($this->clinicOne, $secondClinic, 'second clinic should have a different id');

        // 3. SystemClinicResolver must NOT serve the stale cache.
        //    If count was 1 before, it must now throw (count = 2).
        //    If count was already > 1, the failure message must reflect
        //    the new count (proving the cache was flushed and re-queried).
        if ($countBefore === 1) {
            $threw = false;
            try {
                SystemClinicResolver::resolve(App::db());
            } catch (ScopeRequiredException) {
                $threw = true;
            }
            self::assertTrue($threw, 'adding a clinic must NOT be served from stale SystemClinicResolver cache');
        } else {
            // The failure cache must have been flushed — re-resolve and check
            // the count in the exception matches the new total.
            $newCount = $countBefore + 1;
            $message = '';
            try {
                SystemClinicResolver::resolve(App::db());
            } catch (ScopeRequiredException $e) {
                $message = (string) $e->getMessage();
            }
            self::assertStringContainsString((string) $newCount, $message,
                'added clinic must NOT be served from stale SystemClinicResolver cache');
        }
    }

    /**
     * The memo caches must be keyed per-user — switching the current user
     * must not serve another user's cached data.
     */
    public function test_switch_current_user_does_not_serve_stale_cache(): void
    {
        $membershipRepo = new MembershipRepository(App::db());

        // 1. Prime the cache for the first actor.
        $firstActive = $membershipRepo->active_for_user($this->memberUser);
        self::assertNotEmpty($firstActive, 'first user should have active membership');

        // 2. Switch to a different user who has no membership.
        wp_set_current_user($this->secondActor);

        // 3. The second user's cache entry must be separate — not the first user's data.
        $secondActive = $membershipRepo->active_for_user($this->secondActor);
        self::assertEmpty($secondActive, "second user must not receive first user's cached membership");

        // 4. Switch back — first user's cache is still valid.
        wp_set_current_user($this->memberUser);
        $backActive = $membershipRepo->active_for_user($this->memberUser);
        self::assertNotEmpty($backActive, "switching back must still return the first user's membership");
    }

    /**
     * The RestoreBarrierStore is_set memo must not serve stale data when
     * the barrier option is added/removed via add_option/delete_option
     * (the WordPress option API) within the same request.
     */
    public function test_restore_barrier_option_change_not_served_from_stale_memo(): void
    {
        $store = new RestoreBarrierStore();

        // 1. No barrier → not set.
        self::assertFalse($store->is_set(), 'barrier should not be set initially');

        // 2. Add the barrier via the WordPress option API (not through the store's set()).
        self::assertTrue(add_option(RestoreBarrierStore::OPTION, 'undecodable', '', false));

        // 3. The memo must NOT serve the stale "not set" result.
        self::assertTrue($store->is_set(), 'added barrier must NOT be served from stale is_set memo');

        // 4. Remove the barrier via the WordPress option API.
        delete_option(RestoreBarrierStore::OPTION);

        // 5. The memo must NOT serve the stale "set" result.
        self::assertFalse($store->is_set(), 'removed barrier must NOT be served from stale is_set memo');
    }
}
