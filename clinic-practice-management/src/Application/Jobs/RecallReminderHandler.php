<?php

declare(strict_types=1);

namespace ClinicCore\Application\Jobs;

use ClinicCore\Application\Notifications\SmsService;
use ClinicCore\Application\Recall\RecallService;
use ClinicCore\Application\Sms\PatternGuard;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Recall\JalaliDate;
use ClinicCore\Domain\Recall\RecallStatus;
use ClinicCore\Domain\Sms\SmsEvents;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Settings\SettingsFactory;
use Throwable;

/**
 * Sends the return reminder SMS (box B4 and B5).
 *
 * When it runs: the recall row stores `remind_at_utc`, the instant computed as
 * "N days before the due date at HH:MM Asia/Tehran", where N and HH:MM both come
 * from the Clinic's settings and default to 1 day and 10:00. The job asks for
 * the rows whose instant has arrived, so the schedule is data, not a cron string
 * baked into the code.
 *
 * No duplicate send (box B4): the send is claimed with
 * `RecallService::mark_sent()`, whose UPDATE is conditional on the row still
 * being `waiting` with no message id. A second worker that picked up the same
 * row changes nothing and does not send. The claim is taken BEFORE the provider
 * call, so a crash between the two loses one message rather than sending two.
 *
 * No pattern code, no send (box B5): `PatternGuard::check()` runs first. When
 * the recall pattern code is empty the message is NOT sent, the row is left
 * waiting with a readable Persian reason, and the reason carries the link to the
 * SMS settings screen.
 */
final class RecallReminderHandler {

    public const JOB = 'recall.reminder';

    public function __construct(
        private readonly CpmsDb $db,
        private readonly RecallService $recalls,
        private readonly SettingsFactory $settings_factory,
        private readonly ?\Closure $sms_factory = null
    ) {
    }

    /**
     * @param array<string, mixed> $payload Contains the persisted clinic ID.
     * @return int how many reminders were sent
     */
    public function __invoke( array $payload = [] ): int {
        $clinic_id = $payload['clinic_id'] ?? null;
		if ( ! is_int( $clinic_id ) || $clinic_id < 1 || ! $this->db->fetchValue( 'SELECT id FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d AND status = %s', [ $clinic_id, 'active' ] ) ) {
			throw new \InvalidArgumentException( 'Invalid recall clinic.' );
		}

        $sent = 0;
        foreach ( $this->recalls->due_for_dispatch( $clinic_id, null, 100 ) as $row ) {
            if ( $this->dispatch_one( $clinic_id, (int) $row['id'] ) ) {
                ++$sent;
            }
        }

        return $sent;
    }

    /**
     * Lock and re-read the row under its clinic before queueing the SMS.
     */
    public function dispatch_one( int $clinic_id, int $recall_id ): bool {
		return $this->db->transactional(
			function () use ( $clinic_id, $recall_id ): bool {
				$row = $this->db->fetchRow( 'SELECT * FROM ' . $this->db->table( 'cpms_recalls' ) . ' WHERE clinic_id = %d AND id = %d FOR UPDATE', [ $clinic_id, $recall_id ] );
				return $row ? $this->dispatch_locked( $clinic_id, $recall_id, $row ) : false;
			}
		);
	}

	/** @param array<string,mixed> $row Locked recall. */
	private function dispatch_locked( int $clinic_id, int $recall_id, array $row ): bool {
        if ( (string) ( $row['status'] ?? '' ) !== RecallStatus::WAITING ) {
            return false;
        }
        if ( $row['sent_at'] !== null || $row['sms_message_id'] !== null ) {
            return false; // Already sent — the "no duplicate send" guard.
        }

        try {
            $settings  = $this->settings_factory->forClinic( $clinic_id );
            $templates = (array) $settings->get( 'sms.templates', [] );
        } catch ( Throwable $e ) {
            $this->recalls->mark_failed( $clinic_id, $recall_id, 'تنظیمات مطب خوانده نشد.' );

            return false;
        }

        // Box B5 — no pattern code means no send, and a Persian warning that
        // points at the setting.
        $pattern = PatternGuard::check( $templates, SmsEvents::RECALL );
        if ( ! $pattern['allowed'] ) {
            $this->recalls->mark_failed( $clinic_id, $recall_id, $pattern['warning'] . ' ' . $pattern['link'] );

            return false;
        }

        $patient = $this->db->fetchRow(
            'SELECT id, TRIM(CONCAT(COALESCE(first_name, \'\'), \' \', COALESCE(last_name, \'\'))) AS full_name, mobile'
            . ' FROM ' . $this->db->table( 'cpms_patients' ) . ' WHERE id = %d AND clinic_id = %d',
            [ (int) $row['patient_id'], $clinic_id ]
        );
        if ( ! is_array( $patient ) || $patient === [] || trim( (string) ( $patient['mobile'] ?? '' ) ) === '' ) {
            $this->recalls->mark_failed( $clinic_id, $recall_id, 'شمارهٔ موبایل بیمار در پرونده نیست.' );

            return false;
        }

        // FIX-REVIEW-3 item 1 — resolve the doctor name for a clinician who
        // PARTICIPATES in this clinic (home clinic, or the clinician user
        // holds an active membership here), the same belonging rule as
        // RecallService::assert_bindings_belong_to_clinic(). A clinician
        // outside the clinic still resolves to no name.
        // CPMS-20261224-139 SK1 — FOR UPDATE below takes the clinician row
        // lock after the recall row lock held since dispatch_one; a foreign
        // deactivation then waits for this transaction instead of landing
        // between the active check and the SMS insert.
        $clinician = $this->db->fetchRow(
            'SELECT c.id, c.full_name FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c'
            . ' WHERE c.id = %d AND c.is_active = 1 AND (c.clinic_id = %d'
            . ' OR EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m'
            . ' WHERE m.clinic_id = %d AND m.wp_user_id = c.wp_user_id AND m.status = \'active\')) FOR UPDATE',
            [ (int) $row['clinician_id'], $clinic_id, $clinic_id ]
        );
        $clinic    = $this->db->fetchRow(
            'SELECT id, name FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d',
            [ $clinic_id ]
        );
        // FIX-FINAL-4 item 1 — fail closed: no active participating
        // clinician (inactive, foreign, or deleted after selection) means
        // no send — never an SMS with an empty doctor name.
        if ( ! is_array( $clinician ) || trim( (string) ( $clinician['full_name'] ?? '' ) ) === '' ) {
            $this->recalls->mark_failed( $clinic_id, $recall_id, 'نام پزشک برای ارسال یادآوری در دسترس نیست.' );

            return false;
        }

        $variables = $this->recalls->sms_variables(
            $row,
            (string) ( $patient['full_name'] ?? '' ),
            is_array( $clinician ) ? (string) ( $clinician['full_name'] ?? '' ) : '',
            is_array( $clinic ) ? (string) ( $clinic['name'] ?? '' ) : ''
        );

        try {
            $sms    = $this->sms();
            $result = $sms->sendEventForClinic(
                $clinic_id,
                SmsEvents::RECALL,
                (string) $patient['mobile'],
                $variables,
                'recall',
                $recall_id
            );
        } catch ( Throwable $e ) {
            $this->release( $clinic_id, $recall_id, 'ارسال پیامک انجام نشد: ' . $e->getMessage() );

            return false;
        }

        $message_id = (int) ( $result['message_id'] ?? 0 );
        $status     = (string) ( $result['status'] ?? '' );

        if ( $message_id > 0 && in_array( $status, [ 'QUEUED', 'SENDING', 'SENT', 'DELIVERED' ], true ) ) {
            $this->recalls->mark_sent( $clinic_id, $recall_id, $message_id );

            return true;
        }

        $this->release( $clinic_id, $recall_id, 'ارسال پیامک پذیرفته نشد.' );

        return false;
    }

    /** A send that did not happen puts the row back where it was, with a reason. */
    private function release( int $clinic_id, int $recall_id, string $reason ): void {
        $this->db->query(
            'UPDATE ' . $this->db->table( 'cpms_recalls' )
            . ' SET last_error = %s, updated_at = %s WHERE clinic_id = %d AND id = %d AND sent_at IS NULL',
            [ mb_substr( $reason, 0, 190 ), $this->db->nowUtcSql(), $clinic_id, $recall_id ]
        );
    }

    private function sms(): SmsService {
        if ( $this->sms_factory !== null ) {
            return ( $this->sms_factory )();
        }

        return App::smsService();
    }
}
