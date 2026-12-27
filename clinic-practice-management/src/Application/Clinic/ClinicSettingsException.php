<?php

declare(strict_types=1);

namespace ClinicCore\Application\Clinic;

use RuntimeException;

/**
 * Failure of a Clinic settings write (P1 spine).
 *
 * One type carries the refusal reason so the admin handler can answer with a
 * Persian sentence, an HTTP status and (for a form) per-field errors without
 * re-deriving why the write was refused.
 *
 * Codes:
 *  - CLINIC_SETTINGS_AUTH_REQUIRED   actor is not signed in            (401)
 *  - CLINIC_SETTINGS_SCOPE_REQUIRED  no trusted Clinic for this actor  (400)
 *  - CLINIC_SETTINGS_PERMISSION_DENIED no CONFIG in that Clinic        (403)
 *  - CLINIC_SETTINGS_LICENSE_BLOCKED licence stage forbids the write   (503)
 *  - CLINIC_SETTINGS_UNKNOWN_SECTION the section is not owned here     (400)
 *  - CLINIC_SETTINGS_UNKNOWN_KEY     a key outside the whitelist       (400)
 *  - CLINIC_SETTINGS_VALIDATION      a field value is out of range     (400)
 *  - CLINIC_SETTINGS_QUERY_FAILED    storage refused the write         (500)
 */
final class ClinicSettingsException extends RuntimeException {
    public const AUTH_REQUIRED     = 'CLINIC_SETTINGS_AUTH_REQUIRED';
    public const SCOPE_REQUIRED    = 'CLINIC_SETTINGS_SCOPE_REQUIRED';
    public const PERMISSION_DENIED = 'CLINIC_SETTINGS_PERMISSION_DENIED';
    public const LICENSE_BLOCKED   = 'CLINIC_SETTINGS_LICENSE_BLOCKED';
    public const UNKNOWN_SECTION   = 'CLINIC_SETTINGS_UNKNOWN_SECTION';
    public const UNKNOWN_KEY       = 'CLINIC_SETTINGS_UNKNOWN_KEY';
    public const VALIDATION        = 'CLINIC_SETTINGS_VALIDATION';
    public const QUERY_FAILED      = 'CLINIC_SETTINGS_QUERY_FAILED';

    /**
     * @param array<string, mixed> $data extra payload (e.g. per-field errors)
     */
    public function __construct(
        private readonly string $error_code,
        string $message,
        int $http_status,
        private readonly array $data = array()
    ) {
        parent::__construct( $message, $http_status );
    }

    public function errorCode(): string {
        return $this->error_code;
    }

    public function httpStatus(): int {
        return $this->getCode() > 0 ? $this->getCode() : 400;
    }

    /**
     * @return array<string, mixed>
     */
    public function data(): array {
        return $this->data;
    }
}
