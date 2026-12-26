<?php

declare(strict_types=1);

namespace ClinicCore\Application\Onboarding;

use ClinicCore\Application\Clinic\ClinicLifecyclePolicy;
use ClinicCore\Application\Patients\PatientAccountPolicy;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use InvalidArgumentException;
use RuntimeException;

/** Organization-scoped Clinic creation; this authority never grants Clinic/PHI access. */
final class OrganizationClinicProvisioningService {

    public const CAPABILITY = 'cpms_org_clinic_create';

    /**
     * Organization-scoped capability: Clinic profile updates (name/address/phone).
     *
     * Least privilege: separate from Clinic creation and from lifecycle transitions,
     * and each is evaluated with its own DENY > GRANT > Organization Manager preset
     * precedence in authorized() — a DENY on one never leaks into the others.
     */
    public const CAPABILITY_PROFILE_UPDATE = 'cpms_org_clinic_update';

    /**
     * Organization-scoped capability: Clinic lifecycle transitions
     * (suspend / reactivate). Suspension never grants broader access: it only stops
     * genuinely new demand at the booking/enrollment/slot-generation boundaries.
     */
    public const CAPABILITY_LIFECYCLE  = 'cpms_org_clinic_lifecycle';
    public const MEMBERSHIP_CAPABILITY = 'cpms_org_membership_manage';
    public const AUDIT_ACTION          = 'ORGANIZATION_CLINIC_PROVISIONED';

    /**
     * Durable lifecycle evidence, written ONLY by set_clinic_status() — the single
     * writer of cpms_clinics.status — inside the same transaction as the status change,
     * with AuditLogger failing closed when a row is not persisted. A Clinic therefore
     * cannot become 'active' without AUDIT_CLINIC_REACTIVATED, and cannot go
     * 'active' -> 'suspended' without AUDIT_CLINIC_DEACTIVATED (an identical desired
     * status is a no-op that writes nothing). Together with the provisioning record
     * (AUDIT_ACTION, whose meta asserts held=true ONLY for provision_held) this is the
     * trustworthy, non-user-controlled evidence behind the two meanings of
     * status='suspended'. ClinicLifecycleState decides it from the Clinic's most recent
     * lifecycle record and fails CLOSED: a suspended Clinic counts as held pending its
     * first activation only when that record positively asserts the held state. The
     * absence of records is never authorization - it is unverified evidence and refuses
     * new participation until an explicit, authorized, audited transition resolves it.
     */
    public const AUDIT_CLINIC_REACTIVATED = 'CLINIC_REACTIVATED';
    public const AUDIT_CLINIC_DEACTIVATED = 'CLINIC_DEACTIVATED';

    /**
     * Organization-scoped capability: explicitly designate a Clinic manager (the
     * built-in cpms_manager Clinic membership) for a Clinic of this Organization.
     *
     * Least privilege: separate from create/update/lifecycle and resolved with its
     * own DENY > GRANT > Organization Manager preset precedence. It is the only way
     * Organization authority touches a Clinic membership, it is never implicit, and
     * it never re-activates or re-roles an existing (historical) membership.
     */
    public const CAPABILITY_CLINIC_MANAGER = 'cpms_org_clinic_manager_assign';

    public const MANAGER_AUDIT_ACTION = 'ORGANIZATION_CLINIC_MANAGER_DESIGNATED';

    /**
     * ADR-0032 (owner requirement approved by the technical manager, 2026-12-24) —
     * the single setup wizard's building-setup run by the WordPress administrator.
     *
     * The authority is explicit and narrow, and it is NOT the Organization
     * authority used by the «راه‌اندازی مرکز چنددرمانگاهی» screen: it is granted per
     * operation, it is bounded to the ONE Organization that owns the Clinic whose
     * wizard is open, it requires the actor to be the current user holding
     * manage_options AND the CPMS configuration capability AND an ACTIVE Clinic
     * membership with that capability in that Clinic, and each use is audited with
     * the authority named. It grants no Clinic, patient or financial access of its
     * own, and a caller without it is refused exactly as before.
     */
    public const BUILDING_RUN_AUDIT_ACTION = 'ORGANIZATION_BUILDING_SETUP_RUN';

    /** Audit meta value naming the approved authority of a building-setup run. */
    public const BUILDING_RUN_AUTHORITY = 'owner_approved_wordpress_administrator_building_setup';

    public const CLINIC_MANAGER_ROLE_KEY = 'cpms_manager';

    /**
     * Three-stage license (design §7.3 staff/settings row, final 2026-11-17):
     * Stage 3 is view-only; only offline license activation/renewal remains writable.
     * Uniform with the other settings/staff surfaces; callers already translate
     * \RuntimeException denials into their safe error shape.
     */
    private function assert_settings_writable(): void {
        $decision = \ClinicCore\Bootstrap\App::licenseGate()->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE );
        if ( ! $decision->allowed ) {
            \ClinicCore\Bootstrap\App::op()->warning( 'license.blocked', [ 'operation' => \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE, 'reason' => $decision->reason ] );
            throw new \RuntimeException( 'organization provisioning denied' );
        }
    }

    public function __construct(
        private readonly CpmsDb $db,
        private readonly AuditLogger $audit
    ) {
    }

    /** @return list<array{id:int,name:string}> */
    /**
     * Organizations reachable by the Clinic management screen: the UNION of the three
     * independent Clinic capabilities. Each capability is resolved with its own
     * DENY > GRANT > Organization-Manager preset, so an explicit DENY on one (for example
     * create) never erases a GRANT on another (update / lifecycle). This widens READ
     * reachability of the management screen only - every write re-authorizes itself per
     * operation - and it grants no WordPress Administrator implicit Clinic authority.
     *
     * @return list<array<string, mixed>>
     */
    public function management_organizations( int $actor_id ): array {
        $seen = [];
        $out  = [];
        foreach ( [ self::CAPABILITY, self::CAPABILITY_PROFILE_UPDATE, self::CAPABILITY_LIFECYCLE ] as $permission ) {
            foreach ( $this->organizations_for_manager( $actor_id, $permission ) as $organization ) {
                $organization_id = (int) ( $organization['id'] ?? 0 );
                if ( $organization_id <= 0 || isset( $seen[ $organization_id ] ) ) {
                    continue;
                }
                $seen[ $organization_id ] = true;
                $out[]                    = $organization;
            }
        }

        return $out;
    }

    /**
     * Read-only UI probe: is this actor authorized for ONE specific Clinic capability in
     * this Organization? DENY > GRANT > preset stays the resolver's, per capability, so a
     * DENY is never masked by another capability's GRANT. Used only to hide controls the
     * actor may not use; it never widens a write path (each write re-authorizes itself)
     * and confers no WordPress Administrator shortcut.
     */
    public function can( int $actor_id, int $organization_id, string $permission, ?int $run_clinic_id = null ): bool {
        if ( $actor_id <= 0 || $organization_id <= 0 || '' === $permission ) {
            return false;
        }

        return $this->authorized_for_run( $actor_id, $organization_id, false, $permission, $run_clinic_id );
    }

    /**
     * Per-request memo of the organization rows fetched for an actor.
     *
     * The SQL fetch is identical for every permission: the permission only
     * affects which rows pass the per-row authorization check. Within one
     * request the rows for a given actor do not change, so the fetch is
     * cached by actor id and the authorization check runs on every call.
     * Cleared at request end by flush_org_cache().
     *
     * @var array<int, list<array<string, mixed>>>|null
     */
    private static ?array $org_rows_cache = null;

    /**
     * Drop the per-request organization rows memo.
     *
     * Static state survives the request in a long-lived PHP process, so the
     * memo must be cleared at request end.
     */
    public static function flush_org_cache(): void {
        self::$org_rows_cache = null;
    }

    public function organizations_for_manager( int $actor_id, string $permission = self::CAPABILITY ): array {

        if ( $actor_id <= 0 ) {
            return [];
        }

        if ( null === self::$org_rows_cache ) {
            self::$org_rows_cache = [];
        }
        if ( array_key_exists( $actor_id, self::$org_rows_cache ) ) {
            $rows = self::$org_rows_cache[ $actor_id ];
        } else {
            $rows                              = $this->db->fetchAll(
                'SELECT o.id, o.name FROM ' . $this->db->table( 'cpms_organizations' ) . ' o'
                . ' JOIN ' . $this->db->table( 'cpms_organization_memberships' ) . ' m ON m.organization_id = o.id'
                . ' WHERE m.wp_user_id = %d AND m.status = %s AND m.role_key = %s AND o.status = %s'
                . ' ORDER BY o.name, o.id',
                [$actor_id, 'active', 'organization_manager', 'active']
            );
            self::$org_rows_cache[ $actor_id ] = is_array( $rows ) ? $rows : [];
        }

        $out = [];
        foreach ( $rows as $row ) {
            $organization_id = (int) $row['id'];
            if ( $this->authorized( $actor_id, $organization_id, false, $permission ) ) {
                $out[] = [
                    'id'   => $organization_id,
                    'name' => (string) $row['name'],
                ];
            }
        }

        return $out;
    }

    /** @return list<array{id:int,name:string,slug:string}> */
    public function clinics_for_manager( int $actor_id ): array {

        if ( $actor_id <= 0 ) {
            return [];
        }

        $members = $this->db->fetchAll(
            'SELECT organization_id FROM ' . $this->db->table( 'cpms_organization_memberships' )
            . ' WHERE wp_user_id = %d AND status = %s AND role_key = %s ORDER BY organization_id',
            [$actor_id, 'active', 'organization_manager']
        );
        $out     = [];

        foreach ( $members as $member ) {
            $organization_id = (int) $member['organization_id'];
            if ( ! $this->authorized( $actor_id, $organization_id, false ) ) {
                continue;
            }

            $clinics = $this->db->fetchAll(
                'SELECT id, name, slug FROM ' . $this->db->table( 'cpms_clinics' )
                . ' WHERE organization_id = %d ORDER BY name, id',
                [$organization_id]
            );
            foreach ( $clinics as $clinic ) {
                $out[] = [
                    'id'   => (int) $clinic['id'],
                    'name' => (string) $clinic['name'],
                    'slug' => (string) $clinic['slug'],
                ];
            }
        }

        return $out;
    }

    /**
     * Post-onboarding Clinic provisioning (Organizations page): the new Clinic is
     * active immediately, exactly as before.
     *
     * @return array{clinic_id:int,location_id:int,audit_id:int}
     */
    public function provision( int $actor_id, int $organization_id, string $name, string $slug, string $timezone, ?string $location_name = null, ?string $address = null, ?string $phone = null ): array {
        $this->assert_settings_writable();
        return $this->provision_clinic( false, $actor_id, $organization_id, $name, $slug, $timezone, $location_name, $address, $phone );
    }

    /**
     * Facility-setup provisioning: the Clinic row is INSERTED with status
     * 'suspended' (held: no new demand), so it is never active — not even inside
     * the creating transaction — until an explicit, authorized activation through
     * set_clinic_status(). Requires both cpms_org_clinic_create and
     * cpms_org_clinic_lifecycle (DENY > GRANT > preset) under the Organization row
     * lock; the held status is read back before the transaction can commit and is
     * recorded in the provisioning audit row.
     *
     * @return array{clinic_id:int,location_id:int,audit_id:int}
     */
    public function provision_held( int $actor_id, int $organization_id, string $name, string $slug, string $timezone, ?string $location_name = null, ?string $address = null, ?string $phone = null, ?int $run_clinic_id = null ): array {
        $this->assert_settings_writable();
        return $this->provision_clinic( true, $actor_id, $organization_id, $name, $slug, $timezone, $location_name, $address, $phone, $run_clinic_id );
    }

    /** @return array{clinic_id:int,location_id:int,audit_id:int} */
    private function provision_clinic(
        bool $held,
        int $actor_id,
        int $organization_id,
        string $name,
        string $slug,
        string $timezone,
        ?string $location_name = null,
        ?string $address = null,
        ?string $phone = null,
        ?int $run_clinic_id = null
    ): array {
        if ( $actor_id <= 0 || $organization_id <= 0 ) {
            throw new InvalidArgumentException( 'invalid authorization context' );
        }

        $name = trim( $name );
        $slug = strtolower( trim( $slug ) );
        if ( $name === '' || mb_strlen( $name ) > 190 || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) || strlen( $slug ) > 190 ) {
            throw new InvalidArgumentException( 'invalid clinic attributes' );
        }
        if ( ! in_array( $timezone, timezone_identifiers_list(), true ) ) {
            throw new InvalidArgumentException( 'invalid timezone' );
        }

        $location_name = trim( (string) ( $location_name ?? $name ) );
        if ( $location_name === '' || mb_strlen( $location_name ) > 190 ) {
            throw new InvalidArgumentException( 'invalid location name' );
        }
        foreach ( ['address' => $address, 'phone' => $phone] as $key => $value ) {
            $max_length = $key === 'address' ? 255 : 32;
            if ( $value !== null && mb_strlen( $value ) > $max_length ) {
                throw new InvalidArgumentException( 'invalid ' . $key );
            }
        }

        $result = $this->db->transactional(
            function () use (
                $held,
                $actor_id,
                $organization_id,
                $name,
                $slug,
                $timezone,
                $location_name,
                $address,
                $phone,
                $run_clinic_id
            ): array {
                $organization = $this->db->fetchRowForUpdate(
                    'SELECT id, status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
                    [$organization_id]
                );
                if (
                    $organization === null
                    || (string) $organization['status'] !== 'active'
                    || ! $this->authorized_for_run( $actor_id, $organization_id, true, self::CAPABILITY, $run_clinic_id )
                    || ( $held && ! $this->authorized_for_run( $actor_id, $organization_id, true, self::CAPABILITY_LIFECYCLE, $run_clinic_id ) )
                ) {
                    throw new RuntimeException( 'organization provisioning denied' );
                }

                if ( $this->db->fetchValue(
                    'SELECT id FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE slug = %s LIMIT 1',
                    [$slug]
                ) !== null ) {
                    throw new RuntimeException( 'clinic slug unavailable' );
                }

                $now        = $this->db->nowUtcSql();
                $clinic_row = [
                    'organization_id' => $organization_id,
                    'name'            => $name,
                    'slug'            => $slug,
                    'timezone'        => $timezone,
                    'address'         => $address,
                    'phone'           => $phone,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ];
                if ( $held ) {
                    // Created held: the row never exists with status 'active'.
                    $clinic_row['status']                       = 'suspended';
                    $clinic_row['status_updated_at']            = $now;
                    $clinic_row['status_updated_by_wp_user_id'] = $actor_id;
                }
                if ( ! $this->db->insert( 'cpms_clinics', $clinic_row ) ) {
                    throw new RuntimeException( 'clinic creation failed' );
                }
                $clinic_id = $this->db->wpdb_last_insert_id();
                if ( $clinic_id <= 0 ) {
                    throw new RuntimeException( 'clinic id unavailable' );
                }
                if ( $held && 'suspended' !== (string) $this->db->fetchValue(
                    'SELECT status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d AND organization_id = %d LIMIT 1',
                    [ $clinic_id, $organization_id ]
                ) ) {
                    throw new RuntimeException( 'held clinic readback failed' );
                }

                if ( ! $this->db->insert(
                    'cpms_locations',
                    [
                        'clinic_id'  => $clinic_id,
                        'name'       => $location_name,
                        'slug'       => 'main',
                        'address'    => $address,
                        'phone'      => $phone,
                        'timezone'   => $timezone,
                        'is_primary' => 1,
                        'is_active'  => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                ) ) {
                    throw new RuntimeException( 'primary location creation failed' );
                }
                $location_id = $this->db->wpdb_last_insert_id();
                if ( $location_id <= 0 ) {
                    throw new RuntimeException( 'location id unavailable' );
                }

                $audit_after = [
                    'organization_id' => $organization_id,
                    'slug'            => $slug,
                    'timezone'        => $timezone,
                ];
                $audit_meta  = [ 'location_id' => $location_id ];
                if ( $held ) {
                    $audit_after['status'] = 'suspended';
                    $audit_meta['held']    = true;
                }
                $audit_meta = $this->audit_authority_meta( $audit_meta, $actor_id, $organization_id, $run_clinic_id );
                $audit_id   = $this->audit->log(
                    self::AUDIT_ACTION,
                    $this->audit_actor( $actor_id, $organization_id, $run_clinic_id ),
                    'clinic',
                    (int) $clinic_id,
                    null,
                    null,
                    $audit_after,
                    $audit_meta,
                    (int) $clinic_id
                );

                return [
                    'clinic_id'   => (int) $clinic_id,
                    'location_id' => (int) $location_id,
                    'audit_id'    => $audit_id,
                ];
            }
        );
        self::flush_org_cache();
        \ClinicCore\Application\Scope\SystemClinicResolver::flush();
        return $result;
    }

    /** Explicit organization-scoped manager grant/revocation; last active manager is protected. */
    public function set_manager( int $actor_id, int $organization_id, int $target_user_id, bool $active ): int {
        $this->assert_settings_writable();

        if ( $actor_id <= 0 || $organization_id <= 0 || $target_user_id <= 0 || get_userdata( $target_user_id ) === false ) {
            throw new InvalidArgumentException( 'invalid membership subject' );
        }

        // B0-PR2 — organization-manager GRANT only: never to a patient account.
        // $active === false is a revocation and stays allowed.
        if ( $active && PatientAccountPolicy::is_patient_account( $target_user_id ) ) {
            throw new InvalidArgumentException( 'invalid membership subject' );
        }

        $result = $this->db->transactional(
            function () use ( $actor_id, $organization_id, $target_user_id, $active ): int {
                $organization = $this->db->fetchRowForUpdate(
                    'SELECT id, status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
                    [$organization_id]
                );
                if (
                    $organization === null
                    || $organization['status'] !== 'active'
                    || ! $this->authorized( $actor_id, $organization_id, true, self::MEMBERSHIP_CAPABILITY )
                ) {
                    throw new RuntimeException( 'organization membership management denied' );
                }

                $membership_table = $this->db->table( 'cpms_organization_memberships' );
                $target           = $this->db->fetchRowForUpdate(
                    'SELECT id, status, role_key FROM ' . $membership_table
                    . ' WHERE organization_id = %d AND wp_user_id = %d LIMIT 1',
                    [$organization_id, $target_user_id]
                );
                if ( $target !== null && $target['role_key'] !== 'organization_manager' ) {
                    throw new RuntimeException( 'organization membership role conflict' );
                }
                if ( $target === null && ! $active ) {
                    throw new RuntimeException( 'organization membership not found' );
                }
                if ( $target !== null && $active && $target['status'] === 'active' ) {
                    return (int) $target['id'];
                }
                if ( $target !== null && ! $active && $target['status'] === 'suspended' ) {
                    return (int) $target['id'];
                }

                if ( ! $active && $target !== null && $target['status'] === 'active' && $target['role_key'] === 'organization_manager' ) {
                    $manager_count = (int) $this->db->fetchValue(
                        'SELECT COUNT(*) FROM ' . $membership_table
                        . ' WHERE organization_id = %d AND status = %s AND role_key = %s',
                        [$organization_id, 'active', 'organization_manager']
                    );
                    if ( $manager_count <= 1 ) {
                        throw new RuntimeException( 'cannot remove last active organization manager' );
                    }
                }

                $now = $this->db->nowUtcSql();
                if ( $active ) {
                    if ( $target === null ) {
                        if ( ! $this->db->insert(
                            'cpms_organization_memberships',
                            [
                                'organization_id'       => $organization_id,
                                'wp_user_id'            => $target_user_id,
                                'role_key'              => 'organization_manager',
                                'status'                => 'active',
                                'created_by_wp_user_id' => $actor_id,
                                'created_at'            => $now,
                                'updated_at'            => $now,
                            ]
                        ) ) {
                            throw new RuntimeException( 'organization membership grant failed' );
                        }
                        $membership_id = $this->db->wpdb_last_insert_id();
                        if ( $membership_id <= 0 ) {
                            throw new RuntimeException( 'organization membership id unavailable' );
                        }
                    } else {
                        $membership_id = (int) $target['id'];
                        $updated       = $this->db->update(
                            'cpms_organization_memberships',
                            [
                                'role_key'   => 'organization_manager',
                                'status'     => 'active',
                                'updated_at' => $now,
                            ],
                            ['id' => $membership_id],
                            true
                        );
                        if ( $updated !== 1 ) {
                            throw new RuntimeException( 'organization membership grant failed' );
                        }
                    }
                } else {
                    if ( $target === null ) {
                        throw new RuntimeException( 'organization membership not found' );
                    }
                    $membership_id = (int) $target['id'];
                    $updated       = $this->db->update(
                        'cpms_organization_memberships',
                        [
                            'status'     => 'suspended',
                            'updated_at' => $now,
                        ],
                        ['id' => $membership_id],
                        true
                    );
                    if ( $updated !== 1 ) {
                        throw new RuntimeException( 'organization membership revoke failed' );
                    }
                }

                $this->audit->log(
                    $active ? 'ORGANIZATION_MANAGER_GRANTED' : 'ORGANIZATION_MANAGER_REVOKED',
                    ['wp_user_id' => $actor_id, 'role' => 'organization_manager'],
                    'organization',
                    $organization_id,
                    null,
                    null,
                    null,
                    ['target_wp_user_id' => $target_user_id, 'active' => $active],
                    null,
                    true
                );

                return (int) $membership_id;
            }
        );
        self::flush_org_cache();
        \ClinicCore\Application\Scope\SystemClinicResolver::flush();
        return $result;
    }

    /**
     * Explicitly activate the first Organization Manager by Owner-approved WP admin bootstrap.
     * This authority is limited to this bootstrap operation and creates no Clinic capabilities.
     *
     * @return array{membership_id:int,noop:bool,audit_id:int|null}
     */
    public function bootstrap_owner( int $actor_id, int $organization_id, int $target_user_id ): array {
        $this->assert_settings_writable();

        if (
            $actor_id <= 0
            || $actor_id !== (int) get_current_user_id()
            || ! user_can( $actor_id, 'manage_options' )
            || $organization_id <= 0
            || $target_user_id <= 0
            || get_userdata( $target_user_id ) === false
            || PatientAccountPolicy::is_patient_account( $target_user_id )
        ) {
            throw new RuntimeException( 'organization manager bootstrap denied' );
        }

        $result = $this->db->transactional(
            function () use ( $actor_id, $organization_id, $target_user_id ): array {
                $organization = $this->db->fetchRowForUpdate(
                    'SELECT id, status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
                    [$organization_id]
                );
                if ( $organization === null || $organization['status'] !== 'active' ) {
                    throw new RuntimeException( 'organization manager bootstrap denied' );
                }

                // The Organization lock serializes competing first-manager claims.
                // Lock every assignment: bootstrap never silently coexists with an
                // ambiguous Organization-level role or replaces a prior manager.
                $assignments = $this->db->fetchAllForUpdate(
                    'SELECT id, wp_user_id, status, role_key FROM ' . $this->db->table( 'cpms_organization_memberships' )
                    . ' WHERE organization_id = %d ORDER BY id',
                    [$organization_id]
                );
                if (
                    count( $assignments ) === 1
                    && (int) $assignments[0]['wp_user_id'] === $target_user_id
                    && $assignments[0]['role_key'] === 'organization_manager'
                    && $assignments[0]['status'] === 'active'
                ) {
                    return [
                        'membership_id' => (int) $assignments[0]['id'],
                        'noop'          => true,
                        'audit_id'      => null,
                    ];
                }
                if ( $assignments !== [] ) {
                    throw new RuntimeException( 'organization manager bootstrap conflict' );
                }

                $now = $this->db->nowUtcSql();
                if ( ! $this->db->insert(
                    'cpms_organization_memberships',
                    [
                        'organization_id'       => $organization_id,
                        'wp_user_id'            => $target_user_id,
                        'role_key'              => 'organization_manager',
                        'status'                => 'active',
                        'created_by_wp_user_id' => $actor_id,
                        'created_at'            => $now,
                        'updated_at'            => $now,
                    ]
                ) ) {
                    throw new RuntimeException( 'organization manager bootstrap membership failed' );
                }
                $membership_id = $this->db->wpdb_last_insert_id();
                if ( $membership_id <= 0 ) {
                    throw new RuntimeException( 'organization manager bootstrap membership failed' );
                }

                $audit_id = $this->audit->log(
                    'ORGANIZATION_MANAGER_BOOTSTRAPPED',
                    ['wp_user_id' => $actor_id, 'role' => 'wordpress_administrator'],
                    'organization',
                    $organization_id,
                    null,
                    null,
                    ['target_wp_user_id' => $target_user_id, 'role_key' => 'organization_manager', 'status' => 'active'],
                    ['authority' => 'owner_approved_wordpress_administrator_bootstrap'],
                    null,
                    true
                );

                return [
                    'membership_id' => (int) $membership_id,
                    'noop'          => false,
                    'audit_id'      => $audit_id,
                ];
            }
        );
        self::flush_org_cache();
        \ClinicCore\Application\Scope\SystemClinicResolver::flush();
        return $result;
    }

    /**
     * Organization authority, or — only when the caller explicitly asserts it — the
     * ADR-0032 administrator building-setup run for the single setup wizard.
     *
     * With $run_clinic_id omitted this is the pre-existing rule, unchanged, so the
     * «راه‌اندازی مرکز چنددرمانگاهی» screen and the existing tests keep refusing a
     * WordPress Administrator without an active organization_manager membership.
     */
    private function authorized_for_run( int $actor_id, int $organization_id, bool $lock, string $permission, ?int $run_clinic_id ): bool {
        if ( $this->authorized( $actor_id, $organization_id, $lock, $permission ) ) {
            return true;
        }

        return null !== $run_clinic_id && $this->administrator_building_run( $actor_id, $organization_id, $run_clinic_id );
    }

    /**
     * ADR-0032 — the owner-approved WordPress-administrator building-setup run.
     *
     * Each of these must hold, or the run is refused:
     *  - the actor is the current user (no acting on another account's behalf);
     *  - the actor is a WordPress administrator (manage_options);
     *  - the actor holds the CPMS configuration capability that opens the single
     *    setup wizard;
     *  - the actor holds an ACTIVE Clinic membership WITH that configuration
     *    capability in the Clinic whose wizard is open — so the run is the wizard's
     *    own gate, and not a bare WordPress role;
     *  - that Clinic belongs to THIS Organization, so the run is bounded to one
     *    Organization and does not reach a foreign building.
     *
     * Nothing here grants Clinic, patient or financial access: it authorizes the
     * Organization-scoped writes of this service only, and each of those writes
     * records its own audit row.
     */
    private function administrator_building_run( int $actor_id, int $organization_id, int $run_clinic_id ): bool {
        if ( $actor_id <= 0 || $organization_id <= 0 || $run_clinic_id <= 0 ) {
            return false;
        }
        if ( $actor_id !== (int) get_current_user_id() || ! user_can( $actor_id, 'manage_options' ) ) {
            return false;
        }
        if ( ! user_can( $actor_id, \ClinicCore\Auth\RolesAndCapabilities::CONFIG ) ) {
            return false;
        }

        try {
            if ( null === \ClinicCore\Bootstrap\App::membership_service()->active_membership_for( $run_clinic_id, $actor_id ) ) {
                return false;
            }
            if ( ! \ClinicCore\Bootstrap\App::authorization_service()->can( $actor_id, $run_clinic_id, \ClinicCore\Auth\RolesAndCapabilities::CONFIG ) ) {
                return false;
            }
        } catch ( \Throwable ) {
            return false;
        }

        $owner = $this->db->fetchValue(
            'SELECT organization_id FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ $run_clinic_id ]
        );

        return null !== $owner && (int) $owner === $organization_id;
    }

    /**
     * The audit actor for an Organization-scoped write: the Organization Manager it
     * has been — unless the write was authorized by the ADR-0032 building-setup
     * run, in which case the audit names that authority truthfully instead of claiming
     * an organization_manager membership the actor may not hold.
     *
     * @return array{wp_user_id:int, role:string}
     */
    private function audit_actor( int $actor_id, int $organization_id, ?int $run_clinic_id ): array {
        if ( null !== $run_clinic_id && $this->administrator_building_run( $actor_id, $organization_id, $run_clinic_id ) ) {
            return [ 'wp_user_id' => $actor_id, 'role' => 'wordpress_administrator' ];
        }

        return [ 'wp_user_id' => $actor_id, 'role' => 'organization_manager' ];
    }

    /**
     * Adds the approved authority to an audit meta array when the write was
     * authorized by the ADR-0032 building-setup run; otherwise returns it unchanged.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function audit_authority_meta( array $meta, int $actor_id, int $organization_id, ?int $run_clinic_id ): array {
        if ( null !== $run_clinic_id && $this->administrator_building_run( $actor_id, $organization_id, $run_clinic_id ) ) {
            $meta['authority']     = self::BUILDING_RUN_AUTHORITY;
            $meta['run_clinic_id'] = $run_clinic_id;
        }

        return $meta;
    }

    /**
     * Public, non-mutating probe of the ADR-0032 run authority, so the wizard can
     * decide what to render without attempting a write first.
     */
    public function can_run_building_setup( int $actor_id, int $organization_id, int $run_clinic_id ): bool {
        if ( $this->db->fetchValue(
            'SELECT status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
            [ $organization_id ]
        ) !== 'active' ) {
            return false;
        }

        return $this->administrator_building_run( $actor_id, $organization_id, $run_clinic_id );
    }

    /**
     * Records one audited building-setup run action (fail-closed audit).
     *
     * @param array<string, mixed> $after
     * @param array<string, mixed> $meta
     */
    public function log_building_run( int $actor_id, int $organization_id, string $entity, int $entity_id, array $after, array $meta = [] ): int {
        return $this->audit->log(
            self::BUILDING_RUN_AUDIT_ACTION,
            [ 'wp_user_id' => $actor_id, 'role' => 'wordpress_administrator' ],
            $entity,
            $entity_id,
            null,
            null,
            $after,
            $meta + [ 'authority' => self::BUILDING_RUN_AUTHORITY ],
            null,
            true
        );
    }

    private function authorized( int $actor_id, int $organization_id, bool $lock, string $permission = self::CAPABILITY ): bool {

        $read       = $lock ? 'fetchRowForUpdate' : 'fetchRow';
        $membership = $this->db->$read(
            'SELECT id, role_key, status FROM ' . $this->db->table( 'cpms_organization_memberships' )
            . ' WHERE organization_id = %d AND wp_user_id = %d LIMIT 1',
            [$organization_id, $actor_id]
        );
        if (
            $membership === null
            || $membership['status'] !== 'active'
            || $membership['role_key'] !== 'organization_manager'
        ) {
            return false;
        }

        $read_all  = $lock ? 'fetchAllForUpdate' : 'fetchAll';
        $overrides = $this->db->$read_all(
            'SELECT capability, effect FROM ' . $this->db->table( 'cpms_organization_membership_capabilities' )
            . ' WHERE membership_id = %d',
            [ (int) $membership['id'] ]
        );
        foreach ( $overrides as $override ) {
            if ( $override['capability'] === $permission && $override['effect'] === 'deny' ) {
                return false;
            }
        }
        foreach ( $overrides as $override ) {
            if ( $override['capability'] === $permission && $override['effect'] === 'grant' ) {
                return true;
            }
        }

        // Organization Manager preset is Organization-scoped only; Clinic AuthorizationService is untouched.
        return true;
    }

    /**
     * Post-onboarding Clinic settings update under explicit Organization authority.
     *
     * Only name/address/phone/updated_at may mutate; organization_id/slug/timezone/created_at/status are preserved.
     * Uses Organization row lock, validates ownership, fail-closed on validation/auth, audit on real change only.
     *
     * @param array<string,mixed> $input {name, address, phone}
     * @return array{clinic_id:int, name:string, address:?string, phone:?string, updated_at:string, noop:bool, audit_id:int|null}
     */
    public function update_clinic_profile( int $actor_id, int $organization_id, int $clinic_id, array $input, bool $name_only = false ): array {
        $this->assert_settings_writable();

        if ( $actor_id <= 0 || $organization_id <= 0 || $clinic_id <= 0 ) {
            throw new InvalidArgumentException( 'invalid clinic update context' );
        }

        $result = $this->db->transactional(
            function () use ( $actor_id, $organization_id, $clinic_id, $input, $name_only ): array {
                $organization = $this->db->fetchRowForUpdate(
                    'SELECT id, status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
                    [$organization_id]
                );
                if ( $organization === null || (string) $organization['status'] !== 'active' || ! $this->authorized( $actor_id, $organization_id, true, self::CAPABILITY_PROFILE_UPDATE ) ) {
                    throw new RuntimeException( 'organization clinic update denied' );
                }

                $current = $this->db->fetchRowForUpdate(
                    'SELECT id, organization_id, slug, timezone, created_at, updated_at, name, address, phone, status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                    [$clinic_id]
                );
                if ( $current === null || (int) $current['organization_id'] !== $organization_id ) {
                    throw new RuntimeException( 'clinic not found in organization' );
                }

                // Authorization precedes validation of tenant-specific input: an
                // unauthorized or cross-Organization actor receives the same generic
                // denial regardless of payload shape, so validation messages never
                // become a cross-tenant attribute oracle.
                $raw_name    = $input['name'] ?? null;
                $raw_address = $name_only ? $current['address'] : ( $input['address'] ?? null );
                $raw_phone   = $name_only ? $current['phone'] : ( $input['phone'] ?? null );

                $name    = is_string( $raw_name ) ? trim( $raw_name ) : ( is_scalar( $raw_name ) ? trim( (string) $raw_name ) : '' );
                $address = $raw_address === null ? null : trim( (string) $raw_address );
                $phone   = $raw_phone === null ? null : trim( (string) $raw_phone );
                if ( $address === '' ) {
                    $address = null;
                }
                if ( $phone === '' ) {
                    $phone = null;
                }

                $errors = [];
                if ( $name === '' ) {
                    $errors['name'] = 'نام کلینیک الزامی است';
                } elseif ( mb_strlen( $name ) > 190 ) {
                    $errors['name'] = 'نام کلینیک حداکثر ۱۹۰ کاراکتر است';
                }
                if ( $address !== null && mb_strlen( $address ) > 255 ) {
                    $errors['address'] = 'آدرس حداکثر ۲۵۵ کاراکتر است';
                }
                if ( $phone !== null && mb_strlen( $phone ) > 32 ) {
                    $errors['phone'] = 'تلفن حداکثر ۳۲ کاراکتر است';
                }
                if ( $errors !== [] ) {
                    throw new InvalidArgumentException( 'invalid clinic profile attributes: ' . wp_json_encode( $errors, JSON_UNESCAPED_UNICODE ) );
                }

                $old_name    = (string) ( $current['name'] ?? '' );
                $old_address = $current['address'] !== null ? (string) $current['address'] : null;
                $old_phone   = $current['phone'] !== null ? (string) $current['phone'] : null;
                if ( $old_address === '' ) {
                    $old_address = null;
                }
                if ( $old_phone === '' ) {
                    $old_phone = null;
                }

                if ( $old_name === $name && $old_address === $address && $old_phone === $phone ) {
                    return [
                        'clinic_id'  => $clinic_id,
                        'name'       => $old_name,
                        'address'    => $old_address,
                        'phone'      => $old_phone,
                        'updated_at' => (string) ( $current['updated_at'] ?? '' ),
                        'noop'       => true,
                        'audit_id'   => null,
                    ];
                }

                $now     = $this->db->nowUtcSql();
                $updated = $this->db->update(
                    'cpms_clinics',
                    [
                        'name'       => $name,
                        'address'    => $address,
                        'phone'      => $phone,
                        'updated_at' => $now,
                    ],
                    ['id' => $clinic_id],
                    true
                );
                if ( $updated !== 1 ) {
                    throw new RuntimeException( 'clinic profile update failed' );
                }

                $after = $this->db->fetchRow(
                    'SELECT updated_at, organization_id, slug, timezone, created_at, status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                    [$clinic_id]
                );
                if ( $after === null || (int) $after['organization_id'] !== $organization_id || (string) $after['slug'] !== (string) $current['slug'] || (string) $after['timezone'] !== (string) $current['timezone'] || (string) $after['created_at'] !== (string) $current['created_at'] ) {
                    throw new RuntimeException( 'clinic protected columns mutated' );
                }

                $audit_id = $this->audit->log(
                    'CLINIC_PROFILE_UPDATED',
                    ['wp_user_id' => $actor_id, 'role' => 'organization_manager'],
                    'clinic',
                    $clinic_id,
                    null,
                    ['clinic.name' => $old_name, 'clinic.address' => $old_address, 'clinic.phone' => $old_phone],
                    ['clinic.name' => $name, 'clinic.address' => $address, 'clinic.phone' => $phone, 'clinic.updated_at' => $now],
                    ['op' => 'clinic_profile_update', 'organization_id' => $organization_id],
                    $clinic_id
                );

                return [
                    'clinic_id'  => $clinic_id,
                    'name'       => $name,
                    'address'    => $address,
                    'phone'      => $phone,
                    'updated_at' => $now,
                    'noop'       => false,
                    'audit_id'   => $audit_id,
                ];
            }
        );
        self::flush_org_cache();
        \ClinicCore\Application\Scope\SystemClinicResolver::flush();
        return $result;
    }

    /**
     * Secure Clinic activation/deactivation with history preservation.
     *
     * Uses Organization row lock to serialize lifecycle writes. Clinic must belong to
     * Organization and Organization must be active. No medical/financial/audit/backup rows are removed.
     * Idempotent when already in desired state (no second audit event). Concurrency is serialized via
     * Clinic row lock; audit failure rolls back the status mutation.
     *
     * @return array{clinic_id:int, status:string, noop:bool, audit_id:int|null}
     */
    public function set_clinic_status( int $actor_id, int $organization_id, int $clinic_id, bool $active, ?int $run_clinic_id = null ): array {
        $this->assert_settings_writable();

        if ( $actor_id <= 0 || $organization_id <= 0 || $clinic_id <= 0 ) {
            throw new InvalidArgumentException( 'invalid clinic lifecycle context' );
        }
        $desired = $active ? 'active' : 'suspended';

        $result = $this->db->transactional(
            function () use ( $actor_id, $organization_id, $clinic_id, $active, $desired, $run_clinic_id ): array {
                $organization = $this->db->fetchRowForUpdate(
                    'SELECT id, status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
                    [$organization_id]
                );
                if ( $organization === null || (string) $organization['status'] !== 'active' || ! $this->authorized_for_run( $actor_id, $organization_id, true, self::CAPABILITY_LIFECYCLE, $run_clinic_id ) ) {
                    throw new RuntimeException( 'organization clinic lifecycle denied' );
                }

                $current = $this->db->fetchRowForUpdate(
                    'SELECT id, organization_id, status, name, slug FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                    [$clinic_id]
                );
                if ( $current === null || (int) $current['organization_id'] !== $organization_id ) {
                    throw new RuntimeException( 'clinic not found in organization' );
                }

                $before = (string) ( $current['status'] ?? 'active' );
                // Backward compatibility: older rows without status column default to active inside migration; here treat null as active.
                if ( $before === '' ) {
                    $before = 'active';
                }
                if ( $before === $desired ) {
                    return [
                        'clinic_id' => $clinic_id,
                        'status'    => $desired,
                        'noop'      => true,
                        'audit_id'  => null,
                    ];
                }

                $now     = $this->db->nowUtcSql();
                $updated = $this->db->update(
                    'cpms_clinics',
                    [
                        'status'                       => $desired,
                        'status_updated_at'            => $now,
                        'status_updated_by_wp_user_id' => $actor_id,
                        'updated_at'                   => $now,
                    ],
                    ['id' => $clinic_id, 'organization_id' => $organization_id],
                    true
                );
                if ( $updated !== 1 ) {
                    throw new RuntimeException( 'clinic lifecycle update failed' );
                }

                $audit_id = $this->audit->log(
                    $active ? self::AUDIT_CLINIC_REACTIVATED : self::AUDIT_CLINIC_DEACTIVATED,
                    $this->audit_actor( $actor_id, $organization_id, $run_clinic_id ),
                    'clinic',
                    $clinic_id,
                    null,
                    ['clinic.status' => $before],
                    ['clinic.status' => $desired, 'clinic.status_updated_at' => $now],
                    $this->audit_authority_meta(
                        ['op' => $active ? 'clinic_reactivate' : 'clinic_deactivate', 'organization_id' => $organization_id],
                        $actor_id,
                        $organization_id,
                        $run_clinic_id
                    ),
                    $clinic_id
                );

                // Verify readback preserves organization/clinic invariants after commit
                $readback = $this->db->fetchRow(
                    'SELECT organization_id, status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                    [$clinic_id]
                );
                if ( $readback === null || (int) $readback['organization_id'] !== $organization_id || (string) $readback['status'] !== $desired ) {
                    throw new RuntimeException( 'clinic lifecycle readback failed' );
                }

                return [
                    'clinic_id' => $clinic_id,
                    'status'    => $desired,
                    'noop'      => false,
                    'audit_id'  => $audit_id,
                ];
            }
        );
        self::flush_org_cache();
        \ClinicCore\Application\Scope\SystemClinicResolver::flush();
        return $result;
    }

    /**
     * Explicit Clinic manager designation under Organization authority.
     *
     * Lock order matches the other management writes: Organization row, then the
     * Clinic row. The Clinic must belong to the Organization, and because this method
     * WRITES a new membership it obeys the central lifecycle policy for new demand: an
     * active Clinic and a positively verified held Clinic (completing its authorized
     * initial setup) are accepted, a previously active and now suspended Clinic is
     * refused, and unverified lifecycle evidence is refused (fail-closed). Reading the
     * other Clinic surfaces (profile, history, finance) stays available while suspended.
     * The target must
     * be an existing WordPress user; WordPress Administrator status is irrelevant in
     * both directions. An existing ACTIVE cpms_manager membership is an idempotent
     * no-op (no second audit row); any other existing membership (suspended or a
     * different role) is refused so historical membership state is never overwritten.
     * The first-setup marker of the Clinic is consumed (monotonic) because the Clinic
     * now has administration evidence. Membership + marker + audit commit together.
     *
     * Authorize before identifying: only the caller's own context is validated up
     * front. Nothing about the TARGET user (id shape or existence) is evaluated
     * until the exact cpms_org_clinic_manager_assign authority (DENY > GRANT >
     * preset) and the Clinic's ownership are established under the Organization row
     * lock, so a caller without that authority receives the same refusal for an
     * existing, a nonexistent and an invalid user id (no account enumeration).
     *
     * @return array{clinic_id:int, membership_id:int, noop:bool, audit_id:int|null}
     */
    public function designate_clinic_manager( int $actor_id, int $organization_id, int $clinic_id, int $target_user_id, ?int $run_clinic_id = null ): array {
        return $this->manager_decision( $actor_id, $organization_id, $clinic_id, $target_user_id, false, 0, 0, $run_clinic_id );
    }

    /**
     * CPMS-20261224-030e — when the practice already has an ACTIVE manager, a second
     * manager is not created directly: a request is recorded for that manager to
     * approve (ADR-0033 building/practice boundary).
     *
     * @return array{request_id:int}|array{clinic_id:int, membership_id:int, noop:bool, audit_id:int|null}
     */
    public function request_clinic_manager( int $actor_id, int $organization_id, int $clinic_id, int $target_user_id, ?int $run_clinic_id = null ): array {
        return $this->manager_decision( $actor_id, $organization_id, $clinic_id, $target_user_id, true, 0, 0, $run_clinic_id );
    }

    /**
     * CPMS-20261224-030e — an existing ACTIVE practice manager approves a pending
     * request. The approver must be the current user and must not be the target.
     *
     * @return array{clinic_id:int, membership_id:int, noop:bool, audit_id:int|null}
     */
    public function approve_clinic_manager( int $approver, int $organization_id, int $clinic_id, int $request_id, ?int $run_clinic_id = null ): array {
        if ( $approver <= 0 || $approver !== get_current_user_id() || $request_id <= 0 ) {
            throw new RuntimeException( 'manager approval denied' );
        }
        $row = $this->db->fetchRow( 'SELECT requested_by,target_user FROM ' . $this->db->table( 'cpms_manager_requests' ) . ' WHERE id=%d AND organization_id=%d AND clinic_id=%d', [ $request_id, $organization_id, $clinic_id ] );
        if ( ! $row ) {
            throw new RuntimeException( 'manager request missing' );
        }
        return $this->manager_decision( (int) $row['requested_by'], $organization_id, $clinic_id, (int) $row['target_user'], false, $approver, $request_id, $run_clinic_id );
    }

    /**
     * Shared body of the three public entry points above.
     *
     * $request asks for the request-and-approve path instead of a direct designation,
     * $approver is the approving practice manager (0 when there is none) and
     * $request_id is the pending request being approved. $run_clinic_id carries the
     * CPMS-20261224-045b ADR-0032 building-setup run authority through unchanged.
     *
     * @return array{request_id:int}|array{clinic_id:int, membership_id:int, noop:bool, audit_id:int|null}
     */
    private function manager_decision( int $actor_id, int $organization_id, int $clinic_id, int $target_user_id, bool $request, int $approver, int $request_id, ?int $run_clinic_id = null ): array {
        $this->assert_settings_writable();
        if ( $actor_id <= 0 || $organization_id <= 0 || $clinic_id <= 0 ) {
            throw new InvalidArgumentException( 'invalid clinic manager designation context' );
        }

        $result = $this->db->transactional(
            function () use ( $actor_id, $organization_id, $clinic_id, $target_user_id, $request, $approver, $request_id, $run_clinic_id ): array {
                $organization = $this->db->fetchRowForUpdate(
                    'SELECT id, status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
                    [ $organization_id ]
                );
                if (
                    null === $organization
                    || 'active' !== (string) $organization['status']
                    || ! $this->authorized_for_run( $actor_id, $organization_id, true, self::CAPABILITY_CLINIC_MANAGER, $run_clinic_id )
                ) {
                    throw new RuntimeException( 'organization clinic manager designation denied' );
                }

                $clinic = $this->db->fetchRowForUpdate(
                    'SELECT id, organization_id FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                    [ $clinic_id ]
                );
                if ( null === $clinic || (int) $clinic['organization_id'] !== $organization_id ) {
                    throw new RuntimeException( 'clinic not found in organization' );
                }

                // Central lifecycle policy, decided from the Clinic's durable state and
                // never from the caller's capabilities: holding
                // cpms_org_clinic_manager_assign while cpms_org_clinic_lifecycle is DENY
                // must not bypass a suspension, and such a caller also cannot reactivate
                // the Clinic (DENY > GRANT). No WordPress capability is widened here.
                if ( ! ClinicLifecyclePolicy::accepts_new_membership(
                    ClinicLifecyclePolicy::state_of( $this->db, $clinic_id )
                ) ) {
                    throw new RuntimeException( 'clinic manager designation denied while the clinic refuses new participation' );
                }

                // Only an authorized caller reaches the target identity (read-only
                // lookup; no WordPress write happens inside this transaction).
                if ( $target_user_id <= 0 || false === get_userdata( $target_user_id ) ) {
                    throw new InvalidArgumentException( 'clinic manager user not found' );
                }

                // B0-PR2 — a patient account is never designated as Clinic manager.
                // Refused before the membership read/write; the internal message stays
                // in the same neutral family as the lookup refusal.
                if ( PatientAccountPolicy::is_patient_account( $target_user_id ) ) {
                    throw new InvalidArgumentException( 'clinic manager user not eligible' );
                }

                $existing = $this->db->fetchRowForUpdate(
                    'SELECT id, role_key, status FROM ' . $this->db->table( 'cpms_clinic_memberships' )
                    . ' WHERE clinic_id = %d AND wp_user_id = %d LIMIT 1',
                    [ $clinic_id, $target_user_id ]
                );
                if ( null !== $existing ) {
                    if ( 'active' === (string) $existing['status'] && self::CLINIC_MANAGER_ROLE_KEY === (string) $existing['role_key'] ) {
                        return [
                            'clinic_id'     => $clinic_id,
                            'membership_id' => (int) $existing['id'],
                            'noop'          => true,
                            'audit_id'      => null,
                        ];
                    }
                    throw new RuntimeException( 'clinic membership already exists' );
                }

                $managers = $this->db->fetch_all_strict( 'SELECT wp_user_id FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . " WHERE clinic_id=%d AND role_key='cpms_manager' AND status='active' FOR UPDATE", [ $clinic_id ] );
                if ( $approver > 0 ) {
                    $pending = $this->db->fetchRowForUpdate( 'SELECT * FROM ' . $this->db->table( 'cpms_manager_requests' ) . ' WHERE id=%d AND organization_id=%d AND clinic_id=%d AND approved_at IS NULL', [ $request_id, $organization_id, $clinic_id ] );
                    if ( ! $pending || $actor_id !== (int) $pending['requested_by'] || $target_user_id !== (int) $pending['target_user'] || $approver === $target_user_id || ! in_array( $approver, array_map( 'intval', array_column( $managers, 'wp_user_id' ) ), true ) ) {
                        throw new RuntimeException( 'manager approval denied' );
                    }
                    if ( 1 !== $this->db->update( 'cpms_manager_requests', [ 'approved_by' => $approver, 'approved_at' => $this->db->nowUtcSql() ], [ 'id' => $request_id ], true ) ) {
                        throw new RuntimeException( 'manager approval failed' );
                    }
                } elseif ( $managers ) {
                    if ( ! $request || $target_user_id === $actor_id ) {
                        throw new RuntimeException( 'practice manager approval required' );
                    }
                    if ( ! $this->db->insert( 'cpms_manager_requests', [ 'organization_id' => $organization_id, 'clinic_id' => $clinic_id, 'target_user' => $target_user_id, 'requested_by' => $actor_id, 'requested_at' => $this->db->nowUtcSql() ] ) ) {
                        throw new RuntimeException( 'manager request failed' );
                    }
                    $id = $this->db->wpdb_last_insert_id();
                    $this->audit->log( 'CLINIC_MANAGER_REQUESTED', [ 'wp_user_id' => $actor_id ], 'manager_request', $id, null, null, null, [ 'organization_id' => $organization_id ], $clinic_id );
                    return [ 'request_id' => $id ];
                }
                $now = $this->db->nowUtcSql();
                if ( ! $this->db->insert(
                    'cpms_clinic_memberships',
                    [
                        'clinic_id'             => $clinic_id,
                        'wp_user_id'            => $target_user_id,
                        'role_key'              => self::CLINIC_MANAGER_ROLE_KEY,
                        'scope_mode'            => 'clinic',
                        'status'                => 'active',
                        'is_primary'            => 0,
                        'invited_by_wp_user_id' => $actor_id,
                        'created_at'            => $now,
                        'updated_at'            => $now,
                    ]
                ) ) {
                    throw new RuntimeException( 'clinic manager membership insert failed' );
                }
                $membership_id = $this->db->wpdb_last_insert_id();
                if ( $membership_id <= 0 ) {
                    throw new RuntimeException( 'clinic manager membership id unavailable' );
                }

                $this->db->query(
                    'UPDATE ' . $this->db->table( 'cpms_clinics' ) . ' SET first_setup_claimed_at = %s'
                    . ' WHERE id = %d AND first_setup_claimed_at IS NULL',
                    [ $now, $clinic_id ]
                );

                $audit_id = $this->audit->log(
                    self::MANAGER_AUDIT_ACTION,
                    $approver > 0
                        ? [ 'wp_user_id' => $approver, 'role' => 'clinic_manager' ]
                        : $this->audit_actor( $actor_id, $organization_id, $run_clinic_id ),
                    'clinic',
                    $clinic_id,
                    null,
                    null,
                    [
                        'membership_id' => (int) $membership_id,
                        'wp_user_id'    => $target_user_id,
                        'role_key'      => self::CLINIC_MANAGER_ROLE_KEY,
                    ],
                    $this->audit_authority_meta(
                        [
                            'op'              => 'clinic_manager_designate',
                            'organization_id' => $organization_id,
                        ],
                        $actor_id,
                        $organization_id,
                        $run_clinic_id
                    ),
                    $clinic_id
                );

                return [
                    'clinic_id'     => $clinic_id,
                    'membership_id' => (int) $membership_id,
                    'noop'          => false,
                    'audit_id'      => (int) $audit_id,
                ];
            }
        );
        self::flush_org_cache();
        \ClinicCore\Application\Scope\SystemClinicResolver::flush();
        return $result;
    }

    /**
     * List Clinics directly via Organization authority (no Clinic membership needed).
     *
     * @return list<array{id:int, organization_id:int, name:string, slug:string, timezone:string, status:string}>
     */
    public function clinics_for_organization( int $actor_id, int $organization_id ): array {

        if ( $actor_id <= 0 || $organization_id <= 0 ) {
            return [];
        }
        // Read for the management UI: authorized by ANY of the three separate
        // Organization Clinic capabilities, each still subject to its own DENY.
        $can_read = $this->authorized( $actor_id, $organization_id, false, self::CAPABILITY )
            || $this->authorized( $actor_id, $organization_id, false, self::CAPABILITY_PROFILE_UPDATE )
            || $this->authorized( $actor_id, $organization_id, false, self::CAPABILITY_LIFECYCLE );
        if ( ! $can_read ) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT id, organization_id, name, slug, timezone, address, phone, COALESCE(status, %s) AS status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE organization_id = %d ORDER BY status, name, id',
            ['active', $organization_id]
        );

        $out = [];
        foreach ( $rows as $row ) {
            $out[] = [
                'id'              => (int) $row['id'],
                'organization_id' => (int) $row['organization_id'],
                'name'            => (string) $row['name'],
                'slug'            => (string) $row['slug'],
                'timezone'        => (string) $row['timezone'],
                // Address/phone are configuration fields of a Clinic the actor may
                // already read; they pre-populate the portal edit form so the
                // province/city selectors can preserve the stored selection.
                'address'         => (string) ( $row['address'] ?? '' ),
                'phone'           => (string) ( $row['phone'] ?? '' ),
                'status'          => (string) ( $row['status'] ?? 'active' ),
            ];
        }

        return $out;
    }
}
