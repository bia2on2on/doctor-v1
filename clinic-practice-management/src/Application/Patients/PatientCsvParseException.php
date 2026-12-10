<?php

declare(strict_types=1);

namespace ClinicCore\Application\Patients;

use RuntimeException;

final class PatientCsvParseException extends RuntimeException {

    public function __construct( public readonly string $error_code, string $message ) {
        parent::__construct( $message );
    }
}
