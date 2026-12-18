<?php
/**
 * Phase 10 — Shared operational Staff Portal shell (canonical container).
 *
 * Owner-approved three-environment architecture:
 *   A. Patient Portal                    — separate environment, untouched here.
 *   B. WordPress Admin / CPMS management — remains in wp-admin, untouched here.
 *   C. Shared operational Staff Portal   — ONE canonical container (this class).
 *
 * A shared portal does NOT mean shared permissions. This class only decides
 * which DELIVERED operational modules are visible; every operation remains
 * authorized server-side (nonce + capability + Clinic membership + trusted
 * Clinic + trusted Location + object ownership) by the existing REST layer.
 *
 * Same WordPress-native mechanism as the Patient and Doctor portals:
 * plugin-owned Page + `template_include` interception + plugin-owned
 * standalone full-document template. No rewrite framework, no SPA router,
 * no frontend build system, no parallel authentication backend.
 *
 * Rendering model (owner decision, docs/decisions/2026-09-24-phase10-doctor-portal-owner-authorization.md §7): HYBRID, not a full SPA.
 * The shell, navigation and main page structure are server-rendered; the
 * delivered daily operational interactions keep using REST/AJAX.
 *
 * @package ClinicCore
 */

declare(strict_types=1);

namespace ClinicCore\Frontend;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_Post;

/**
 * Canonical shared Staff Portal entry + shell.
 */
final class StaffPortalShell {

	/**
	 * CPMS-owned canonical Page slug (Plain + Pretty permalinks via WordPress core).
	 */
	public const PAGE_SLUG = 'cpms-staff-portal';

	/**
	 * Option storing the published Page id (a selector only, never authority).
	 */
	public const PAGE_OPTION = 'cpms_staff_portal_page_id';

	/**
	 * Plugin-owned standalone shell template.
	 */
	public const TEMPLATE_REL = 'templates/staff-portal-shell.php';

	/**
	 * Delivered doctor operational module, mounted in embed mode so that its
	 * markup, data-role contracts and REST/AJAX behaviour stay identical to the
	 * legacy Doctor Portal entry.
	 */
	public const MODULE_TEMPLATE_REL = 'templates/doctor-portal-shell.php';

	/**
	 * Phase 11 Slice 1 — delivered reception operational module (Arrival Board),
	 * mounted in embed mode inside the same canonical shared Staff Portal shell.
	 */
	public const MODULE_RECEPTION = 'reception';

	/** Phase 12 Slice 1 — read-only awaiting-payment Finance board. */
	public const MODULE_FINANCE = 'finance';

	/** Plugin-owned Finance module template (embed mode). */
	public const FINANCE_TEMPLATE_REL = 'templates/staff-finance-board.php';

	/**
	 * Existing read authority required by the Finance board, all in one Clinic.
	 *
	 * Owner delivery (2026-10-20): the board is the ACCOUNTANT surface, so queue
	 * read is NOT part of this boundary. The built-in accountant preset
	 * (finance/invoice read + reports + export) therefore opens the board on its
	 * own authority, while Queue-derived modules keep their own queue
	 * capabilities. Nothing widens: every capability is still evaluated inside
	 * ONE ACTIVE Clinic by the scoped engine, with explicit DENY winning.
	 */
	public const FINANCE_MODULE_CAPS = array(
		RolesAndCapabilities::FINANCE_READ,
		RolesAndCapabilities::INVOICE_READ,
	);

	/** Phase 14 Slice 1 — read-only Average Waiting report for one explicit date. */
	public const MODULE_REPORTS = 'reports';

	/** Iran V1 — internal Doctor/Receptionist messaging (Clinic-scoped). */
	public const MODULE_MESSAGES = 'messages';

	/**
	 * R1 (1.0, owner decision): staff messaging is hidden for the 1.0 line.
	 *
	 * ONE switch for the whole feature — the menu entry, module selection/mount and
	 * the four MessagingController REST routes. `false` keeps the routes
	 * unregistered (WordPress answers rest_no_route) and the module unselectable for
	 * every role, administrator included. Flipping it to `true` restores the full
	 * line; service, tables, migrations, data and shared capabilities are untouched.
	 */
	public const STAFF_MESSAGING_AVAILABLE = false;

	/** Iran V1 — doctor consultation fee + draft treatment charges. */
	public const MODULE_PRICING = 'pricing';

	/** Plugin-owned messaging module template (embed mode). */
	public const MESSAGES_TEMPLATE_REL = 'templates/staff-messages.php';

	/** Plugin-owned pricing module template (embed mode). */
	public const PRICING_TEMPLATE_REL = 'templates/staff-pricing.php';

	/** The messaging module relies on existing class-specific scoped capabilities. */
	/**
	 * Existing capabilities the pricing module relies on. The doctor identity
	 * is additionally derived from a durable clinician profile by the service.
	 *
	 * @var list<string>
	 */
	public const PRICING_MODULE_CAPS = array(
		RolesAndCapabilities::INVOICE_READ,
		RolesAndCapabilities::INVOICE_CREATE,
		RolesAndCapabilities::CONSULT_COMPLETE,
	);

    /**
     * B1 — staff entry to the pricing module: the Invoice read/write pair.
     *
     * @var list<string>
     */
    public const PRICING_STAFF_CAPS = array(
        RolesAndCapabilities::INVOICE_READ,
        RolesAndCapabilities::INVOICE_CREATE,
    );

	/** Plugin-owned Reports module template (embed mode). */
	public const REPORTS_TEMPLATE_REL = 'templates/staff-reports-avg-waiting.php';

	/** Existing read authority required by the Reports module (no new capability). */
	public const REPORTS_MODULE_CAPS = array(
		RolesAndCapabilities::REPORT_READ,
	);

	/**
	 * Plugin-owned reception module template (embed mode).
	 */
	public const RECEPTION_TEMPLATE_REL = 'templates/staff-reception.php';

	/**
	 * Read-only URL query parameter selecting the mounted module. A selector
	 * only: it never grants authority, and ineligible values fall back to the
	 * default eligible module.
	 */
	public const MODULE_PARAM = 'cpms-module';

	/**
	 * Reused doctor stylesheet handle (no duplicated bundle).
	 */
	public const DOCTOR_CSS_HANDLE = DoctorPortalShell::CSS_HANDLE;

	/**
	 * Reused doctor script handle (no duplicated bundle).
	 */
	public const DOCTOR_JS_HANDLE = DoctorPortalShell::JS_HANDLE;

	/**
	 * Persian/Jalali date UX handle. The SAME local, network-free bundle that
	 * CpmsAssets registers for CPMS admin screens; shared here so real
	 * calendar-date inputs on every portal module get the Shamsi entry field
	 * and popup calendar too.
	 */
	public const JALALI_HANDLE = 'cpms-jalali-date';

	/**
	 * The doctor operational module. Future modules are added only after their
	 * own product work; no placeholder is registered.
	 */
	public const MODULE_DOCTOR = 'doctor';

	/**
	 * Existing capabilities the delivered doctor clinical module relies on.
	 * No new capability is introduced merely for the shared shell to exist.
	 *
	 * @var list<string>
	 */
	public const DOCTOR_MODULE_CAPS = array(
		RolesAndCapabilities::QUEUE_READ,
		RolesAndCapabilities::MEDICAL_READ,
	);

	/**
	 * Existing capabilities the delivered reception module relies on: queue
	 * reads for the board plus the established check-in/enqueue arrival
	 * transitions. No new capability is introduced for reception.
	 *
	 * @var list<string>
	 */
	public const RECEPTION_MODULE_CAPS = array(
		RolesAndCapabilities::QUEUE_READ,
		RolesAndCapabilities::QUEUE_CHECKIN,
		RolesAndCapabilities::QUEUE_ADVANCE,
	);

	/**
	 * Register WordPress hooks.
	 */
	public static function register(): void {
		PortalLogin::register();
		add_action( 'init', array( self::class, 'ensure_portal_page' ), 21 );
		add_filter( 'template_include', array( self::class, 'filter_template_include' ), 99 );
		add_filter( 'show_admin_bar', array( self::class, 'hide_admin_bar_on_portal' ), 20 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_for_portal' ), 21 );
		add_action( 'template_redirect', array( self::class, 'send_private_cache_headers' ), 0 );
	}

	/**
	 * Ensure a published CPMS-owned Page exists and is recorded. Idempotent.
	 */
	public static function ensure_portal_page(): int {
		if ( \ClinicCore\Application\Backup\RestoreBarrierGate::blocked() ) {
			return 0;
		}

		$existing = (int) get_option( self::PAGE_OPTION, 0 );
		if ( $existing > 0 ) {
			$post = get_post( $existing );
			if ( $post instanceof WP_Post && 'page' === $post->post_type && 'publish' === $post->post_status ) {
				return $existing;
			}
		}

		$by_slug = get_page_by_path( self::PAGE_SLUG );
		if ( $by_slug instanceof WP_Post && 'page' === $by_slug->post_type && 'publish' === $by_slug->post_status ) {
			update_option( self::PAGE_OPTION, (int) $by_slug->ID, false );
			return (int) $by_slug->ID;
		}

		$author = get_current_user_id();
		if ( $author <= 0 ) {
			$admins = get_users(
				array(
					'role'   => 'administrator',
					'number' => 1,
					'fields' => 'ID',
				)
			);
			$author = isset( $admins[0] ) ? (int) $admins[0] : 0;
		}

		$inserted = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'پورتال کارکنان',
				'post_name'    => self::PAGE_SLUG,
				'post_content' => '',
				'post_author'  => max( 1, $author ),
				// F3: نشانگر صفحهٔ ساخته‌شده — معادل DeleteTargets::PAGE_CREATED_META؛ فقط شاخهٔ ساخت می‌نویسد.
				'meta_input'   => ['cpms_created_page' => '1'],
			),
			true
		);
		if ( is_wp_error( $inserted ) ) {
			return 0;
		}
		$page_id = (int) $inserted;
		if ( $page_id <= 0 ) {
			return 0;
		}
		update_option( self::PAGE_OPTION, $page_id, false );

		return $page_id;
	}

	/**
	 * Absolute canonical frontend Staff Portal URL (never under /wp-admin/).
	 */
	public static function portal_url(): string {
		$page_id = self::ensure_portal_page();
		if ( $page_id <= 0 ) {
			return home_url( '/' );
		}
		$url = get_permalink( $page_id );
		if ( ! is_string( $url ) || '' === $url ) {
			return home_url( '/?page_id=' . $page_id );
		}
		return $url;
	}

	/**
	 * Whether the main query is the canonical Staff Portal page.
	 */
	public static function is_portal_request(): bool {
		if ( is_admin() ) {
			return false;
		}
		$page_id = (int) get_option( self::PAGE_OPTION, 0 );
		if ( $page_id > 0 && is_page( $page_id ) ) {
			return true;
		}
		return is_page( self::PAGE_SLUG );
	}

	/**
	 * Intercept template_include only on the Staff Portal page.
	 *
	 * @param string $template Template chosen by WordPress/Theme.
	 */
	public static function filter_template_include( string $template ): string {
		if ( ! self::is_portal_request() ) {
			return $template;
		}
		$owned = self::template_path();
		if ( ! is_readable( $owned ) ) {
			return $template;
		}
		return $owned;
	}

	/**
	 * Absolute path of the plugin-owned shell template.
	 */
	public static function template_path(): string {
		return self::plugin_dir() . '/' . self::TEMPLATE_REL;
	}

	/**
	 * Absolute path of the mounted doctor module template.
	 */
	public static function module_template_path(): string {
		return self::plugin_dir() . '/' . self::MODULE_TEMPLATE_REL;
	}

	/**
	 * Absolute path of the mounted reception module template.
	 */
	public static function reception_module_template_path(): string {
		return self::plugin_dir() . '/' . self::RECEPTION_TEMPLATE_REL;
	}

	/** Absolute path of the mounted read-only Reports module template. */
	public static function reports_module_template_path(): string {
		return self::plugin_dir() . '/' . self::REPORTS_TEMPLATE_REL;
	}

	/** Absolute path of the mounted read-only Finance module template. */
	public static function finance_module_template_path(): string {
		return self::plugin_dir() . '/' . self::FINANCE_TEMPLATE_REL;
	}

	/** Absolute path of the mounted Messaging module template (Iran V1). */
	public static function messages_module_template_path(): string {
		return self::plugin_dir() . '/' . self::MESSAGES_TEMPLATE_REL;
	}

	/** Absolute path of the mounted Pricing module template (Iran V1). */
	public static function pricing_module_template_path(): string {
		return self::plugin_dir() . '/' . self::PRICING_TEMPLATE_REL;
	}

	/**
	 * Suppress the admin bar on the operational surface.
	 *
	 * @param bool $show Current admin bar visibility.
	 */
	public static function hide_admin_bar_on_portal( bool $show ): bool {
		if ( self::is_portal_request() ) {
			return false;
		}
		return $show;
	}

	/**
	 * Authenticated operational documents are private and never public-cacheable.
	 */
	public static function send_private_cache_headers(): void {
		if ( ! self::is_portal_request() ) {
			return;
		}
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
	}

	/**
	 * Register the reused doctor handles (idempotent; no new bundle). Frontend
	 * registration on every request is already owned by DoctorPortalShell; this
	 * is only called explicitly by the shell template.
	 */
	public static function register_handles(): void {
		DoctorPortalShell::register_handles();
	}

	/** Shared Persian UI text helper (`window.CpmsText`). */
	public const UI_TEXT_HANDLE = 'cpms-ui-text';

	/** Shared in-page confirm/prompt dialog (`window.CpmsDialog`). */
	public const DIALOG_HANDLE = 'cpms-dialog';

	/** Shared deterministic money formatter (`window.CpmsMoney`). */
	public const MONEY_HANDLE = 'cpms-money';

	/**
	 * Register the shared Persian UI helpers. Both are pure local assets
	 * (no network, no build step) and are loaded in the HEAD so inline
	 * module scripts can rely on them at parse time.
	 */
	public static function register_ui_handles(): void {
		$base = defined( 'CPMS_PLUGIN_URL' ) && '' !== CPMS_PLUGIN_URL
			? rtrim( (string) CPMS_PLUGIN_URL, '/' )
			: '';
		if ( '' === $base ) {
			return;
		}
		$version = defined( 'CPMS_VERSION' ) ? (string) CPMS_VERSION : 'dev';
		if ( ! wp_script_is( self::UI_TEXT_HANDLE, 'registered' ) ) {
			wp_register_script( self::UI_TEXT_HANDLE, $base . '/assets/js/cpms-ui-text.js', [], $version, false );
		}
		if ( ! wp_script_is( self::DIALOG_HANDLE, 'registered' ) ) {
			wp_register_script( self::DIALOG_HANDLE, $base . '/assets/js/cpms-dialog.js', [ self::UI_TEXT_HANDLE ], $version, false );
		}
		if ( ! wp_script_is( self::MONEY_HANDLE, 'registered' ) ) {
			wp_register_script(
				self::MONEY_HANDLE,
				$base . '/assets/js/cpms-money.js',
				[],
				$version,
				false
			);
		}
	}

	/**
	 * Register the local, network-free Jalali date UX bundle (idempotent).
	 * Same file/handle as the CPMS admin asset registration.
	 */
	public static function register_jalali_handles(): void {
		$base = defined( 'CPMS_PLUGIN_URL' ) && '' !== CPMS_PLUGIN_URL
			? rtrim( (string) CPMS_PLUGIN_URL, '/' )
			: '';
		if ( '' === $base ) {
			return;
		}
		$version = defined( 'CPMS_VERSION' ) ? (string) CPMS_VERSION : 'dev';
		if ( ! wp_style_is( self::JALALI_HANDLE, 'registered' ) ) {
			wp_register_style( self::JALALI_HANDLE, $base . '/assets/css/cpms-jalali-date.css', [], $version );
		}
		if ( ! wp_script_is( self::JALALI_HANDLE, 'registered' ) ) {
			wp_register_script( self::JALALI_HANDLE, $base . '/assets/js/cpms-jalali-date.js', [], $version, true );
		}
	}

	/**
	 * Whether the given Staff Portal module renders a real `input[type="date"]`.
	 *
	 * @param string|null $module_id Selected Staff Portal module id.
	 */
	public static function date_input_module( ?string $module_id ): bool {
		return in_array(
			$module_id,
			[
				self::MODULE_DOCTOR,
				self::MODULE_RECEPTION,
				self::MODULE_FINANCE,
				self::MODULE_REPORTS,
			],
			true
		);
	}

	/**
	 * Conditional assets: the Jalali date UX is loaded only for modules that
	 * render a date input; the doctor stylesheet/script only for doctor.
	 */
	public static function enqueue_for_portal(): void {
		if ( ! self::is_portal_request() ) {
			return;
		}
		$active_module = self::select_module( (int) get_current_user_id() );
		// Persian/Jalali date UX for real calendar-date inputs on the
		// reception/finance/reports/doctor modules (Owner B).
		if ( self::date_input_module( $active_module ) ) {
			self::register_jalali_handles();
			wp_enqueue_style( self::JALALI_HANDLE );
			wp_enqueue_script( self::JALALI_HANDLE );
		}
		// Shared Persian UI text + in-page confirm/prompt dialog for EVERY
		// mounted module. HEAD (not footer): the module templates' inline
		// scripts call these helpers while they initialise.
		self::register_ui_handles();
		wp_enqueue_script( self::UI_TEXT_HANDLE );
		wp_enqueue_script( self::DIALOG_HANDLE );
		// Deterministic Persian money display for every money-bearing module
		// (pricing + finance). HEAD: the module templates format while parsing.
		wp_enqueue_script( self::MONEY_HANDLE );
		if ( self::MODULE_DOCTOR !== $active_module ) {
			return;
		}
		self::register_handles();
		DoctorPortalShell::register_handwriting_assets();
		wp_enqueue_style( self::DOCTOR_CSS_HANDLE );
		wp_enqueue_style( DoctorPortalShell::HANDWRITING_HANDLE );
		wp_enqueue_script( self::DOCTOR_JS_HANDLE );
		wp_enqueue_script( DoctorPortalShell::HANDWRITING_HANDLE );
	}

	/**
	 * Delivered operational modules. An entry here is a product claim, not a
	 * placeholder: undelivered future modules are deliberately absent.
	 *
	 * @return list<array{id: string, title: string}>
	 */
	public static function registered_modules(): array {
		$modules = array(
			array(
				'id'    => self::MODULE_DOCTOR,
				'title' => 'امروز پزشک — صف زنده',
			),
			array(
				'id'    => self::MODULE_RECEPTION,
				'title' => 'پذیرش — نوبت‌های امروز',
			),
			array(
				'id'    => self::MODULE_FINANCE,
				'title' => 'مالی — در انتظار پرداخت',
			),
			array(
				'id'    => self::MODULE_REPORTS,
				'title' => 'گزارش — میانگین زمان انتظار',
			),
		);

		// R1 (1.0): the messaging entry is registered only while the switch is on,
		// so the menu never offers a module the 1.0 line hides.
		if ( self::STAFF_MESSAGING_AVAILABLE ) {
			$modules[] = array(
				'id'    => self::MODULE_MESSAGES,
				'title' => 'پیامهای داخلی',
			);
		}

		// Iran V1 modules are APPENDED: the established doctor/reception/finance
		// default module order and deep links stay unchanged.
		$modules[] = array(
			'id'    => self::MODULE_PRICING,
			'title' => 'تعرفه و خدمات ویزیت',
		);

		return $modules;
	}

	/**
	 * Read-only view selector from the URL query. Never authoritative: the
	 * value only picks among modules the actor is already eligible for, and
	 * anything unknown falls back to the default eligible module.
	 *
	 * @return string Requested module id, or '' when none/unknown.
	 */
	public static function requested_module(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selector, no state change.
		$raw = isset( $_GET[ self::MODULE_PARAM ] ) ? sanitize_key( (string) wp_unslash( $_GET[ self::MODULE_PARAM ] ) ) : '';
		// R1 (1.0): a hidden module must behave exactly like an unknown module.
		if ( ! self::STAFF_MESSAGING_AVAILABLE && self::MODULE_MESSAGES === $raw ) {
			return '';
		}
		if ( in_array( $raw, array( self::MODULE_DOCTOR, self::MODULE_RECEPTION, self::MODULE_FINANCE, self::MODULE_REPORTS, self::MODULE_MESSAGES, self::MODULE_PRICING ), true ) ) {
			return $raw;
		}
		return '';
	}

	/**
	 * The module mounted for this request: a validated eligible request, else
	 * the DEFAULT first eligible module in registered order (doctor first, so
	 * the established doctor journey is byte-compatible). Null when nothing is
	 * eligible.
	 *
	 * @param int $user_id WordPress user id.
	 * @return string|null
	 */
	public static function select_module( int $user_id ): ?string {
		$eligible_ids = array_column( self::eligible_modules( $user_id ), 'id' );
		$requested    = self::requested_module();
		if ( '' !== $requested && in_array( $requested, $eligible_ids, true ) ) {
			return $requested;
		}
		if ( array() === $eligible_ids ) {
			return null;
		}
		return (string) $eligible_ids[0];
	}

	/**
	 * Modules the actor may SEE, derived from existing authorization truth.
	 * Visibility only; it never grants authority.
	 *
	 * @param int $user_id WordPress user id.
	 * @return list<array{id: string, title: string}>
	 */
	public static function eligible_modules( int $user_id ): array {
		$eligible = array();
		foreach ( self::registered_modules() as $module ) {
			if ( self::module_eligible( $module['id'], $user_id ) ) {
				$eligible[] = $module;
			}
		}
		return $eligible;
	}

	/**
	 * Fail closed for anything that is not a delivered module.
	 *
	 * @param string $module_id Module identifier.
	 * @param int    $user_id   WordPress user id.
	 */
	public static function module_eligible( string $module_id, int $user_id ): bool {
		if ( self::MODULE_DOCTOR === $module_id ) {
			return self::doctor_module_eligible( $user_id );
		}
		if ( self::MODULE_RECEPTION === $module_id ) {
			return self::reception_module_eligible( $user_id );
		}
		if ( self::MODULE_FINANCE === $module_id ) {
			return self::finance_module_eligible( $user_id );
		}
		if ( self::MODULE_REPORTS === $module_id ) {
			return self::reports_module_eligible( $user_id );
		}
		if ( self::MODULE_MESSAGES === $module_id ) {
			return self::messages_module_eligible( $user_id );
		}
		if ( self::MODULE_PRICING === $module_id ) {
			return self::pricing_module_eligible( $user_id );
		}
		return false;
	}

	/**
	 * Messaging module visibility from active CPMS membership capabilities.
	 * Finance staff do not need clinical visit-read permission merely to use
	 * private, unlinked staff messaging. Every REST request re-authorizes.
	 */
	public static function messages_module_eligible( int $user_id ): bool {
		// R1 (1.0): one switch decides visibility for every role, administrator
		// included; the capability rule below stays intact for the day it is flipped.
		return self::STAFF_MESSAGING_AVAILABLE && self::messages_capability_eligible( $user_id );
	}

	/**
	 * The pre-R1 capability rule for the messaging module, unchanged and still
	 * exercised, but reachable only while `STAFF_MESSAGING_AVAILABLE` is true.
	 */
	private static function messages_capability_eligible( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( false === $user || ! $user->exists() ) {
			return false;
		}
		$auth = App::authorization_service();
		foreach ( App::membership_service()->active_clinic_ids_for_user( $user_id ) as $clinic_id ) {
			$clinic_id = (int) $clinic_id;
			if (
				$auth->can( $user_id, $clinic_id, RolesAndCapabilities::CONSULT_COMPLETE )
				|| $auth->can( $user_id, $clinic_id, RolesAndCapabilities::QUEUE_CHECKIN )
				|| (
					$auth->can( $user_id, $clinic_id, RolesAndCapabilities::FINANCE_READ )
					&& (
						$auth->can( $user_id, $clinic_id, RolesAndCapabilities::PAYMENT_CREATE )
						|| $auth->can( $user_id, $clinic_id, RolesAndCapabilities::INVOICE_CREATE )
					)
				)
			) {
				return true;
			}
		}
		return false;
	}

    /**
     * Pricing module VISIBILITY (Iran V1). A doctor needs a durable active
     * clinician profile participating in an ACTIVE Clinic plus the module
     * capabilities in that SAME Clinic; the REST service re-derives ownership.
     *
     * B1 — a staff actor (no clinician profile) qualifies with the Invoice
     * read/write pair in an ACTIVE Clinic where at least one clinician is
     * assigned at a Location his own membership may use. Visibility only: the
     * service re-checks the same pair on each call.
     */
    public static function pricing_module_eligible( int $user_id ): bool {
        if ( $user_id <= 0 ) {
            return false;
        }
        $user = get_userdata( $user_id );
        if ( false === $user || ! $user->exists() ) {
            return false;
        }
        $clinicians  = new \ClinicCore\Infrastructure\Repository\ClinicianRepository( App::db() );
        $clinician   = $clinicians->find_by_wp_user( $user_id );
        $own_clinic  = null !== $clinician && 1 === (int) ( $clinician['is_active'] ?? 0 );
        $memberships = new \ClinicCore\Infrastructure\Repository\MembershipRepository( App::db() );
        $auth        = App::authorization_service();
        foreach ( App::membership_service()->active_clinic_ids_for_user( $user_id ) as $clinic_id ) {
            $clinic_id = (int) $clinic_id;
            if ( ! self::clinic_is_operational( $clinic_id ) ) {
                continue;
            }
            if ( $own_clinic ) {
                if ( ! $memberships->clinician_participates_in( (int) $clinician['id'], $clinic_id ) ) {
                    continue;
                }
                if ( self::clinic_grants_all( $auth, $user_id, $clinic_id, self::PRICING_MODULE_CAPS ) ) {
                    return true;
                }
                continue;
            }
            if ( ! self::clinic_grants_all( $auth, $user_id, $clinic_id, self::PRICING_STAFF_CAPS ) ) {
                continue;
            }
            if ( self::pricing_staff_has_assignment( $memberships, $clinic_id, $user_id ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * B1 — does this staff actor see a clinician assigned at an ACTIVE Location
     * of the Clinic that his own membership may use?
     */
    private static function pricing_staff_has_assignment( $memberships, int $clinic_id, int $user_id ): bool {
        $membership = $memberships->find_active( $clinic_id, $user_id );
        if ( null === $membership ) {
            return false;
        }
        $granted = null;
        if ( 'location' === (string) ( $membership['scope_mode'] ?? 'clinic' ) ) {
            $granted = array_map( 'intval', $memberships->location_ids_for( (int) $membership['id'] ) );
        }
        $locations = new \ClinicCore\Infrastructure\Repository\LocationRepository( App::db() );
        foreach ( $locations->listForClinic( $clinic_id ) as $row ) {
            $location_id = (int) ( $row['id'] ?? 0 );
            if ( $location_id <= 0 || 1 !== (int) ( $row['is_active'] ?? 0 ) ) {
                continue;
            }
            if ( null !== $granted && ! in_array( $location_id, $granted, true ) ) {
                continue;
            }
            if ( array() !== $memberships->clinicians_at_location( $clinic_id, $location_id, null, 1 ) ) {
                return true;
            }
        }

        return false;
    }

	/**
	 * Doctor clinical module VISIBILITY. Mirrors the delivered Doctor Portal
	 * boundary (perm_doctor) and never widens it.
	 *
	 * ROLE, CAPABILITY, CLINIC MEMBERSHIP and LOCATION stay separate:
	 *   - WP role: the doctor module is doctor-specific (no generic clinical module).
	 *   - clinician identity: server-derived active clinician row, never client input.
	 *   - membership: an ACTIVE Clinic membership is required; suspended or none hides it.
	 *   - capability: ALL module capabilities must be effective inside the SAME
	 *     Clinic via AuthorizationService (explicit deny, then grant, then preset).
	 *     Evaluated per Clinic and never unioned across Clinics.
	 *   - Location: not decided here; the module keeps its merged 0/1/N policy.
	 *
	 * A page request carries no trusted Clinic, so this only answers whether at
	 * least one ACTIVE Clinic lets this doctor use the module. With several
	 * Clinics the module still requires explicit trusted Clinic selection
	 * before any Clinic data is read, and every REST call re-authorizes.
	 *
	 * @param int $user_id WordPress user id.
	 */
	public static function doctor_module_eligible( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( false === $user || ! $user->exists() ) {
			return false;
		}
		// Identity only: an ACTIVE clinician profile. The WordPress business role
		// is not an entry requirement (WordPress-independent business access); the
		// per-Clinic capability check below is unchanged and still decides.
		if ( ! DoctorPortalShell::isDoctorUser( $user ) ) {
			return false;
		}

		$auth = App::authorization_service();
		foreach ( App::membership_service()->active_clinic_ids_for_user( $user_id ) as $clinic_id ) {
			if ( self::clinic_grants_all( $auth, $user_id, (int) $clinic_id, self::DOCTOR_MODULE_CAPS ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reception module VISIBILITY (Phase 11 Slice 1). Mirrors the delivered
	 * reception REST boundary and never widens it. This strict contract lives
	 * ONLY here and on the new portal boundary; legacy wp-admin Secretary
	 * Queue semantics are untouched.
	 *
	 * ROLE, CAPABILITY and CLINIC MEMBERSHIP stay separate:
	 *   - WP role: the reception module is secretary-specific.
	 *   - membership: an ACTIVE Clinic membership is required.
	 *   - capability: ALL module capabilities must be effective inside the SAME
	 *     Clinic via AuthorizationService (explicit deny, then grant, then preset).
	 *   - Location: not decided here; the module keeps the 0/1/N policy per call.
	 *
	 * @param int $user_id WordPress user id.
	 */
	public static function reception_module_eligible( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( false === $user || ! $user->exists() ) {
			return false;
		}
		// Identity/visibility only: an ACTIVE membership whose scoped capabilities
		// open the reception module. The WordPress business role is not required
		// (WordPress-independent business access); the scoped capability check
		// below still decides, and every REST call re-authorizes.

		$auth = App::authorization_service();
		foreach ( App::membership_service()->active_clinic_ids_for_user( $user_id ) as $clinic_id ) {
			// Separation of duties is CPMS data: the REST boundary requires a
			// durable SECRETARY membership of the Clinic, so the shell must not
			// offer the module to anyone else (e.g. a manager holding the same
			// queue capabilities), and a suspended Clinic/Organization is never
			// operational.
			$membership = App::membership_service()->membership_for( (int) $clinic_id, $user_id );
			if ( null === $membership || RolesAndCapabilities::ROLE_SECRETARY !== (string) ( $membership['role_key'] ?? '' ) ) {
				continue;
			}
			if ( ! self::clinic_is_operational( (int) $clinic_id ) ) {
				continue;
			}
			if ( self::clinic_grants_all( $auth, $user_id, (int) $clinic_id, self::RECEPTION_MODULE_CAPS ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Active Organization + non-suspended Clinic (lifecycle parity with the
	 * trusted-scope boundaries). Fails closed on an unreadable row.
	 */
	public static function clinic_is_operational( int $clinic_id ): bool {
		if ( $clinic_id <= 0 ) {
			return false;
		}
		$row = App::db()->fetchRow(
			'SELECT c.status AS clinic_status, o.status AS organization_status'
			. ' FROM ' . App::db()->table( 'cpms_clinics' ) . ' c'
			. ' INNER JOIN ' . App::db()->table( 'cpms_organizations' ) . ' o ON o.id = c.organization_id'
			. ' WHERE c.id = %d LIMIT 1',
			[ $clinic_id ]
		);
		if ( null === $row ) {
			return false;
		}
		return 'active' === (string) ( $row['organization_status'] ?? '' )
			&& 'active' === (string) ( $row['clinic_status'] ?? '' );
	}

	/**
	 * Finance board visibility is derived from the existing Clinic-scoped
	 * finance + invoice + queue read authority. ALL module capabilities must be
	 * effective inside the SAME ACTIVE Clinic via AuthorizationService (explicit
	 * deny, then grant, then preset — the deny precedence is the engine's, not a
	 * local rule). Membership alone is never sufficient; no role or capability is
	 * introduced here.
	 *
	 * The WordPress-GLOBAL capability check is deliberately NOT part of this
	 * decision: a Clinic-local custom role is durable membership data, so a
	 * WP-global `has_cap()` can never recognize it and would hide the module from
	 * legitimate staff. Removing it widens nothing — the scoped engine below still
	 * requires every read capability in one Clinic, an ACTIVE membership, and
	 * answers false for a WP-global-only actor (no membership) and for the
	 * built-in presets that lack a read capability.
	 *
	 * A page request carries no trusted Clinic, so this only answers whether at
	 * least one ACTIVE Clinic grants the read capabilities. The module keeps
	 * requiring explicit trusted Clinic selection before any Clinic data is read,
	 * and every REST call re-authorizes (see the finance context route).
	 *
	 * @param int $user_id WordPress user id.
	 */
	public static function finance_module_eligible( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( false === $user || ! $user->exists() ) {
			return false;
		}

		$auth = App::authorization_service();
		foreach ( App::membership_service()->active_clinic_ids_for_user( $user_id ) as $clinic_id ) {
			if ( self::clinic_grants_all( $auth, $user_id, (int) $clinic_id, self::FINANCE_MODULE_CAPS ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reports module visibility (Phase 14 Slice 1): the existing global
	 * `cpms_report_read` capability AND at least one ACTIVE Clinic membership
	 * that grants it (see {@see self::reports_eligible_clinics()}). Membership
	 * alone is never sufficient; no role or capability is added. Visibility
	 * only — the REST report route re-authorizes every request and decides the
	 * trusted Clinic and own-vs-Clinic scope.
	 *
	 * @param int $user_id WordPress user id.
	 */
	public static function reports_module_eligible( int $user_id ): bool {
		return array() !== self::reports_eligible_clinics( $user_id );
	}

	/**
	 * Clinics the actor may select for the Reports module, in stable id order.
	 *
	 * Eligible = the WordPress user holds the global `cpms_report_read`
	 * capability AND has an ACTIVE membership in that Clinic whose Clinic-scoped
	 * authorization grants it AND the Clinic's Organization is active (the same
	 * conditions the REST trusted-scope establisher enforces). The list only
	 * drives what the page offers; it is NEVER authority — every report request
	 * is re-validated server-side by the REST Clinic-context boundary.
	 *
	 * @param int $user_id WordPress user id.
	 * @return list<array{id:int,name:string}>
	 */
	public static function reports_eligible_clinics( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$user = get_userdata( $user_id );
		if ( false === $user || ! $user->exists() ) {
			return array();
		}
		// WordPress-independent business access: the reports module no longer
		// requires the WordPress-global capability. Every listed Clinic must still
		// grant ALL module capabilities through the scoped engine below, and each
		// report/export request is re-validated server-side.
		$auth = App::authorization_service();
		$ids  = array();
		foreach ( App::membership_service()->active_clinic_ids_for_user( $user_id ) as $clinic_id ) {
			if ( self::clinic_grants_all( $auth, $user_id, (int) $clinic_id, self::REPORTS_MODULE_CAPS ) ) {
				$ids[] = (int) $clinic_id;
			}
		}
		if ( array() === $ids ) {
			return array();
		}

		$db   = App::db();
		$rows = $db->fetchAll(
			'SELECT c.id, c.name FROM ' . $db->table( 'cpms_clinics' ) . ' c
			 INNER JOIN ' . $db->table( 'cpms_organizations' ) . ' o ON o.id = c.organization_id
			 WHERE o.status = \'active\' AND c.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')
			 ORDER BY c.id ASC',
			$ids
		);

		$clinics = array();
		foreach ( $rows as $row ) {
			$clinics[] = array(
				'id'   => (int) $row['id'],
				'name' => (string) $row['name'],
			);
		}
		return $clinics;
	}

	/**
	 * Whether ONE Clinic grants every module capability to the actor.
	 *
	 * @param \ClinicCore\Application\Authorization\AuthorizationService $auth      Authorization service.
	 * @param int                                                        $user_id   WordPress user id.
	 * @param int                                                        $clinic_id Trusted durable Clinic id.
	 * @param list<string>                                              $caps      Module capabilities to require.
	 */
	private static function clinic_grants_all( $auth, int $user_id, int $clinic_id, array $caps ): bool {
		if ( $clinic_id <= 0 ) {
			return false;
		}
		foreach ( $caps as $cap ) {
			if ( ! $auth->can( $user_id, $clinic_id, $cap ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Plugin root directory without trailing slash.
	 */
	private static function plugin_dir(): string {
		$base = defined( 'CPMS_PLUGIN_DIR' ) ? (string) CPMS_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
		return rtrim( $base, '/\\' );
	}
}
