<?php

declare( strict_types=1 );

namespace ClinicCore\Infrastructure\Repository;

use ClinicCore\Application\Clinic\ClinicLifecyclePolicy;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Auth\CustomRolePolicy;

/**
 * Repository عضویت‌ها (Phase 2 — C4 primitives / ADR-0031 / P2-D1).
 *
 * قواعد:
 *  - هر متد scope را «صریح» می‌گیرد (clinic_id/membership_id) — هیچ fallback
 *    clinic_id=1 یا فرض کاربر جاری وجود ندارد؛ ابهام = پاسخ خالی/خطای سرویس.
 *  - عضویت، رابطهٔ واقعی User↔Clinic است (SoT) — clinicians.clinic_id برای
 *    authorization استفاده نمی‌شود (legacy، فقط ثبت تاریخی).
 *  - ردیف‌سازی خام؛ قواعد اعتبارسنجی/تراکنش در MembershipService.
 *
 * جداول: cpms_clinic_memberships (u_membership = UNIQUE(clinic_id,wp_user_id))،
 * cpms_membership_capabilities (u_member_cap)،
 * cpms_membership_locations (u_member_loc)،
 * cpms_clinician_locations (u_clinician_loc).
 */
final class MembershipRepository {

    public function __construct( private readonly CpmsDb $db ) {
    }

    /**
     * عضویت (clinic, user) — بدون فیلتر وضعیت (تصمیم وضعیت با سرویس).
     *
     * @return array<string, mixed>|null
     */
    public function find( int $clinic_id, int $wp_user_id, bool $for_update = false ): ?array {
        $read = $for_update ? 'fetchRowForUpdate' : 'fetchRow';
        $row  = $this->db->$read(
            'SELECT * FROM ' . $this->db->table( 'cpms_clinic_memberships' ) .
            ' WHERE clinic_id = %d AND wp_user_id = %d LIMIT 1',
            [ $clinic_id, $wp_user_id ]
        );
        if ( $for_update ) {
            $this->require_successful_read();
        }

        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find_by_id( int $membership_id, bool $for_update = false ): ?array {
        $read = $for_update ? 'fetchRowForUpdate' : 'fetchRow';
        $row  = $this->db->$read(
            'SELECT * FROM ' . $this->db->table( 'cpms_clinic_memberships' ) .
            ' WHERE id = %d LIMIT 1',
            [ $membership_id ]
        );
        if ( $for_update ) {
            $this->require_successful_read();
        }

        return $row;
    }

    /**
     * عضویت فعال (clinic, user) — suspend شده‌ها برنمی‌گردند.
     *
     * @return array<string, mixed>|null
     */
    public function find_active( int $clinic_id, int $wp_user_id, bool $for_update = false ): ?array {
        $read = $for_update ? 'fetchRowForUpdate' : 'fetchRow';
        $row  = $this->db->$read(
            'SELECT m.* FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m' .
            ' WHERE m.clinic_id = %d AND m.wp_user_id = %d AND m.status = \'active\' LIMIT 1',
            [ $clinic_id, $wp_user_id ]
        );
        if ( $for_update ) {
            $this->require_successful_read();
        }

        return $row;
    }

    /**
     * Per-request memo of active_for_user() results, keyed by user id.
     *
     * Within one request the active memberships of a user do not change, so
     * repeated lookups (menu rendering, authorization checks) reuse the first
     * result. Cleared at request end by flush_active_cache().
     *
     * @var array<int, list<array<string, mixed>>>|null
     */
    private static ?array $active_for_user_cache = null;

    /**
     * همهٔ عضویت‌های فعال یک کاربر + نام کلینیک (برای انتخاب Clinic در UI آینده).
     *
     * @return list<array<string, mixed>>
     */
    public function active_for_user( int $wp_user_id ): array {
        if ( null === self::$active_for_user_cache ) {
            self::$active_for_user_cache = [];
        }
        if ( array_key_exists( $wp_user_id, self::$active_for_user_cache ) ) {
            return self::$active_for_user_cache[ $wp_user_id ];
        }
        $rows = $this->db->fetchAll(
            'SELECT m.id, m.clinic_id, m.wp_user_id, m.role_key, m.scope_mode, m.status, m.is_primary,' .
            ' c.name AS clinic_name, c.slug AS clinic_slug' .
            ' FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m' .
            ' INNER JOIN ' . $this->db->table( 'cpms_clinics' ) . ' c ON c.id = m.clinic_id' .
            ' WHERE m.wp_user_id = %d AND m.status = \'active\'' .
            ' ORDER BY m.is_primary DESC, m.clinic_id ASC LIMIT 500',
            [ $wp_user_id ]
        );
        $result                                     = is_array( $rows ) ? $rows : [];
        self::$active_for_user_cache[ $wp_user_id ] = $result;

        return $result;
    }

    /**
     * Drop the per-request active_for_user memo.
     *
     * Static state survives the request in a long-lived PHP process, so the
     * memo must be cleared at request end.
     */
    public static function flush_active_cache(): void {
        self::$active_for_user_cache = null;
    }

    /**
     * All memberships (any status) of ONE Clinic — durable rows only.
     *
     * Tenant scope is the query's own WHERE (clinic_id), never a request value.
     * Used by the dedicated Management Portal to display staff membership
     * metadata; authorization for that surface is decided by the caller.
     *
     * @return list<array<string, mixed>>
     */
    public function list_for_clinic( int $clinic_id, int $limit = 500 ): array {
        if ( $clinic_id <= 0 ) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table( 'cpms_clinic_memberships' )
                . ' WHERE clinic_id = %d ORDER BY status ASC, role_key ASC, wp_user_id ASC LIMIT %d',
            [ $clinic_id, max( 1, min( 1000, $limit ) ) ]
        );

        return is_array( $rows ) ? array_values( $rows ) : [];
    }

    /**
     * شناسهٔ کاربران دارای عضویت فعال در Clinic — indexable (idx_membership_role).
     * منبع recipientهای broadcast اعلان staff (C6: publishToStaff clinic-scoped).
     *
     * @return list<int>
     */
    public function active_member_user_ids_for_clinic( int $clinic_id ): array {
        $rows = $this->db->fetchAll(
            'SELECT m.wp_user_id FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m'
                . ' WHERE m.clinic_id = %d AND m.status = \'active\''
                . ' ORDER BY m.wp_user_id ASC LIMIT 1000',
            [ $clinic_id ]
        );

        return array_map( 'intval', array_column( is_array( $rows ) ? $rows : [], 'wp_user_id' ) );
    }

    /**
     * شناسهٔ Clinicهای دارای عضویت فعال برای کاربر — indexable (idx_membership_user).
     *
     * @return list<int>
     */
    /**
     * شناسهٔ کاربرانِ دارای عضویتِ **فعال** با این role_key در همهٔ Clinicها — مبنای
     * بررسیِ «گسترشِ» یک نقشِ دارای عضوِ بیمار/مختلط (B0-PR2-H2/G9).
     *
     * خواندنِ strict است: خطای دیتابیس throw می‌شود تا «نامعلوم» هرگز «بدون عضو»
     * تلقی نشود (`require_successful_read()`).
     *
     * @return list<int>
     */
    /**
     * EVERY active holder of a role key, page by page (B1).
     *
     * A single LIMIT silently ignored holders beyond the bound, so a patient at
     * position 5001 was invisible to the widening guard. The keyset cursor
     * (wp_user_id > last seen, ordered) makes the scan exhaustive without OFFSET
     * and without a bound; a failed page refuses instead of returning a short list.
     *
     * @return list<int>
     */
    public function member_user_ids_for_role( string $role_key, int $page_size = 500 ): array {
        $page_size = max( 1, $page_size );
        $user_ids  = array();
        $cursor    = 0;
        $rows      = array();

        do {
            $rows = $this->db->fetch_all_strict(
                'SELECT DISTINCT wp_user_id FROM ' . $this->db->table( 'cpms_clinic_memberships' )
                    . ' WHERE role_key = %s AND status = %s AND wp_user_id > %d'
                    . ' ORDER BY wp_user_id ASC LIMIT %d',
                array( $role_key, 'active', $cursor, $page_size )
            );
            $this->require_successful_read();

            $fetched = 0;
            foreach ( $rows as $row ) {
                $user_ids[] = (int) $row['wp_user_id'];
                $cursor     = (int) $row['wp_user_id'];
                ++$fetched;
            }
        } while ( $fetched === $page_size );

        return $user_ids;
    }

    /**
     * Lock one membership row for the rest of the caller's transaction (B4).
     *
     * `false` means "not there OR not readable" — both are unknown, so the caller
     * must refuse instead of writing over a state it could not observe. Deliberately
     * independent of `last_error`, which an earlier statement in the same request
     * may have left set.
     */
    public function lock_row_for_update( int $membership_id ): bool {
        $row = $this->db->fetchRowForUpdate(
            'SELECT id FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' WHERE id = %d LIMIT 1',
            array( $membership_id )
        );

        return is_array( $row );
    }

    /**
     * STRICT LOCKING read of one membership row for a decision taken under the lock
     * (R2/R3): the SELECT ... FOR UPDATE makes the row unchangeable for the rest of the
     * caller's transaction, and the identity columns are returned so the caller can
     * prove the row is still the one it decided about.
     *
     * `fetch_all_strict` throws on a failed read, so "unreadable" can never be
     * mistaken for "unchanged"; `null` means the row really is gone.
     *
     * @return array<string, mixed>|null
     */
    public function read_membership_strict( int $membership_id ): ?array {
        $rows = $this->db->fetch_all_strict(
            'SELECT id, clinic_id, wp_user_id, role_key, status, scope_mode FROM ' . $this->db->table( 'cpms_clinic_memberships' )
                . ' WHERE id = %d LIMIT 1 FOR UPDATE',
            array( $membership_id )
        );

        return array() === $rows ? null : $rows[0];
    }

    /**
     * STRICT Location list of one membership (R2): a failed read throws instead of
     * returning an empty list that would read as "no Locations".
     *
     * @return list<int>
     */
    public function location_ids_for_strict( int $membership_id ): array {
        $rows = $this->db->fetch_all_strict(
            'SELECT location_id FROM ' . $this->db->table( 'cpms_membership_locations' )
                . ' WHERE membership_id = %d ORDER BY location_id',
            array( $membership_id )
        );

        return array_map( static fn( array $row ): int => (int) $row['location_id'], $rows );
    }

    public function active_clinic_ids_for_user( int $wp_user_id ): array {
        $rows = $this->db->fetchAll(
            'SELECT clinic_id FROM ' . $this->db->table( 'cpms_clinic_memberships' ) .
            ' WHERE wp_user_id = %d AND status = \'active\' ORDER BY clinic_id',
            [ $wp_user_id ]
        );

        return array_map( static fn( array $r ): int => (int) $r['clinic_id'], is_array( $rows ) ? $rows : [] );
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function insert( array $fields ): bool {
        // Persistence backstop for the central Clinic lifecycle policy: a NEW membership
        // is new demand, so no caller — including the first-practice bootstrap, which
        // writes through this repository directly — can create one for a suspended
        // operational Clinic or for a Clinic whose lifecycle evidence is unverified.
        ClinicLifecyclePolicy::assert_accepts_new_membership( $this->db, (int) ( $fields['clinic_id'] ?? 0 ) );

        $role_key = (string) ( $fields['role_key'] ?? '' );
        if ( ! CustomRolePolicy::is_definable_role_key( $role_key ) ) {
            return $this->db->insert( 'cpms_clinic_memberships', $fields );
        }

        $result = $this->db->transactional(
            function () use ( $fields, $role_key ): bool {
                $this->lock_assignable_definition( (int) ( $fields['clinic_id'] ?? 0 ), $role_key );

                return $this->db->insert( 'cpms_clinic_memberships', $fields );
            }
        );
        self::flush_active_cache();
        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public function update( array $data, array $where ): int {
        if ( array_key_exists( 'status', $data ) && (string) $data['status'] === 'active' ) {
            // Persistence backstop: restoring a membership to 'active' is new demand for
            // the Clinic, so it obeys the same central lifecycle policy as an insert.
            // Suspending is never gated — revoking access must always remain possible.
            ClinicLifecyclePolicy::assert_accepts_new_membership( $this->db, $this->clinic_id_for_write( $where ) );
        }
        if ( ! array_key_exists( 'role_key', $data ) ) {
            $result = $this->db->update( 'cpms_clinic_memberships', $data, $where );
            self::flush_active_cache();
            return $result;
        }
        // A role write must address one durable membership, never a bulk selector.
        $membership_id = (int) ( $where['id'] ?? 0 );
        if ( $membership_id <= 0 ) {
            throw new \InvalidArgumentException( 'role assignment requires an exact membership id' );
        }
        $membership = $this->find_by_id( $membership_id );
        if ( $membership === null ) {
            return 0;
        }
        $clinic_id = (int) $membership['clinic_id'];
        $role_key  = (string) $data['role_key'];

        $result = $this->db->transactional(
            function () use ( $data, $where, $membership_id, $clinic_id, $role_key ): int {
                // Consistent business lock order: destination definition first,
                // then exact membership. Built-in destinations need no definition.
                $this->lock_assignable_definition( $clinic_id, $role_key );
                $current = $this->find_by_id( $membership_id, true );
                if ( $current === null || (int) $current['clinic_id'] !== $clinic_id ) {
                    return 0;
                }

                return $this->db->update( 'cpms_clinic_memberships', $data, $where );
            }
        );
        self::flush_active_cache();
        return $result;
    }

    /**
     * Resolve the Clinic of a membership write for the lifecycle backstop.
     *
     * An explicit clinic_id or an exact membership id is required; anything else resolves
     * to 0 and therefore fails closed inside ClinicLifecyclePolicy (no bulk selector can
     * ever be read as a Clinic).
     *
     * @param array<string, mixed> $where
     */
    private function clinic_id_for_write( array $where ): int {
        $clinic_id = (int) ( $where['clinic_id'] ?? 0 );
        if ( $clinic_id > 0 ) {
            return $clinic_id;
        }

        $membership_id = (int) ( $where['id'] ?? 0 );
        if ( $membership_id > 0 ) {
            $membership = $this->find_by_id( $membership_id );
            if ( $membership !== null ) {
                return (int) $membership['clinic_id'];
            }
        }

        return 0;
    }

    /**
     * Persistence backstop, not authorization. Legacy undefined role labels
     * remain inert; a persisted definition is assignable ONLY when ACTIVE.
     * All public services still establish Clinic authority independently.
     */
    private function lock_assignable_definition( int $clinic_id, string $role_key ): void {
        if ( ! CustomRolePolicy::is_definable_role_key( $role_key ) ) {
            return;
        }
        $definition = ( new CustomRoleRepository( $this->db ) )->definition_for_update( $clinic_id, $role_key );
        if ( $definition !== null && (string) $definition['status'] !== CustomRoleRepository::STATUS_ACTIVE ) {
            throw new \InvalidArgumentException( 'inactive, archived or unknown custom role cannot be assigned' );
        }
    }

    private function require_successful_read(): void {
        if ( $this->db->wpdb()->last_error !== '' ) {
            throw new \RuntimeException( 'membership locking read failed' );
        }
    }

    // ---------------- Capability primitives (metadata فاز ۳) ----------------

    /**
     * @return list<array<string, mixed>>
     */
    public function capabilities_for( int $membership_id, bool $for_update = false ): array {
        $read = $for_update ? 'fetchAllForUpdate' : 'fetchAll';
        $rows = $this->db->$read(
            'SELECT capability, effect FROM ' . $this->db->table( 'cpms_membership_capabilities' ) .
            ' WHERE membership_id = %d ORDER BY capability',
            [ $membership_id ]
        );

        if ( $for_update ) {
            $this->require_successful_read();
        }

        return is_array( $rows ) ? $rows : [];
    }

    public function set_capability( int $membership_id, string $capability, string $effect ): void {
        $this->db->query(
            'INSERT INTO ' . $this->db->table( 'cpms_membership_capabilities' ) .
            ' (membership_id, capability, effect, created_at) VALUES (%d, %s, %s, %s)' .
            ' ON DUPLICATE KEY UPDATE effect = VALUES(effect)',
            [ $membership_id, $capability, $effect, $this->db->nowUtcSql() ]
        );
        self::flush_active_cache();
    }

    public function remove_capability( int $membership_id, string $capability ): void {
        $this->db->delete(
            'cpms_membership_capabilities',
            [
                'membership_id' => $membership_id,
                'capability'    => $capability,
            ]
        );
        self::flush_active_cache();
    }

    // ---------------- Membership↔Location ----------------

    /**
     * شناسهٔ Locationهای تخصیص‌یافته به عضویت.
     *
     * @return list<int>
     */
    public function location_ids_for( int $membership_id ): array {
        $rows = $this->db->fetchAll(
            'SELECT location_id FROM ' . $this->db->table( 'cpms_membership_locations' ) .
            ' WHERE membership_id = %d ORDER BY location_id',
            [ $membership_id ]
        );

        return array_map( static fn( array $r ): int => (int) $r['location_id'], is_array( $rows ) ? $rows : [] );
    }

    public function replace_locations( int $membership_id, array $location_ids ): void {
        $this->db->delete( 'cpms_membership_locations', [ 'membership_id' => $membership_id ] );
        foreach ( array_unique( array_map( 'intval', $location_ids ) ) as $location_id ) {
            $this->db->insert(
                'cpms_membership_locations',
                [
                    'membership_id' => $membership_id,
                    'location_id'   => $location_id,
                ]
            );
        }
        self::flush_active_cache();
    }

    /**
     * (clinic_id, id) برای هر Location درخواستی — مبنای اعتبارسنجی تعلق.
     *
     * @param list<int> $location_ids
     *
     * @return array<int, int> map: location_id => clinic_id
     */
    public function location_clinic_map( array $location_ids ): array {
        if ( $location_ids === [] ) {
            return [];
        }

        $map = [];
        // حداکثر ورودی‌ها محدود است (تخصیص‌های عملیاتی)؛ IN با placeholders ساخته می‌شود.
        $ids          = array_values( array_unique( array_map( 'intval', $location_ids ) ) );
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $rows         = $this->db->fetchAll(
            'SELECT id, clinic_id FROM ' . $this->db->table( 'cpms_locations' ) .
            ' WHERE id IN (' . $placeholders . ')',
            $ids
        );
        foreach ( ( is_array( $rows ) ? $rows : [] ) as $row ) {
            $map[ (int) $row['id'] ] = (int) $row['clinic_id'];
        }

        return $map;
    }

    // ---------------- Clinician↔Location (P2-D1: از طریق عضویت) ----------------

    /**
     * Clinicهایی که کاربرِ متصل به این Clinician در آن‌ها عضویت فعال دارد.
     *
     * @return list<int>
     */
    public function active_clinic_ids_for_clinician( int $clinician_id ): array {
        $rows = $this->db->fetchAll(
            'SELECT m.clinic_id FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m' .
            ' INNER JOIN ' . $this->db->table( 'cpms_clinicians' ) . ' c ON c.wp_user_id = m.wp_user_id' .
            ' WHERE c.id = %d AND m.status = \'active\'',
            [ $clinician_id ]
        );

        return array_map( static fn( array $r ): int => (int) $r['clinic_id'], is_array( $rows ) ? $rows : [] );
    }

    /**
     * Phase 4 — Slice 1: آیا این پزشک (پروفایل clinician) در این Clinic
     * «مشارکت پایدار فعال» دارد؟
     *
     * SoT مشارکت = عضویتِ فعالِ پایدارِ کاربرِ متصل به همان پروفایل. Clinicِ
     * خانهٔ خودِ پروفایل (`clinicians.clinic_id` — مدل هدف «د-۶-۳»: فقط
     * سازگاری/ثبت تاریخی، هرگز مرز مشارکت) به‌عنوان مسیر سازگاری حفظ می‌شود تا
     * رفتار تک‌کلینیکیِ موجود حذف نشود.
     *
     *  - پروفایل غیرفعال/ناموجود ⇒ false.
     *  - Clinicِ غیرِ‌خانه فقط با عضویت ACTIVE همان کاربر ⇒ در غیر این صورت
     *    false (fail-closed؛ بدون fallback به Clinicِ خانه و بدون حدس).
     */
    public function clinician_participates_in( int $clinician_id, int $clinic_id ): bool {
        if ( $clinician_id <= 0 || $clinic_id <= 0 ) {
            return false;
        }

        $row = $this->db->fetchRow(
            'SELECT id, clinic_id, wp_user_id FROM ' . $this->db->table( 'cpms_clinicians' ) .
            ' WHERE id = %d AND is_active = 1 LIMIT 1',
            [ $clinician_id ]
        );
        if ( $row === null ) {
            return false;
        }

        if ( (int) $row['clinic_id'] === $clinic_id ) {
            return true;
        }

        $wp_user_id = (int) ( $row['wp_user_id'] ?? 0 );
        if ( $wp_user_id <= 0 ) {
            return false;
        }

        return $this->find_active( $clinic_id, $wp_user_id ) !== null;
    }

	/**
	 * Stricter than participation, for the own-patient and practising-manager
	 * rules: a membership alone does not make a doctor of another Clinic practise
	 * here. The home Clinic or a Location of this Clinic is needed.
	 */
	public function clinician_practises_in( int $clinician_id, int $clinic_id ): bool {
		if ( ! $this->clinician_participates_in( $clinician_id, $clinic_id ) ) {
			return false;
		}

		return null !== $this->db->fetchRow(
			'SELECT c.id FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c WHERE c.id = %d AND (c.clinic_id = %d OR EXISTS (SELECT 1 FROM '
			. $this->db->table( 'cpms_clinician_locations' ) . ' cl INNER JOIN ' . $this->db->table( 'cpms_locations' ) . ' l ON l.id = cl.location_id'
			. ' WHERE cl.clinician_id = c.id AND l.clinic_id = %d)) LIMIT 1',
			array( $clinician_id, $clinic_id, $clinic_id )
		);
	}

	/** Whether a clinician profile, active or not, is linked to this user. */
	public function has_clinician_profile( int $wp_user_id ): bool {
		return null !== $this->db->fetchRow(
			'SELECT id FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d LIMIT 1',
			array( $wp_user_id )
		);
	}

    /**
     * Eligible clinicians of one (Clinic, Location) — ONE rule for the
     * reception surface and the public booking surface.
     *
     * All conditions must hold: the clinician is active and has a linked
     * WordPress user; a durable assignment row exists for this Location; that
     * Location belongs to THIS Clinic and is active; the clinician's user has
     * an ACTIVE membership in this Clinic, and a location-scoped membership
     * includes this Location.
     *
     * `clinicians.clinic_id` (home Clinic) is deliberately never read. One
     * bounded query; the optional id narrows it to a single selector check.
     * Any non-positive selector answers with an empty list (fail closed).
     *
     * @return list<array{id: int, name: string}>
     */
    public function clinicians_at_location(
        int $clinic_id,
        int $location_id,
        ?int $clinician_id = null,
        int $limit = 100
    ): array {
        if ( $clinic_id <= 0 || $location_id <= 0 ) {
            return [];
        }

        $assigned = $this->db->table( 'cpms_clinician_locations' );
        $places   = $this->db->table( 'cpms_locations' );
        $members  = $this->db->table( 'cpms_clinic_memberships' );
        $scoped   = $this->db->table( 'cpms_membership_locations' );

        $sql = 'SELECT c.id, c.full_name FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c'
            . ' INNER JOIN ' . $assigned
            . ' cl ON cl.clinician_id = c.id AND cl.location_id = %d'
            . ' INNER JOIN ' . $places
            . ' l ON l.id = cl.location_id AND l.clinic_id = %d AND l.is_active = 1'
            . ' INNER JOIN ' . $members
            . ' m ON m.wp_user_id = c.wp_user_id AND m.clinic_id = %d'
            . " AND m.status = 'active'"
            . ' WHERE c.is_active = 1 AND c.wp_user_id > 0'
            . " AND ( m.scope_mode = 'clinic' OR EXISTS ( SELECT 1 FROM " . $scoped
            . ' ml WHERE ml.membership_id = m.id AND ml.location_id = cl.location_id ) )';

        $params = [ $location_id, $clinic_id, $clinic_id ];
        if ( null !== $clinician_id ) {
            $sql     .= ' AND c.id = %d';
            $params[] = $clinician_id;
        }
        $sql     .= ' ORDER BY c.full_name ASC, c.id ASC LIMIT %d';
        $params[] = max( 1, $limit );

        $rows = $this->db->fetchAll( $sql, $params );
        $out  = [];
        foreach ( ( is_array( $rows ) ? $rows : [] ) as $row ) {
            $out[] = [
                'id'   => (int) $row['id'],
                'name' => (string) $row['full_name'],
            ];
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    public function clinician_location_ids( int $clinician_id ): array {
        $rows = $this->db->fetchAll(
            'SELECT location_id FROM ' . $this->db->table( 'cpms_clinician_locations' ) .
            ' WHERE clinician_id = %d ORDER BY is_primary DESC, location_id',
            [ $clinician_id ]
        );

        return array_map( static fn( array $r ): int => (int) $r['location_id'], is_array( $rows ) ? $rows : [] );
    }

    public function primary_clinician_location_id( int $clinician_id ): ?int {
        $value = $this->db->fetchValue(
            'SELECT location_id FROM ' . $this->db->table( 'cpms_clinician_locations' ) .
            ' WHERE clinician_id = %d AND is_primary = 1 LIMIT 1',
            [ $clinician_id ]
        );

        return $value === null ? null : (int) $value;
    }

    /**
     * Add portal-selected Location links without dropping existing assignments.
     *
     * @param list<int> $location_ids
     * @return bool Whether the call changed a clinician-Location link.
     */
    public function add_clinician_locations( int $clinician_id, array $location_ids ): bool {
        if ( $clinician_id <= 0 || $location_ids === [] ) {
            return false;
        }

        $location_ids   = array_values( array_unique( array_map( 'intval', $location_ids ) ) );
        $existing_ids   = $this->clinician_location_ids( $clinician_id );
        $primary_id     = $this->primary_clinician_location_id( $clinician_id );
        $chosen_primary = null !== $primary_id ? $primary_id : (int) ( $location_ids[0] ?? 0 );
        $changed        = false;

        foreach ( $location_ids as $location_id ) {
            if ( $location_id <= 0 ) {
                continue;
            }
            if ( in_array( $location_id, $existing_ids, true ) ) {
                continue;
            }
            $inserted = $this->db->insert(
                'cpms_clinician_locations',
                [
                    'clinician_id' => $clinician_id,
                    'location_id'  => $location_id,
                    'is_primary'   => $location_id === $chosen_primary ? 1 : 0,
                    'created_at'   => $this->db->nowUtcSql(),
                ]
            );
            if ( ! $inserted ) {
                throw new \RuntimeException( 'clinician location insert failed' );
            }
            $changed = true;
        }

        if ( null === $primary_id && $chosen_primary > 0 && in_array( $chosen_primary, $existing_ids, true ) ) {
            $updated = $this->db->update(
                'cpms_clinician_locations',
                [ 'is_primary' => 1 ],
                [ 'clinician_id' => $clinician_id, 'location_id' => $chosen_primary ],
                true
            );
            $changed = $changed || $updated > 0;
        }

        return $changed;
    }

    public function replace_clinician_locations( int $clinician_id, array $location_ids, ?int $primary_location_id ): void {
        $this->db->delete( 'cpms_clinician_locations', [ 'clinician_id' => $clinician_id ] );
        $primary = $primary_location_id !== null ? (int) $primary_location_id : (int) ( $location_ids[0] ?? 0 );
        foreach ( array_unique( array_map( 'intval', $location_ids ) ) as $location_id ) {
            $this->db->insert(
                'cpms_clinician_locations',
                [
                    'clinician_id' => $clinician_id,
                    'location_id'  => $location_id,
                    'is_primary'   => ( $location_id === $primary ) ? 1 : 0,
                    'created_at'   => $this->db->nowUtcSql(),
                ]
            );
        }
    }

    /**
     * Phase 4 — Slice 4: «هویت یکتای فعال» پزشک برای یک کاربر وردپرس —
     * **بدون هیچ فیلتر Clinic**.
     *
     * یکتایی ساختاری از `u_clinician_user` (Migration 0007 — UNIQUE روی
     * `wp_user_id`) می‌آید؛ به همین دلیل اینجا عمداً نه `ORDER BY` هست، نه
     * `LIMIT 1`، نه «ردیف اول»: یک پرس‌وجوی تجمعی همیشه دقیقاً یک ردیف دارد و
     * `COUNT(*) = 1 AND MIN(id) = MAX(id)` همان یکتایی ساختاری را باز-راستی‌آزمایی
     * می‌کند (نقض آن = دادهٔ خراب ⇒ fail-closed، نه انتخاب دلخواه).
     *
     * تفکیک «شکست پرس‌وجو» از «نبودِ مشروع»:
     *  - `COUNT(*)` همیشه یک ردیف برمی‌گرداند ⇒ `fetchRow() === null` فقط و فقط
     *    یعنی خودِ پرس‌وجو شکست خورده است ⇒ `RuntimeException` (همان کنوانسیون
     *    این Repository). هرگز به «پزشک ندارد» تفسیر نمی‌شود (صف خالیِ بی‌صدا
     *    جای خطای پایگاه داده نمی‌نشیند).
     *  - `n = 0` ⇒ نبودِ مشروع (بدون ردیف، یا ردیف غیرفعال) ⇒ null.
     *
     * `clinicians.clinic_id` اینجا عمداً خوانده نمی‌شود: Clinic خانه فقط دادهٔ
     * سازگاری/ثبت تاریخی است و هرگز مرز مشارکت یا دامنه نیست (SoT = عضویت فعال).
     *
     * @throws \RuntimeException شکست پرس‌وجو یا نقض یکتایی ساختاری
     */
    public function active_clinician_id_for_wp_user( int $wp_user_id ): ?int {
        if ( $wp_user_id <= 0 ) {
            return null;
        }

        $row = $this->db->fetchRow(
            'SELECT COUNT(*) AS n, MIN(id) AS min_id, MAX(id) AS max_id' .
            ' FROM ' . $this->db->table( 'cpms_clinicians' ) .
            ' WHERE wp_user_id = %d AND is_active = 1',
            [ $wp_user_id ]
        );
        if ( $row === null ) {
            throw new \RuntimeException(
                'active_clinician_id_for_wp_user query failed for wp_user_id=' . $wp_user_id
            );
        }

        if ( (int) ( $row['n'] ?? 0 ) === 0 ) {
            return null;
        }

        $min = (int) ( $row['min_id'] ?? 0 );
        $max = (int) ( $row['max_id'] ?? 0 );
        if ( (int) ( $row['n'] ?? 0 ) !== 1 || $min <= 0 || $min !== $max ) {
            throw new \RuntimeException(
                'u_clinician_user uniqueness violated for wp_user_id=' . $wp_user_id .
                ' (active clinician rows=' . (int) ( $row['n'] ?? 0 ) . ')'
            );
        }

        return $max;
    }

    /**
     * wp_user_id متصل به Clinician (u_clinician_user — پروفایل یکتا).
     */
    public function clinician_wp_user_id( int $clinician_id ): ?int {
        $value = $this->db->fetchValue(
            'SELECT wp_user_id FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE id = %d',
            [ $clinician_id ]
        );

        return $value === null ? null : (int) $value;
    }
}
