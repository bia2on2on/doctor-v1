<?php

declare(strict_types=1);

namespace ClinicCore\Application\Patients;

use ClinicCore\Application\Licensing\DemoLimits;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Logging\OpLogger;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use Throwable;

/** Coordinates parsing, scoped preview, private staging, and per-row service creates. */
final class PatientCsvImportService {

    private PatientCsvParser $parser;

    public function __construct(
        private readonly PatientService $patients,
        private readonly PatientRepository $repository,
        private readonly PatientCsvImportStagingStore $staging,
        private readonly CpmsDb $db,
        private readonly DemoLimits $demo_limits,
        private readonly OpLogger $op
    ) {
        $this->parser = new PatientCsvParser();
    }

    public static function from_app(): self {
        $db = App::db();

        return new self(
            App::patientService(),
            new PatientRepository( $db ),
            new PatientCsvImportStagingStore(),
            $db,
            new DemoLimits( $db ),
            App::op()
        );
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ScopeRequiredException
     * @throws PatientCsvParseException
     */
    public function preview( string $contents, int $actor_user_id ): array {
        $this->assert_can_import( $actor_user_id );
        $scope = App::scope();
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext API.
        $clinic_id = $scope->clinicId;
        $this->staging->cleanup_expired();
        $parsed             = $this->parser->parse( $contents );
        $preview_rows       = [];
        $ready_rows         = [];
        $initial_rejections = [];
        $seen_national_ids  = [];
        $seen_mobiles       = [];
        $duplicate_count    = 0;

        foreach ( $parsed['rows'] as $row ) {
            $normalized      = PatientCsvRowNormalizer::normalize( $row );
            $fields          = $normalized['fields'];
            $reasons         = $normalized['reasons'];
            $duplicate       = false;
            $national_id_key = $normalized['display_national_id'];
            if ( preg_match( '/^[0-9]{10}$/D', $national_id_key ) === 1 ) {
                if ( isset( $seen_national_ids[ $national_id_key ] ) ) {
                    $reasons[] = 'کد ملی در فایل تکراری است.';
                    $duplicate = true;
                } else {
                    $seen_national_ids[ $national_id_key ] = true;
                }
                if ( $this->repository->find_by_national_id( $clinic_id, $national_id_key ) !== null ) {
                    $reasons[] = 'این کد ملی از قبل در این مطب ثبت شده است.';
                    $duplicate = true;
                }
            }

            $mobile_key = $fields['mobile'];
            if ( $mobile_key !== '' ) {
                if ( isset( $seen_mobiles[ $mobile_key ] ) ) {
                    $reasons[] = 'شماره تماس در فایل تکراری است.';
                    $duplicate = true;
                } else {
                    $seen_mobiles[ $mobile_key ] = true;
                }
                if ( $this->repository->findByMobile( $clinic_id, $mobile_key ) !== null ) {
                    $reasons[] = 'این شماره تماس از قبل در این مطب ثبت شده است.';
                    $duplicate = true;
                }
            }

            $reasons = array_values( array_unique( $reasons ) );
            $reason  = implode( '؛ ', $reasons );
            if ( $duplicate ) {
                ++$duplicate_count;
            }
            $status         = $reasons !== [] ? 'rejected' : ( $normalized['corrected'] ? 'corrected' : 'ok' );
            $preview_row    = [
                'row_number'  => $row['row_number'],
                'first_name'  => $fields['first_name'],
                'last_name'   => $fields['last_name'],
                'national_id' => $normalized['display_national_id'],
                'mobile'      => $normalized['display_mobile'],
                'status'      => $status,
                'reason'      => $reason,
                'corrected'   => $normalized['corrected'],
                'duplicate'   => $duplicate,
            ];
            $preview_rows[] = $preview_row;

            if ( $reasons === [] ) {
                $ready_rows[] = [
                    'row_number'  => $row['row_number'],
                    'first_name'  => $fields['first_name'],
                    'last_name'   => $fields['last_name'],
                    'national_id' => $fields['national_id'],
                    'mobile'      => $fields['mobile'],
                    'corrected'   => $normalized['corrected'],
                ];
                continue;
            }
            $initial_rejections[] = [
                'row_number' => $row['row_number'],
                'name'       => trim( $fields['first_name'] . ' ' . $fields['last_name'] ),
                'reason'     => $reason,
                'duplicate'  => $duplicate,
                'demo_cap'   => false,
                'corrected'  => $normalized['corrected'],
            ];
        }

        $counts       = [
            'total'      => $parsed['data_rows'],
            'ok'         => count( $ready_rows ),
            'rejected'   => count( $initial_rejections ),
            'duplicates' => $duplicate_count,
        ];
        $demo_warning = $this->demo_warning( count( $ready_rows ) );
        $token        = bin2hex( random_bytes( 32 ) );
        $expires_at   = time() + PatientCsvImportStagingStore::TTL_SECONDS;
        $payload      = [
            'preview_rows'       => $preview_rows,
            'ready_rows'         => $ready_rows,
            'initial_rejections' => $initial_rejections,
            'counts'             => $counts,
            'ignored_headers'    => $parsed['ignored_headers'],
            'demo_warning'       => $demo_warning,
        ];
        $this->staging->save( $actor_user_id, $clinic_id, $token, $payload, $expires_at );

        return $payload + ['token' => $token, 'expires_at' => $expires_at];
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws ScopeRequiredException
     */
    public function pending( int $actor_user_id ): ?array {
        $this->assert_can_import( $actor_user_id );
        $scope = App::scope();
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext API.
        $clinic_id = $scope->clinicId;
        $pending   = $this->staging->pending( $actor_user_id, $clinic_id );
        if ( $pending === null || ! $this->is_stage_payload( $pending['payload'] ) ) {
            return null;
        }

        return $pending['payload'] + [
            'token'      => $pending['token'],
            'expires_at' => $pending['expires_at'],
        ];
    }

    /**
     * @return array<string, mixed>|null Null means the token is absent, expired, or belongs elsewhere.
     *
     * @throws ScopeRequiredException
     */
    public function commit( string $token, int $actor_user_id ): ?array {
        $this->assert_can_import( $actor_user_id );
        $scope = App::scope();
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext API.
        $clinic_id = $scope->clinicId;
        if ( preg_match( '/^[a-f0-9]{64}$/D', $token ) !== 1 ) {
            return null;
        }
        $claimed = $this->staging->claim( $actor_user_id, $clinic_id, $token );
        if ( $claimed === null || ! $this->is_stage_payload( $claimed['payload'] ) ) {
            return null;
        }

        $payload               = $claimed['payload'];
        $initial_rows          = is_array( $payload['initial_rejections'] ?? null ) ? $payload['initial_rejections'] : [];
        $ready_rows            = is_array( $payload['ready_rows'] ?? null ) ? $payload['ready_rows'] : [];
        $report_rows           = [];
        $duplicate_count       = 0;
        $created_count         = 0;
        $demo_cap_count        = 0;
        $unknown_failure_count = 0;
        foreach ( $initial_rows as $initial_row ) {
            if ( ! is_array( $initial_row ) ) {
                ++$unknown_failure_count;
                continue;
            }
            if ( ! empty( $initial_row['corrected'] ) ) {
                $initial_row['reason'] = rtrim( (string) ( $initial_row['reason'] ?? '' ) )
                    . ' کد ملی با افزودن صفر در ابتدا اصلاح شد.';
            }
            $report_rows[] = $initial_row;
            if ( ! empty( $initial_row['duplicate'] ) ) {
                ++$duplicate_count;
            }
        }

        foreach ( $ready_rows as $row ) {
            if ( ! is_array( $row ) ) {
                ++$unknown_failure_count;
                $report_rows[] = [
                    'row_number' => 0,
                    'name'       => '',
                    'status'     => 'rejected',
                    'reason'     => 'ثبت این ردیف انجام نشد.',
                    'duplicate'  => false,
                    'demo_cap'   => false,
                ];
                continue;
            }
            $row_number = (int) ( $row['row_number'] ?? 0 );
            $name       = trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
            try {
                $this->patients->create(
                    [
                        'first_name'  => (string) ( $row['first_name'] ?? '' ),
                        'last_name'   => (string) ( $row['last_name'] ?? '' ),
                        'national_id' => (string) ( $row['national_id'] ?? '' ),
                        'mobile'      => (string) ( $row['mobile'] ?? '' ),
                    ],
                    $actor_user_id
                );
                ++$created_count;
                $report_rows[] = [
                    'row_number' => $row_number,
                    'name'       => $name,
                    'status'     => 'created',
                    'reason'     => ! empty( $row['corrected'] )
                        ? 'ثبت شد؛ کد ملی با افزودن صفر در ابتدا اصلاح شد.'
                        : 'ثبت شد.',
                    'duplicate'  => false,
                    'demo_cap'   => false,
                ];
            } catch ( BookingException $exception ) {
                $mapped = $this->map_service_exception( $exception );
                if ( $mapped['duplicate'] ) {
                    ++$duplicate_count;
                }
                if ( $mapped['demo_cap'] ) {
                    ++$demo_cap_count;
                }
                if ( ! $mapped['known'] ) {
                    ++$unknown_failure_count;
                }
                $report_rows[] = [
                    'row_number' => $row_number,
                    'name'       => $name,
                    'status'     => 'rejected',
                    'reason'     => $mapped['reason'],
                    'duplicate'  => $mapped['duplicate'],
                    'demo_cap'   => $mapped['demo_cap'],
                ];
            } catch ( Throwable ) {
                ++$unknown_failure_count;
                $report_rows[] = [
                    'row_number' => $row_number,
                    'name'       => $name,
                    'status'     => 'rejected',
                    'reason'     => 'ثبت این ردیف انجام نشد.',
                    'duplicate'  => false,
                    'demo_cap'   => false,
                ];
            }
        }

        usort(
            $report_rows,
            static fn ( array $left, array $right ): int => (int) ( $left['row_number'] ?? 0 )
                <=> (int) ( $right['row_number'] ?? 0 )
        );
        $rejected_count = count(
            array_filter(
                $report_rows,
                static fn ( $row ): bool => is_array( $row ) && ( $row['status'] ?? 'rejected' ) === 'rejected'
            )
        );
        $this->op->info(
            'Patient CSV import completed',
            [
                'created_count'         => $created_count,
                'rejected_count'        => $rejected_count,
                'duplicate_count'       => $duplicate_count,
                'demo_cap_count'        => $demo_cap_count,
                'unknown_failure_count' => $unknown_failure_count,
            ]
        );

        return [
            'created_count'               => $created_count,
            'rejected_count'              => $rejected_count,
            'duplicate_count'             => $duplicate_count,
            'demo_cap_count'              => $demo_cap_count,
            'unknown_failure_count'       => $unknown_failure_count,
            'rows'                        => $report_rows,
            'no_existing_patient_changed' => true,
        ];
    }

    /**
     * @throws ScopeRequiredException
     */
    public function cancel( string $token, int $actor_user_id ): bool {
        $this->assert_can_import( $actor_user_id );
        $scope = App::scope();
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext API.
        $clinic_id = $scope->clinicId;
        if ( preg_match( '/^[a-f0-9]{64}$/D', $token ) !== 1 ) {
            return false;
        }

        return $this->staging->cancel( $actor_user_id, $clinic_id, $token );
    }

    public function cleanup_expired(): int {
        return $this->staging->cleanup_expired();
    }

    public static function sample_csv(): string {
        return "\xEF\xBB\xBFنام,نام خانوادگی,کد ملی,شماره تماس\r\n"
            . "آوا,نمونه,0000000140,09120000011\r\n"
            . "رها,آزمایشی,0000000061,09120000012\r\n"
            . "مانی,ساختگی,0000000302,09120000013\r\n";
    }

    private function assert_can_import( int $actor_user_id ): void {
        if ( $actor_user_id <= 0 || ! user_can( $actor_user_id, RolesAndCapabilities::PATIENT_CREATE ) ) {
            throw BookingException::of( 'CLINIC_PERMISSION_DENIED', 'دسترسی ندارید', 403 );
        }
    }

    private function demo_warning( int $ready_count ): string {
        if ( $ready_count < 1 || ! $this->demo_limits->isDemo() ) {
            return '';
        }
        $existing  = (int) $this->db->fetchValue( 'SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_patients' ) );
        $remaining = max( 0, DemoLimits::PATIENT_CAP - $existing );
        if ( $remaining >= $ready_count ) {
            return '';
        }

        return 'نسخهٔ نمایشی: سقف کل بیماران '
            . PersianDigits::format_int( DemoLimits::PATIENT_CAP )
            . ' نفر است و ظرفیت باقی‌مانده '
            . PersianDigits::format_int( $remaining )
            . ' نفر است؛ ردیف‌های پایانی ممکن است ثبت نشوند.';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function is_stage_payload( array $payload ): bool {
        return isset(
            $payload['preview_rows'],
            $payload['ready_rows'],
            $payload['initial_rejections'],
            $payload['counts']
        )
            && is_array( $payload['preview_rows'] )
            && is_array( $payload['ready_rows'] )
            && is_array( $payload['initial_rejections'] )
            && is_array( $payload['counts'] );
    }

    /**
     * @return array{reason:string,duplicate:bool,demo_cap:bool,known:bool}
     */
    private function map_service_exception( BookingException $exception ): array {
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- BookingException API.
        $code    = $exception->errorCode;
        $message = $exception->getMessage();
        if ( $code === 'CLINIC_DEMO_CAP_REACHED' ) {
            return [
                'reason'    => 'رد شد: سقف نسخهٔ نمایشی تکمیل شده است.',
                'duplicate' => false,
                'demo_cap'  => true,
                'known'     => true,
            ];
        }
        if ( $code === 'CLINIC_VALIDATION_FAILED' ) {
            if ( $message === 'این کد ملی متعلق به بیمار دیگری است' ) {
                return [
                    'reason'    => 'کد ملی از قبل در این مطب ثبت شده است.',
                    'duplicate' => true,
                    'demo_cap'  => false,
                    'known'     => true,
                ];
            }
            if (
                $message === 'بیماری با همین موبایل قبلاً ثبت شده است'
                || $message === 'این موبایل متعلق به بیمار دیگری است'
            ) {
                return [
                    'reason'    => 'شماره تماس از قبل در این مطب ثبت شده است.',
                    'duplicate' => true,
                    'demo_cap'  => false,
                    'known'     => true,
                ];
            }

            return [
                'reason'    => 'اطلاعات ردیف با قواعد ثبت بیمار سازگار نیست.',
                'duplicate' => false,
                'demo_cap'  => false,
                'known'     => true,
            ];
        }
        if ( $code === 'CLINIC_LICENSE_BLOCKED' ) {
            return [
                'reason'    => 'مجوز سامانه اجازهٔ ثبت این بیمار را نمی‌دهد.',
                'duplicate' => false,
                'demo_cap'  => false,
                'known'     => true,
            ];
        }
        if ( $code === 'CLINIC_PERMISSION_DENIED' ) {
            return [
                'reason'    => 'دسترسی برای ثبت این ردیف وجود ندارد.',
                'duplicate' => false,
                'demo_cap'  => false,
                'known'     => true,
            ];
        }
        if ( $code === 'CLINIC_INTERNAL_ERROR' ) {
            return [
                'reason'    => 'ثبت این ردیف انجام نشد.',
                'duplicate' => false,
                'demo_cap'  => false,
                'known'     => true,
            ];
        }

        return [
            'reason'    => 'ثبت این ردیف انجام نشد.',
            'duplicate' => false,
            'demo_cap'  => false,
            'known'     => false,
        ];
    }
}
