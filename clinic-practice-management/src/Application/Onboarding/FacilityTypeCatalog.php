<?php

declare(strict_types=1);

namespace ClinicCore\Application\Onboarding;

/**
 * Facility-type presentation catalogue for unified onboarding.
 *
 * A facility type is ONLY a presentation/configuration choice: it never
 * grants authorization, never defines a tenant boundary, and never creates
 * Clinics. Multi-Clinic facility onboarding remains an adaptive-flow limitation;
 * creation is available only through the Organization-scoped provisioning
 * service and never through this presentation catalogue.
 */
final class FacilityTypeCatalog {

    /**
     * @return list<array{id:string,label:string,flow:string}>
     */
    public static function all(): array {
        return [
            ['id' => 'doctor_practice', 'label' => 'مطب پزشک — انفرادی یا مشترک', 'flow' => 'simple_practice'],
            ['id' => 'general_clinic', 'label' => 'درمانگاه عمومی', 'flow' => 'multi_doctor_clinic'],
            ['id' => 'specialized_clinic', 'label' => 'درمانگاه تخصصی یا فوق‌تخصصی / پلی‌کلینیک', 'flow' => 'multi_doctor_clinic'],
            ['id' => 'dental_clinic', 'label' => 'کلینیک یا درمانگاه دندانپزشکی', 'flow' => 'multi_doctor_clinic'],
            ['id' => 'diagnostic_center', 'label' => 'مرکز تشخیصی و پاراکلینیکی', 'flow' => 'multi_doctor_clinic'],
            ['id' => 'rehabilitation_center', 'label' => 'مرکز توانبخشی', 'flow' => 'multi_doctor_clinic'],
            ['id' => 'mental_health_center', 'label' => 'مرکز سلامت روان', 'flow' => 'multi_doctor_clinic'],
            ['id' => 'specialized_outpatient_center', 'label' => 'مرکز درمان تخصصی سرپایی', 'flow' => 'multi_doctor_clinic'],
            ['id' => 'limited_surgery_center', 'label' => 'مرکز جراحی محدود یا سرپایی', 'flow' => 'multi_doctor_clinic'],
            ['id' => 'hospital', 'label' => 'بیمارستان', 'flow' => 'hospital_network'],
            ['id' => 'comprehensive_health_center', 'label' => 'مرکز جامع سلامت و خدمات بهداشتی', 'flow' => 'multi_doctor_clinic'],
            ['id' => 'other', 'label' => 'سایر مراکز درمانی', 'flow' => 'multi_doctor_clinic'],
        ];
    }

    /**
     * @return array{id:string,label:string,flow:string}|null
     */
    public static function find( string $id ): ?array {
        foreach ( self::all() as $type ) {
            if ( $type['id'] === $id ) {
                return $type;
            }
        }

        return null;
    }

    public static function is_valid( string $id ): bool {
        return self::find( $id ) !== null;
    }

    /**
     * Adaptive Persian presentation profile for one facility type.
     *
     * Presentation/configuration ONLY: these labels never grant
     * authorization, never define a tenant boundary and never change
     * validation semantics (flow-level validation stays authoritative).
     * An empty/unknown id returns the generic legacy profile so old
     * installations keep the previous "نام کلینیک + پزشک" wording.
     * The 'guidance' entry is a short honest operational hint shown in the
     * flow summary; it never states a clinical/regulatory requirement.
     *
     * @return array{unit:string,clinician:string,clinicians:string,name_label:string,guidance:string}
     */
    public static function type_profile( string $id ): array {
        $defaults = [
            'unit'       => 'کلینیک',
            'clinician'  => 'پزشک',
            'clinicians' => 'پزشکان',
            'name_label' => 'نام کلینیک',
            'guidance'   => '',
        ];
        $profiles = [
            'doctor_practice'               => ['unit' => 'مطب', 'clinician' => 'پزشک', 'clinicians' => 'پزشکان', 'name_label' => 'نام مطب', 'guidance' => 'جریان مطب: نام مطب، مکان اصلی، پزشک و منشی اختیاری؛ برنامهٔ کاری و رزرو را ساده نگه دارید و در صورت نیاز مکان دوم اضافه کنید.'],
            'general_clinic'                => ['unit' => 'درمانگاه', 'clinician' => 'پزشک', 'clinicians' => 'پزشکان', 'name_label' => 'نام درمانگاه', 'guidance' => 'درمانگاه عمومی: دست‌کم دو پزشک ثبت کنید و برنامهٔ کاری و ظرفیت رزرو هر پزشک را مشخص کنید؛ پذیرش و مالی اختیاری و قابل‌افزودن در هر زمان است.'],
            'specialized_clinic'            => ['unit' => 'درمانگاه', 'clinician' => 'پزشک متخصص', 'clinicians' => 'پزشکان متخصص', 'name_label' => 'نام درمانگاه', 'guidance' => 'درمانگاه تخصصی/پلی‌کلینیک: پزشکان متخصص را ثبت و برنامهٔ کاری هر تخصص را جداگانه تعیین کنید؛ مرز داده‌ها همان یک کلینیک است.'],
            'dental_clinic'                 => ['unit' => 'کلینیک دندانپزشکی', 'clinician' => 'دندانپزشک', 'clinicians' => 'دندانپزشکان', 'name_label' => 'نام کلینیک دندانپزشکی', 'guidance' => 'کلینیک دندانپزشکی: دندانپزشکان را ثبت کنید و برنامهٔ کاری و مدت نوبت را متناسب با نوع خدمات در گام رزرو تنظیم کنید.'],
            'diagnostic_center'             => ['unit' => 'مرکز تشخیصی', 'clinician' => 'پزشک', 'clinicians' => 'پزشکان', 'name_label' => 'نام مرکز', 'guidance' => 'مرکز تشخیصی/پاراکلینیکی: فقط فرایندهای سرپایی پشتیبانی می‌شود؛ ظرفیت و زمان‌بندی پذیرش را در تنظیم رزرو و برنامهٔ کاری تعیین کنید.'],
            'rehabilitation_center'         => ['unit' => 'مرکز توانبخشی', 'clinician' => 'پزشک/درمانگر', 'clinicians' => 'پزشکان/درمانگران', 'name_label' => 'نام مرکز', 'guidance' => 'مرکز توانبخشی: جلسات سرپایی را با برنامهٔ کاری پزشکان/درمانگران و زمان نوبت بلندتر در تنظیم رزرو پوشش دهید.'],
            'mental_health_center'          => ['unit' => 'مرکز سلامت روان', 'clinician' => 'پزشک/درمانگر', 'clinicians' => 'پزشکان/درمانگران', 'name_label' => 'نام مرکز', 'guidance' => 'مرکز سلامت روان: پرونده‌ها در همان مرز کلینیک و با همان قواعد محرمانگی نگه‌داری می‌شود؛ ویزیت‌ها فقط سرپایی هستند.'],
            'specialized_outpatient_center' => ['unit' => 'مرکز درمان سرپایی', 'clinician' => 'پزشک', 'clinicians' => 'پزشکان', 'name_label' => 'نام مرکز', 'guidance' => 'مرکز درمان تخصصی سرپایی: فقط فرایندهای سرپایی پشتیبانی می‌شود؛ برنامه و رزرو را متناسب با همان خدمات ثبت کنید.'],
            'limited_surgery_center'        => ['unit' => 'مرکز جراحی محدود', 'clinician' => 'پزشک', 'clinicians' => 'پزشکان', 'name_label' => 'نام مرکز', 'guidance' => 'مرکز جراحی محدود/سرپایی: اتاق عمل را به‌عنوان مکان ثبت و برنامهٔ سرپایی را تعیین کنید؛ بستری شبانه و HIS پشتیبانی نمی‌شود.'],
            // Hospital unit wording is deliberately "مرکز درمانی" (not "بیمارستان" and
            // not the generic "کلینیک"): the picker label above still says "بیمارستان"
            // so the administrator knows which real-world type they chose, but every
            // derived onboarding string (step heading, nav title, validation text)
            // uses the neutral outpatient-facility wording since this product never
            // operates an inpatient/HIS hospital — only its outpatient clinics.
            'hospital'                      => ['unit' => 'مرکز درمانی', 'clinician' => 'پزشک', 'clinicians' => 'پزشکان', 'name_label' => 'نام مرکز درمانی (فقط محدودهٔ سرپایی)', 'guidance' => 'بیمارستان: فقط درمانگاه‌های سرپایی و فرایندهای سرپایی پشتیبانی می‌شود؛ بخش بستری و سامانهٔ جامع بیمارستانی (HIS) در این محصول وجود ندارد و در گام سلامت باید صریح تأیید شود.'],
            'comprehensive_health_center'   => ['unit' => 'مرکز جامع سلامت', 'clinician' => 'پزشک', 'clinicians' => 'پزشکان', 'name_label' => 'نام مرکز', 'guidance' => 'مرکز جامع سلامت: خدمات بهداشتی و درمانی سرپایی را با مکان‌ها، برنامهٔ کاری و رزرو پوشش دهید.'],
            'other'                         => ['unit' => 'مرکز', 'clinician' => 'پزشک', 'clinicians' => 'پزشکان', 'name_label' => 'نام مرکز', 'guidance' => 'سایر مراکز: همان گام‌های درمانگاه چندپزشکه با تنظیمات عمومی نمایش داده می‌شود.'],
        ];

        $profile = $profiles[ $id ] ?? [];

        return [
            'unit'       => (string) ( $profile['unit'] ?? $defaults['unit'] ),
            'clinician'  => (string) ( $profile['clinician'] ?? $defaults['clinician'] ),
            'clinicians' => (string) ( $profile['clinicians'] ?? $defaults['clinicians'] ),
            'name_label' => (string) ( $profile['name_label'] ?? $defaults['name_label'] ),
            'guidance'   => (string) ( $profile['guidance'] ?? $defaults['guidance'] ),
        ];
    }

    /**
     * Facility-aware wizard page heading ("راه‌اندازی <واحد>").
     *
     * Single source of truth for the top-level wizard title: an empty/unknown
     * id keeps the previous generic "راه‌اندازی کلینیک" wording so legacy
     * installations without a facility selection are unaffected.
     */
    public static function wizard_heading( string $facility_id ): string {
        return 'راه‌اندازی ' . self::type_profile( $facility_id )['unit'];
    }

    /**
     * Facility-aware title for ONE registered wizard step id.
     *
     * This is the single source of truth for step-nav labels, the
     * "missing required steps" list and prerequisite notices: only the
     * steps whose generic wording actually names the unit/clinician
     * ('clinic', 'doctors') are overridden; every other step id keeps its
     * generic $fallback title unchanged (identical wording for every
     * facility type, e.g. "مکان‌ها", "برنامه کاری"). An unknown/empty
     * facility id always returns $fallback, so legacy behaviour before any
     * facility selection is byte-identical to before this method existed.
     */
    public static function step_title( string $facility_id, string $step_id, string $fallback ): string {
        if ( $facility_id === '' || ! self::is_valid( $facility_id ) ) {
            return $fallback;
        }
        $profile = self::type_profile( $facility_id );

        return match ( $step_id ) {
            'clinic'  => 'اطلاعات ' . $profile['unit'],
            'doctors' => $profile['clinicians'],
            default   => $fallback,
        };
    }

    /**
     * Structure override values selectable alongside a facility type.
     *
     * @return array<string,string>
     */
    public static function structures(): array {
        return [
            'single'           => 'مطب یا مرکز تک‌واحدی',
            'multi_doctor'     => 'درمانگاه چندپزشکه',
            'medical_building' => 'ساختمان یا مجتمع پزشکی با چند مطب مستقل',
            'hospital_network' => 'بیمارستان یا شبکهٔ درمانی',
        ];
    }

    /**
     * Facility-type/structure compatibility policy — the single source of
     * truth for the picker UI (disabled options), both save endpoints and
     * flow resolution:
     *  - '' (auto: matches the type) is always compatible;
     *  - an unknown structure is never compatible;
     *  - 'hospital_network' is compatible ONLY with the hospital type;
     *  - the hospital type is compatible ONLY with 'hospital_network' or '' —
     *    so a selected hospital can never be downgraded to a flow that skips
     *    the outpatient-only disclosure, the health step or the explicit
     *    acknowledgment ('single'/'multi_doctor'/'medical_building' are refused).
     * Multi-Clinic medical_building provisioning runs in the single setup wizard
     * under the ADR-0032 administrator building-setup run, and in the
     * Organization facility-setup journey.
     */
    public static function structure_is_compatible( string $facility_id, string $structure ): bool {
        if ( $structure === '' ) {
            return true;
        }
        if ( ! isset( self::structures()[ $structure ] ) ) {
            return false;
        }
        $is_hospital = ( $facility_id === 'hospital' );
        if ( $structure === 'hospital_network' ) {
            return $is_hospital;
        }

        return ! $is_hospital;
    }

    /**
     * Persian refusal message for an incompatible type/structure pair.
     */
    public static function structure_incompatibility_message( string $facility_id, string $structure ): string {
        $label = (string) ( self::structures()[ $structure ] ?? $structure );
        if ( $facility_id === 'hospital' ) {
            return 'ساختار «' . $label . '» با بیمارستان سازگار نیست: بیمارستان فقط با ساختار «بیمارستان یا شبکهٔ درمانی» (یا پیش‌فرض همان نوع مرکز) راه‌اندازی می‌شود و جریان‌های مطب/درمانگاه/ساختمان پزشکی محدودیت «فقط سرپایی» را دور نمی‌زنند.';
        }

        return 'ساختار «' . $label . '» با این نوع مرکز سازگار نیست: ساختار «بیمارستان یا شبکهٔ درمانی» فقط برای نوع مرکز بیمارستان قابل انتخاب است.';
    }

    public static function resolve_flow( string $facility_id, string $structure = '' ): string {
        // Defense in depth: an incompatible override (e.g. hand-crafted
        // user-meta hospital+single) is ignored, never resolved — a selected
        // hospital always keeps the hospital_network flow and its outpatient
        // safety steps. Save endpoints additionally refuse the combination.
        if ( $structure !== '' && ! self::structure_is_compatible( $facility_id, $structure ) ) {
            $structure = '';
        }
        if ( $structure === 'medical_building' ) {
            return 'medical_building';
        }
        if ( $structure === 'hospital_network' ) {
            return 'hospital_network';
        }
        if ( $structure === 'multi_doctor' ) {
            return 'multi_doctor_clinic';
        }
        if ( $structure === 'single' ) {
            return 'simple_practice';
        }
        $type = self::find( $facility_id );

        return $type['flow'] ?? 'multi_doctor_clinic';
    }

    /**
     * Persian step titles for a flow.
     *
     * @return list<string>
     */
    public static function flow_steps( string $flow ): array {
        return match ( $flow ) {
            'simple_practice' => ['نوع مرکز', 'نام مطب', 'مکان اصلی و مکان‌های بیشتر در صورت نیاز', 'تنظیم پزشک', 'منشی (اختیاری)', 'برنامهٔ کاری', 'تنظیم رزرو نوبت', 'بازبینی آمادگی'],
            'medical_building' => ['نوع مرکز', 'ساختمان پزشکان و مدیر آن', 'مطب‌های مستقل و مدیر هر مطب', 'بازبینی آمادگی'],
            'hospital_network' => ['نوع مرکز', 'ساختار ساختمان پزشکان', 'درمانگاه‌های سرپایی', 'مدیران مجاز', 'مکان‌ها', 'فرایندهای سرپایی پشتیبانی‌شده', 'بازبینی آمادگی'],
            default => ['نوع مرکز', 'هویت درمانگاه', 'تعداد پزشکان', 'مکان‌ها', 'کارکنان پذیرش و مالی (اختیاری)', 'برنامهٔ کاری', 'تنظیم رزرو نوبت', 'بازبینی آمادگی'],
        };
    }

    /**
     * Whether the single setup wizard can genuinely provision this flow end-to-end.
     *
     * ADR-0032 (owner requirement, approved by the technical manager, 2026-12-24):
     * the medical building is provisionable IN the single setup wizard. The
     * authority for that run is explicit and narrow — the WordPress administrator
     * who runs this wizard, bounded to the Organization that owns the Clinic being
     * set up (BuildingSetupRunService). The building manager is designated
     * explicitly, each practice gets its own explicitly designated manager through
     * the pre-existing designation path, and no step of it grants patient,
     * clinical or financial access.
     */
    public static function flow_supports_provisioning( string $flow ): bool {
        // Unknown/empty flows stay fail-closed: only the four catalogue flows are
        // provisionable, so a forged flow string is refused readiness here.
        return in_array( $flow, [ 'simple_practice', 'multi_doctor_clinic', 'hospital_network', 'medical_building' ], true );
    }

    public static function flow_supports_inpatient( string $flow ): bool {
        // Inpatient/HIS workflows are unsupported for every known flow.
        return $flow !== '' && false;
    }

    /**
     * ADR-0032 — the single setup wizard provisions more than one independent
     * Clinic for the medical building flow (one Clinic per practice, created held
     * and idempotent per server-issued request key through FacilitySetupService).
     */
    public static function supports_multi_clinic_provisioning(): bool {
        return true;
    }

    /**
     * Wizard step ids actually shown for a flow (real step selection).
     *
     * @return list<string>
     */
    public static function flow_step_ids( string $flow ): array {
        return match ( $flow ) {
            'simple_practice' => ['facility', 'clinic', 'locations', 'doctors', 'users', 'schedules', 'booking', 'review', 'finish'],
            'medical_building' => ['facility', 'building', 'practices', 'review', 'finish'],
            'hospital_network' => ['facility', 'clinic', 'locations', 'doctors', 'users', 'schedules', 'booking', 'health', 'review', 'finish'],
            default => ['facility', 'clinic', 'locations', 'doctors', 'users', 'schedules', 'booking', 'review', 'finish'],
        };
    }

    /**
     * Readiness rules of the Organization facility-PLAN wizard per flow — the
     * single source of truth for which plan steps are actually REQUIRED before
     * a facility may be activated. Required steps depend on the facility type
     * and its structure override (resolve_flow()), never on a fixed checklist:
     *
     *  - simple_practice (solo): compact — one held Clinic with its primary
     *    Location, an explicit manager, at least ONE scheduled clinician and a
     *    booking policy. The central site is seeded automatically at start, so
     *    the site step is never a manual prerequisite.
     *  - multi_doctor_clinic (general/specialized clinics): same operational
     *    steps with at least TWO scheduled clinicians per Clinic.
     *  - hospital_network: the PROVEN outpatient workflow — explicit outpatient
     *    acknowledgment plus (unchanged) one scheduled clinician and a booking
     *    policy per Clinic.
     *  - medical_building: independent Clinic management only — an explicitly
     *    designated manager and a primary Location per practice Clinic;
     *    clinicians/schedules/booking belong to each Clinic's own manager and are
     *    not Organization-wide prerequisites.
     *
     * Manager designation and held-Clinic activation are universal: an explicit
     * manager is required for every flow (never inferred), and every Clinic is
     * activated only through the consolidated atomic activation.
     *
     * @return array{outpatient_ack:bool, min_scheduled_clinicians:int, require_booking_policy:bool, auto_site:bool}
     */
    public static function plan_rules( string $flow ): array {
        return match ( $flow ) {
            'simple_practice'     => [ 'outpatient_ack' => false, 'min_scheduled_clinicians' => 1, 'require_booking_policy' => true, 'auto_site' => true ],
            'multi_doctor_clinic' => [ 'outpatient_ack' => false, 'min_scheduled_clinicians' => 2, 'require_booking_policy' => true, 'auto_site' => false ],
            'hospital_network'    => [ 'outpatient_ack' => true, 'min_scheduled_clinicians' => 1, 'require_booking_policy' => true, 'auto_site' => false ],
            'medical_building'    => [ 'outpatient_ack' => false, 'min_scheduled_clinicians' => 0, 'require_booking_policy' => false, 'auto_site' => false ],
            // Unknown flow: never claim a readiness fact that is not verified.
            default               => [ 'outpatient_ack' => false, 'min_scheduled_clinicians' => 0, 'require_booking_policy' => false, 'auto_site' => false ],
        };
    }

    /**
     * Required wizard step ids for a flow; everything else shown is optional.
     *
     * @return list<string>
     */
    public static function flow_required_step_ids( string $flow ): array {
        return match ( $flow ) {
            'simple_practice' => ['facility', 'clinic', 'locations', 'doctors', 'schedules', 'booking', 'review'],
            'medical_building' => ['facility', 'building', 'practices', 'review'],
            'hospital_network' => ['facility', 'clinic', 'locations', 'doctors', 'schedules', 'booking', 'health', 'review'],
            // 'users' (reception/finance staff) is deliberately OPTIONAL for every flow:
            // the step links to the staff screen and nothing verifies a real staff row here,
            // so requiring it would be an unenforceable declaration. Optional, not faked.
            default => ['facility', 'clinic', 'locations', 'doctors', 'schedules', 'booking', 'review'],
        };
    }
}
