<?php

declare(strict_types=1);

namespace ClinicCore\Application\Patients;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
// php://temp keeps fgetcsv's quoted and multiline-record behavior in memory;
// WP_Filesystem is not applicable to this parser's no-disk stream.

/** A bounded UTF-8 CSV reader with no WordPress dependencies. */
final class PatientCsvParser {

    public const MAX_BYTES = 1048576;
    public const MAX_ROWS  = 500;

    private const REQUIRED_FIELDS = ['first_name', 'last_name', 'mobile'];

    /**
     * @var array<string, list<string>>
     */
    private const HEADER_ALIASES = [
        'first_name'  => ['first_name', 'نام'],
        'last_name'   => ['last_name', 'نام خانوادگی'],
        'national_id' => ['national_id', 'کد ملی'],
        'mobile'      => ['mobile', 'شماره تماس'],
    ];

    /**
     * @return array{
     *     delimiter: string,
     *     ignored_headers: list<string>,
     *     data_rows: int,
     *     rows: list<array{row_number:int,first_name:string,last_name:string,national_id:string,mobile:string}>
     * }
     */
    public function parse( string $contents ): array {
        if ( strlen( $contents ) > self::MAX_BYTES ) {
            throw new PatientCsvParseException(
                'file_size',
                'حجم فایل از سقف ۱ مگابایت بیشتر است.'
            );
        }
        if ( ! mb_check_encoding( $contents, 'UTF-8' ) ) {
            throw new PatientCsvParseException(
                'encoding',
                'لطفاً فایل را با قالب «CSV UTF-8» ذخیره کنید.'
            );
        }
        if ( str_starts_with( $contents, "\xEF\xBB\xBF" ) ) {
            $contents = substr( $contents, 3 );
        }

        $contents  = str_replace( ["\r\n", "\r"], "\n", $contents );
        $delimiter = $this->choose_delimiter( $contents );
        $header    = $this->read_header( $contents, $delimiter );
        if ( $header === [] ) {
            throw new PatientCsvParseException(
                'header',
                'ردیف عنوان ستون‌ها در فایل پیدا نشد.'
            );
        }

        $indexes = [];
        $ignored = [];
        foreach ( $header as $index => $label ) {
            $field = $this->field_for_header( $label );
            if ( $field === null ) {
                $ignored[] = $label;
                continue;
            }
            if ( isset( $indexes[ $field ] ) ) {
                throw new PatientCsvParseException(
                    'header_duplicate',
                    'عنوان یک ستون بیش از یک بار آمده است.'
                );
            }
            $indexes[ $field ] = $index;
        }

        foreach ( self::REQUIRED_FIELDS as $field ) {
            if ( ! isset( $indexes[ $field ] ) ) {
                throw new PatientCsvParseException(
                    'header_required',
                    'ستون‌های نام، نام خانوادگی و شماره تماس الزامی هستند.'
                );
            }
        }

        $first_name_index  = $indexes['first_name'] ?? 0;
        $last_name_index   = $indexes['last_name'] ?? 0;
        $mobile_index      = $indexes['mobile'] ?? 0;
        $national_id_index = $indexes['national_id'] ?? null;
        $stream            = $this->open_stream( $contents );
        try {
            fgetcsv( $stream, 0, $delimiter, '"', '' );
            $rows          = [];
            $data_rows     = 0;
            $record_number = 1;

            while ( true ) {
                $record = fgetcsv( $stream, 0, $delimiter, '"', '' );
                if ( $record === false ) {
                    break;
                }
                ++$record_number;
                if ( $this->is_blank_record( $record ) ) {
                    continue;
                }

                ++$data_rows;
                if ( $data_rows > self::MAX_ROWS ) {
                    throw new PatientCsvParseException(
                        'row_limit',
                        'فایل بیش از ۵۰۰ ردیف داده دارد.'
                    );
                }

                $rows[] = [
                    'row_number'  => $record_number,
                    'first_name'  => $this->cell( $record, $first_name_index ),
                    'last_name'   => $this->cell( $record, $last_name_index ),
                    'national_id' => $national_id_index !== null ? $this->cell( $record, $national_id_index ) : '',
                    'mobile'      => $this->cell( $record, $mobile_index ),
                ];
            }
        } finally {
            fclose( $stream );
        }

        return [
            'delimiter'       => $delimiter,
            'ignored_headers' => $ignored,
            'data_rows'       => $data_rows,
            'rows'            => $rows,
        ];
    }

    private function choose_delimiter( string $contents ): string {
        $comma_header     = $this->read_header( $contents, ',' );
        $semicolon_header = $this->read_header( $contents, ';' );
        $comma_score      = $this->recognized_header_count( $comma_header );
        $semicolon_score  = $this->recognized_header_count( $semicolon_header );

        if ( $comma_score !== $semicolon_score ) {
            return $comma_score > $semicolon_score ? ',' : ';';
        }
        if ( count( $comma_header ) !== count( $semicolon_header ) ) {
            return count( $comma_header ) > count( $semicolon_header ) ? ',' : ';';
        }

        return ',';
    }

    /**
     * @return list<string>
     */
    private function read_header( string $contents, string $delimiter ): array {
        $stream = $this->open_stream( $contents );
        try {
            $header = fgetcsv( $stream, 0, $delimiter, '"', '' );
        } finally {
            fclose( $stream );
        }
        if ( ! is_array( $header ) ) {
            return [];
        }

        return array_map( static fn ( $cell ): string => is_string( $cell ) ? $cell : '', $header );
    }

    /**
     * @param list<string> $header
     */
    private function recognized_header_count( array $header ): int {
        $count = 0;
        foreach ( $header as $label ) {
            if ( $this->field_for_header( $label ) !== null ) {
                ++$count;
            }
        }

        return $count;
    }

    private function field_for_header( string $label ): ?string {
        $normalized = mb_strtolower( trim( $label ), 'UTF-8' );
        foreach ( self::HEADER_ALIASES as $field => $aliases ) {
            foreach ( $aliases as $alias ) {
                if ( $normalized === mb_strtolower( $alias, 'UTF-8' ) ) {
                    return $field;
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, string|null> $record
     */
    private function is_blank_record( array $record ): bool {
        foreach ( $record as $cell ) {
            if ( trim( (string) $cell ) !== '' ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, string|null> $record
     */
    private function cell( array $record, int $index ): string {
        return PatientCsvFormulaNeutralizer::restore(
            trim( (string) ( $record[ $index ] ?? '' ) )
        );
    }

    /**
     * @return resource
     */
    private function open_stream( string $contents ) {
        $stream = fopen( 'php://temp', 'r+' );
        if ( $stream === false ) {
            throw new PatientCsvParseException( 'stream', 'خواندن فایل CSV ممکن نشد.' );
        }
        $written = fwrite( $stream, $contents );
        if ( $written !== strlen( $contents ) || ! rewind( $stream ) ) {
            fclose( $stream );
            throw new PatientCsvParseException( 'stream', 'خواندن فایل CSV ممکن نشد.' );
        }

        return $stream;
    }
}
