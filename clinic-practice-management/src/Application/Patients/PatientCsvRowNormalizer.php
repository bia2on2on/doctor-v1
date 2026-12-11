<?php

declare(strict_types=1);

namespace ClinicCore\Application\Patients;

use ClinicCore\Domain\Validators\MobileValidator;
use ClinicCore\Domain\Validators\NationalIdValidator;
use ClinicCore\Domain\Validators\VisibleText;

/** Pure row cleanup using the same public validators as patient creation. */
final class PatientCsvRowNormalizer {

    /**
     * @param array{first_name?:string,last_name?:string,national_id?:string,mobile?:string} $row
     * @return array{
     *     fields:array{first_name:string,last_name:string,national_id:string,mobile:string},
     *     display_national_id:string,
     *     display_mobile:string,
     *     corrected:bool,
     *     reasons:list<string>
     * }
     */
    public static function normalize( array $row ): array {
        $first_name        = self::clean_name( (string) ( $row['first_name'] ?? '' ) );
        $last_name         = self::clean_name( (string) ( $row['last_name'] ?? '' ) );
        $mobile_input      = trim( (string) ( $row['mobile'] ?? '' ) );
        $national_id_input = trim( (string) ( $row['national_id'] ?? '' ) );
        $reasons           = [];

        if ( ! self::valid_name( $first_name ) ) {
            $reasons[] = 'نام و نام خانوادگی باید معتبر و قابل مشاهده باشند.';
        }
        if ( ! self::valid_name( $last_name ) ) {
            $reasons[] = 'نام و نام خانوادگی باید معتبر و قابل مشاهده باشند.';
        }

        $mobile = MobileValidator::normalize( str_replace( [' ', '-'], '', $mobile_input ) );
        if ( $mobile_input === '' ) {
            $reasons[] = 'شماره تماس الزامی است.';
        } elseif ( $mobile === null ) {
            $reasons[] = 'شماره تماس معتبر نیست.';
        }

        $national_id         = '';
        $display_national_id = $national_id_input;
        $corrected           = false;
        if ( $national_id_input !== '' ) {
            $candidate = $national_id_input;
            if ( preg_match( '/^[0-9۰-۹٠-٩]{8,9}$/u', $candidate ) === 1 ) {
                $digit_count = preg_match_all( '/[0-9۰-۹٠-٩]/u', $candidate );
                if ( is_int( $digit_count ) && ( $digit_count === 8 || $digit_count === 9 ) ) {
                    $candidate = str_repeat( '0', 10 - $digit_count ) . $candidate;
                    $corrected = true;
                }
            }

            $digits = NationalIdValidator::exact_ascii_digits( $candidate );
            if ( $digits === null ) {
                $reasons[] = 'کد ملی باید ده رقم باشد.';
            } else {
                $display_national_id = $digits;
                if ( ! NationalIdValidator::isValid( $digits ) ) {
                    $reasons[] = 'کد ملی معتبر نیست.';
                } else {
                    $national_id = $digits;
                }
            }
        }

        return [
            'fields'              => [
                'first_name'  => $first_name,
                'last_name'   => $last_name,
                'national_id' => $national_id,
                'mobile'      => $mobile ?? '',
            ],
            'display_national_id' => $display_national_id,
            'display_mobile'      => $mobile ?? $mobile_input,
            'corrected'           => $corrected,
            'reasons'             => array_values( array_unique( $reasons ) ),
        ];
    }

    private static function clean_name( string $value ): string {
        return trim( (string) preg_replace( '/[\x00-\x1F]/u', '', $value ) );
    }

    private static function valid_name( string $value ): bool {
        return $value !== ''
            && mb_strlen( $value ) <= 120
            && ! VisibleText::has_bidi_control( $value )
            && VisibleText::has_visible_content( $value );
    }
}
