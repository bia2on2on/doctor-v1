<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

// CPMS-20261224-059 (box D)
use ClinicCore\Admin\RefusalNotice;

use ClinicCore\Auth\RolesAndCapabilities as Caps;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Frontend\PortalLogin;
use ClinicCore\Frontend\DoctorPortalShell;

final class CpmsDashboard {
	public const PAGE_SLUG = 'cpms-dashboard';

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}

	/** @return array{string,string,string} */
	public static function day_bounds( string $timezone, \DateTimeImmutable $instant ): array {
		$local = $instant->setTimezone( new \DateTimeZone( $timezone ) )->setTime( 0, 0 );
		$utc   = new \DateTimeZone( 'UTC' );
		return array( $local->format( 'Y-m-d' ), $local->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), $local->modify( '+1 day' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) );
	}

	private static function link( string $page, int $clinic, string $label, int $doctor = 0 ): void {
		$args = array( 'page' => $page );
		if ( $doctor > 0 ) {
			$args['clinician_id'] = $doctor;
		}
		if ( $clinic > 0 ) {
			$args['clinic_id'] = $clinic;
		}
		echo '<a class="cd-link" href="' . esc_url( add_query_arg( $args, admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>';
	}

	private static function metric( string $label, string $value, string $note ): void {
		echo '<div class="cd-metric"><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd><small>' . esc_html( $note ) . '</small></div>';
	}

	/** Pending and confirmed appointments of the Clinic on a day. A limited doctor counts own rows alone. */
	private static function today_appointments( int $user, int $clinic, string $day ): int {
		$db    = App::db();
		$limit = App::doctor_patient_scope()->clinician_limit( $user, $clinic );
		$count = $db->fetchValue(
			'SELECT COUNT(*) FROM ' . $db->table( 'cpms_appointments' ) . " WHERE clinic_id = %d AND slot_date = %s AND status IN ('pending','confirmed')"
			. ( null === $limit ? '' : ' AND clinician_id = %d' ),
			array_merge( array( $clinic, $day ), null === $limit ? array() : array( $limit ) )
		);

		return (int) $count;
	}

	public static function render(): void {
		if ( ! current_user_can( Caps::CONFIG ) ) {
			RefusalNotice::die_with( 'no_clinic_membership' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
		}
		$user    = get_current_user_id();
		$choices = AdminClinicSelector::choices( $user, Caps::CONFIG );
		$request = AdminClinicSelector::requested_clinic_id( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only clinic selector checked against membership.
		if ( null === $request && 1 === count( $choices ) ) {
			$request = $choices[0]['clinic_id'];
		}
		$scope = AdminClinicSelector::establish( $user, $request, Caps::CONFIG );
		$id    = null === $scope ? 0 : (int) $request;
		$row   = $id ? App::clinicRepository()->find( $id ) : null;
		?>
		<div class="wrap cd-board" dir="rtl" lang="fa">
		<header class="cd-hero"><p>مدیریت مطب <span aria-hidden="true"> / </span> مرور روزانه</p><h1>پیشخوان مطب</h1><p><?php echo esc_html( $row ? (string) $row['name'] : 'برای دیدن خلاصهٔ امروز، ابتدا مطب خود را مشخص کنید.' ); ?></p></header>
		<?php
		if ( count( $choices ) > 1 ) {
			echo '<p class="cd-notice">شما به چند مطب دسترسی دارید. آمار و میان‌برها فقط مربوط به مطب انتخاب‌شده‌اند.</p>';
			AdminClinicSelector::render_selector( self::PAGE_SLUG, 'cd-clinic', $choices, $id, 'انتخاب مطب' );
		}
		if ( ! $row ) {
			echo '<section class="cd-panel" data-cpms-scope-required="1"><h2>مطب انتخاب نشده است</h2><p>برای مشاهدهٔ آمار، عضویت فعال و دسترسی مدیریت به مطب لازم است.</p>';
			self::link( 'cpms-wizard', 0, 'راهنمای راه‌اندازی' );
			echo '</section></div>';
			return;
		}
		// CPMS-20261224-059 (box A) — a plain warning on the manager dashboard
		// while the four pattern codes are incomplete, with a link to the guide.
		if ( $id > 0 ) {
			SmsSetupGuideView::render_missing_warning( (int) $id, 'dashboard' );
		}
		$staff_url = \ClinicCore\Frontend\StaffPortalShell::portal_url();
		echo '<section class="cd-panel"><h2>ورود به پورتال‌ها</h2><a class="button" href="' . esc_url( \ClinicCore\Frontend\ManagementPortalShell::portal_url() ) . '">ورود به پورتال مدیریت</a> <label>نشانی ورود کارکنان <input id="cpms-staff-address" dir="ltr" type="url" readonly value="' . esc_attr( $staff_url ) . '"></label> <button hidden id="cpms-copy-staff" type="button" class="button">کپی نشانی</button><span role="status" id="cpms-copy-result"></span></section>';
		?>
		<script>(function(){const b=document.getElementById('cpms-copy-staff'),a=document.getElementById('cpms-staff-address');if(navigator.clipboard){b.hidden=false;b.onclick=async function(){try{await navigator.clipboard.writeText(a.value);document.getElementById('cpms-copy-result').textContent='نشانی کپی شد.';}catch(e){a.focus();a.select();document.getElementById('cpms-copy-result').textContent='نشانی را کپی کنید.';}};}})();</script>
		<?php
		try {
			list( $day, $start, $end ) = self::day_bounds( (string) $row['timezone'], new \DateTimeImmutable() );

			$db      = App::db();
			$doctors = $db->fetchAll( 'SELECT id, full_name FROM ' . $db->table( 'cpms_clinicians' ) . ' WHERE clinic_id = %d AND is_active = 1 ORDER BY full_name, id', array( $id ) );
			$places  = ( new \ClinicCore\Infrastructure\Repository\LocationRepository( $db ) )->active_count_for_clinic( $id );
			$shifts  = (int) $db->fetchValue( 'SELECT COUNT(*) FROM ' . $db->table( 'cpms_schedule' ) . ' WHERE clinic_id = %d AND is_active = 1', array( $id ) );
			echo '<section class="cd-panel"><p class="cd-label">۰۱ · وضعیت مطب</p><h2>امروز در یک نگاه</h2><dl class="cd-stats">';
			self::metric( 'پزشکان فعال', PersianDigits::format_int( count( $doctors ) ), 'پزشکان ثبت‌شده در این مطب' );
			if ( App::authorization_service()->can( $user, $id, Caps::APPT_READ ) ) {
				self::metric( 'نوبت‌های امروز', PersianDigits::format_int( self::today_appointments( $user, $id, $day ) ), 'در انتظار یا تأییدشده' );
			}
			if ( current_user_can( Caps::FINANCE_READ ) && App::authorization_service()->can( $user, $id, Caps::FINANCE_READ ) ) {
				$total = $db->fetchValue( 'SELECT COALESCE(SUM(amount - refunded_amount),0) FROM ' . $db->table( 'cpms_payments' ) . " WHERE clinic_id = %d AND paid_at >= %s AND paid_at < %s AND status IN ('captured','refunded')", array( $id, $start, $end ) );
				self::metric( 'دریافتی خالص امروز', PersianDigits::format_number( (string) $total, floor( (float) $total ) === (float) $total ? 0 : 2 ), 'ریال · پس از کسر بازپرداخت' );
			}
			echo '</dl></section><div class="cd-columns"><section class="cd-panel"><p class="cd-label">۰۲ · دسترسی سریع</p><h2>کارهای روزانه</h2>';
			self::link( 'cpms-settings', $id, 'تنظیمات' );
			foreach ( $doctors as $doctor ) {
				self::link( 'cpms-clinicians', $id, 'ثبت برنامهٔ هفتگی · ' . $doctor['full_name'], (int) $doctor['id'] );
			}
			if ( PortalLogin::is_authorized( $user, 'doctor' ) ) {
				echo '<a class="cd-link" href="' . esc_url( DoctorPortalShell::portal_url() ) . '">ورود به پنل پزشک</a>';
			}
			echo '</section><section class="cd-panel"><p class="cd-label">۰۳ · آماده‌سازی</p><h2>مسیر راه‌اندازی</h2>';
			$done = (int) ( $places > 0 ) + (int) ( count( $doctors ) > 0 ) + (int) ( $shifts > 0 );
			echo '<p>' . esc_html( PersianDigits::format_int( $done ) ) . ' از ۳ مرحله تکمیل شده</p><progress max="3" value="' . esc_attr( (string) $done ) . '" aria-label="پیشرفت راه‌اندازی"></progress>';
			if ( ! $places ) {
				self::link( 'cpms-locations', $id, 'ثبت محل فعالیت' );
			}
			if ( ! $doctors ) {
				self::link( 'cpms-clinicians', $id, 'افزودن اولین پزشک' );
			}
			if ( ! $shifts ) {
				self::link( 'cpms-clinicians', $id, 'تکمیل برنامهٔ هفتگی', (int) ( $doctors[0]['id'] ?? 0 ) );
			}
			self::link( 'cpms-wizard', $id, 'راهنمای راه‌اندازی' );
			echo '</section></div>';
		} catch ( \Throwable $error ) {
			echo '<p role="status">اطلاعات این مطب اکنون در دسترس نیست.</p>';
		}
		echo '</div>';
	}
}
