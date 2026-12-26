<?php

declare(strict_types=1);

namespace ClinicCore\Application\Settings;

use RuntimeException;

/**
 * خطای دامنهٔ تنظیمات مطب — پیام فارسی + کد پایدار + وضعیت HTTP.
 *
 * الگوی مستقر پروژه (BookingException / ClinicProfileException): پیام در مرز
 * REST/ادمین به پاسخ ساختاریافته تبدیل می‌شود، پس خودِ پیام domain payload است.
 */
final class PracticeSettingsException extends RuntimeException {

	public const AUTH_REQUIRED     = 'PRACTICE_SETTINGS_AUTH_REQUIRED';
	public const SCOPE_REQUIRED    = 'PRACTICE_SETTINGS_SCOPE_REQUIRED';
	public const PERMISSION_DENIED = 'PRACTICE_SETTINGS_PERMISSION_DENIED';
	public const LICENSE_BLOCKED   = 'PRACTICE_SETTINGS_LICENSE_BLOCKED';
	public const RESTORE_BLOCKED   = 'PRACTICE_SETTINGS_RESTORE_BLOCKED';
	public const VALIDATION_FAILED = 'PRACTICE_SETTINGS_VALIDATION_FAILED';
	public const NOT_FOUND         = 'PRACTICE_SETTINGS_NOT_FOUND';
	public const STORAGE_FAILED    = 'PRACTICE_SETTINGS_STORAGE_FAILED';

	/** @param array<string, mixed> $details */
	private function __construct(
		private readonly string $error_code,
		string $message,
		private readonly int $http_status,
		private readonly array $details = array()
	) {
		parent::__construct( $message );
	}

	/** @param array<string, mixed> $details */
	public static function of( string $code, string $message, int $http_status, array $details = array() ): self {
		return new self( $code, $message, $http_status, $details );
	}

	public function error_code(): string {
		return $this->error_code;
	}

	public function http_status(): int {
		return $this->http_status;
	}

	/** @return array<string, mixed> */
	public function details(): array {
		return $this->details;
	}
}
