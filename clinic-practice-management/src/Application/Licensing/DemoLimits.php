<?php

declare( strict_types=1 );

namespace ClinicCore\Application\Licensing;

use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\LicenseRepository;

/** Demonstration limits. */
final class DemoLimits {
	public const PATIENT_CAP     = 10;
	public const APPOINTMENT_CAP = 20;

	public function __construct( private readonly CpmsDb $db ) {
	}

	/** Cached-document presence; code reading, not asserted by a test. */
	public function isDemo(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Required demo API.
		return null === ( new LicenseRepository( $this->db ) )->state();
	}

	/** Patient threshold. */
	public function patientCapReached(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Required demo API.
		return $this->isDemo()
			&& (int) $this->db->fetchValue( 'SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_patients' ) ) >= self::PATIENT_CAP;
	}

	/** Appointment threshold. */
	public function appointmentCapReached(): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Required demo API.
		return $this->isDemo()
			&& (int) $this->db->fetchValue( 'SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_appointments' ) ) >= self::APPOINTMENT_CAP;
	}

	/** Business refusal. */
	public static function refusal(): BookingException {
		return BookingException::of(
			'CLINIC_DEMO_CAP_REACHED',
			__( 'نسخهٔ نمایشی؛ به سقف مجاز رسیده‌اید. برای ادامه، کلید مجوز وارد کنید.', 'cpms' ),
			403
		);
	}
}
