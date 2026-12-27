<?php

declare(strict_types=1);

namespace ClinicCore\Domain\Sms;

/**
 * رویدادهای SMS — معنای واحد «SMS Template» برای Pattern/Template/Verify/Service Message
 * همه Providerها (ADR-0025، الزامات §9–12).
 *
 * Registry باز: Event جدید = افزودن یک entry (بدون تغییر بقیه سیستم).
 */
final class SmsEvents
{
    public const OTP = 'otp';
    public const APPT_CONFIRMED = 'appointment_confirmed';
    public const APPT_REMINDER = 'appointment_reminder';
    public const APPT_CANCELLED = 'appointment_cancelled';
    public const APPT_RESCHEDULED = 'appointment_rescheduled';
    public const FOLLOW_UP = 'follow_up_reminder';
    public const PATIENT_BINDING_VERIFIED = 'patient_binding_verified';
    public const VISIT_THANK_YOU = 'visit_thank_you'; // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- the neighbouring constants keep their existing spacing.

    /** CPMS-20261224-052 (box B5): the return reminder has its own pattern. */
    public const RECALL = 'recall';

    /**
     * Events that stay disabled until a Clinic enables them explicitly.
     * The shared `sms.templates` switch defaults to enabled; these events
     * default to disabled so a new event is not auto-enabled.
     *
     * @var list<string>
     */
    public const DEFAULT_DISABLED = [ self::VISIT_THANK_YOU ];

    /**
     * متغیرهای داخلی استاندارد (الزام §12).
     *
     * @var array<string, string>
     */
    public const VARIABLES = [
        'otp_code' => 'کد ورود',
        'patient_name' => 'نام بیمار',
        'doctor_name' => 'نام پزشک',
        'appointment_date' => 'تاریخ نوبت',
        'appointment_time' => 'ساعت نوبت',
        'clinic_name' => 'نام مطب',
        'recall_date' => 'تاریخ برگشت', // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- the neighbouring entries in this legacy list keep their own spacing.
    ];

    /**
     * @return array<string, array{label: string, variables: list<string>, required: list<string>, default_text: string}>
     */
    public static function all(): array
    {
        $apptVars = ['patient_name', 'doctor_name', 'appointment_date', 'appointment_time', 'clinic_name'];
        $apptRequired = ['patient_name', 'appointment_date', 'appointment_time'];

        return [
            self::OTP => [
                'label' => 'کد ورود (OTP)',
                'variables' => ['otp_code'],
                'required' => ['otp_code'],
                'default_text' => 'کد ورود شما: {{otp_code}} — معتبر به مدت ۲ دقیقه.',
            ],
            self::APPT_CONFIRMED => [
                'label' => 'تأیید نوبت',
                'variables' => $apptVars,
                'required' => $apptRequired,
                'default_text' => 'سلام {{patient_name}}، نوبت شما با {{doctor_name}} در {{appointment_date}} ساعت {{appointment_time}} در {{clinic_name}} تأیید شد.',
            ],
            self::APPT_REMINDER => [
                'label' => 'یادآوری نوبت',
                'variables' => $apptVars,
                'required' => $apptRequired,
                'default_text' => 'یادآوری نوبت: {{patient_name}} عزیز، نوبت شما با {{doctor_name}} در {{appointment_date}} ساعت {{appointment_time}}.',
            ],
            self::APPT_CANCELLED => [
                'label' => 'لغو نوبت',
                'variables' => $apptVars,
                'required' => $apptRequired,
                'default_text' => 'سلام {{patient_name}}، نوبت شما با {{doctor_name}} در {{appointment_date}} ساعت {{appointment_time}} لغو شد.',
            ],
            self::APPT_RESCHEDULED => [
                'label' => 'جابه‌جایی نوبت',
                'variables' => $apptVars,
                'required' => $apptRequired,
                'default_text' => 'سلام {{patient_name}}، نوبت شما جابه‌جا شد: با {{doctor_name}} در {{appointment_date}} ساعت {{appointment_time}}.',
            ],
            self::FOLLOW_UP => [
                'label' => 'یادآوری پیگیری (Follow-up)',
                'variables' => $apptVars,
                'required' => $apptRequired,
                'default_text' => 'یادآوری پیگیری: {{patient_name}} عزیز، ویزیت با {{doctor_name}} در {{appointment_date}} ساعت {{appointment_time}}.',
            ],
            self::PATIENT_BINDING_VERIFIED => [
                'label'        => 'تأیید اتصال پرونده بیمار',
                'variables'    => ['clinic_name'],
                'required'     => ['clinic_name'],
                'default_text' => 'حساب شما در مرکز «{{clinic_name}}» با موفقیت تأیید و متصل شد.',
            ],
            self::VISIT_THANK_YOU => [ // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- the neighbouring registry entries keep their existing spacing.
                'label'        => 'تشکر پس از پایان ویزیت',
                'variables'    => ['patient_name', 'clinic_name'],
                'required'     => ['patient_name', 'clinic_name'],
                'default_text' => '{{patient_name}} عزیز، از اعتماد شما به {{clinic_name}} سپاسگزاریم. برایتان سلامتی و بهبودی کامل آرزومندیم.',
            ],
            self::RECALL => [ // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- the neighbouring registry entries keep their existing spacing.
                'label'        => 'یادآور برگشت بیمار',
                'variables'    => ['patient_name', 'doctor_name', 'clinic_name', 'recall_date'],
                'required'     => ['patient_name', 'doctor_name', 'recall_date'],
                'default_text' => '{{patient_name}} عزیز، زمان ویزیت بعدی شما نزد {{doctor_name}} در {{clinic_name}} روز {{recall_date}} است. برای هماهنگی نوبت با مطب تماس بگیرید.',
            ],
        ];
    }

    public static function exists(string $event): bool
    {
        return array_key_exists($event, self::all());
    }

    /**
     * @return array{label: string, variables: list<string>, required: list<string>, default_text: string}|null
     */
    public static function info(string $event): ?array
    {
        $all = self::all();

        return $all[$event] ?? null;
    }

    /**
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_keys(self::all());
    }
}
