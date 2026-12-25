<?php

declare(strict_types=1);

namespace ClinicCore\Application\Patients;

use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Logging\OpLogger;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use RuntimeException;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
// php://output sends the export to the response stream; no disk file is created.

/** Streams a scoped, re-importable patient CSV. */
final class PatientCsvExportService {
    private const PAGE_SIZE = 200;
    private const FILE_NAME = 'patient-list.csv';
    private const HEADER    = [ 'نام', 'نام خانوادگی', 'کد ملی', 'شماره تماس' ];

    public function __construct(
        private readonly PatientRepository $patients,
        private readonly OpLogger $op
    ) {
    }

    public static function from_app(): self {
        $db = App::db();

        return new self( new PatientRepository( $db ), App::op() );
    }

    /**
     * @return array<string, string>
     */
    public static function response_headers(): array {
        return [
            'Content-Type'           => 'text/csv; charset=utf-8',
            'Content-Disposition'    => 'attachment; filename="' . rawurlencode( self::FILE_NAME ) . '"',
            'Cache-Control'          => 'private, max-age=0, no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }

    /** Stream rows directly to php://output without collecting the result set. */
    public function stream(): int {
        $scope = App::scope();
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Scope API.
        $clinic_id = (int) $scope->clinicId;
        if ( $clinic_id <= 0 ) {
            throw new RuntimeException( 'Patient CSV export scope is unavailable.' );
        }

        $stream = fopen( 'php://output', 'wb' );
        if ( $stream === false ) {
            throw new RuntimeException( 'Patient CSV export stream is unavailable.' );
        }

        $count    = 0;
        $after_id = 0;
        try {
            $bom = "\xEF\xBB\xBF";
            if ( fwrite( $stream, $bom ) !== strlen( $bom ) ) {
                throw new RuntimeException( 'Patient CSV export stream write failed.' );
            }
            $this->write_row( $stream, self::HEADER );

            while ( true ) {
                $rows = $this->patients->export_page( $clinic_id, $after_id, self::PAGE_SIZE, App::doctor_patient_scope()->clinician_limit( get_current_user_id(), $clinic_id ) );
                if ( $rows === [] ) {
                    break;
                }

                foreach ( $rows as $row ) {
                    $this->write_row(
                        $stream,
                        [
                            PatientCsvFormulaNeutralizer::neutralize( (string) ( $row['first_name'] ?? '' ) ),
                            PatientCsvFormulaNeutralizer::neutralize( (string) ( $row['last_name'] ?? '' ) ),
                            PatientCsvFormulaNeutralizer::neutralize( (string) ( $row['national_id'] ?? '' ) ),
                            PatientCsvFormulaNeutralizer::neutralize( (string) ( $row['mobile'] ?? '' ) ),
                        ]
                    );
                    $after_id = (int) ( $row['id'] ?? $after_id );
                    ++$count;
                }

                if ( count( $rows ) < self::PAGE_SIZE ) {
                    break;
                }
            }
        } finally {
            fclose( $stream );
        }

        $this->op->info( 'Patient CSV export completed', [ 'count' => $count ] );

        return $count;
    }

    /**
     * @param resource    $stream
     * @param list<string> $cells
     */
    private function write_row( $stream, array $cells ): void {
        if ( fputcsv( $stream, $cells, ',', '"', '' ) === false ) {
            throw new RuntimeException( 'Patient CSV export stream write failed.' );
        }
    }
}
