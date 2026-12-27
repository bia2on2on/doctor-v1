<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration\Fixtures;

/**
 * Shared assertions for the explanatory refusal page introduced by CPMS-20261224-059.
 *
 * Before 059 a refused request answered one terse sentence ("دسترسی ندارید").
 * 059 replaced that with `RefusalNotice::die_with()`: a 403/404 page that names
 * the refusal, explains WHY it happened and says WHO can put it right. The
 * integration tests that guarded those refusals kept asserting the old single
 * sentence, so they went red even though the security behaviour they exist to
 * protect (the request dies with 403 and never redirects) was intact and the
 * user-facing message had improved.
 *
 * Asserting the whole explanatory page instead of one phrase is STRICTLY
 * STRONGER than the previous assertion, not weaker: it pins the refusal wording,
 * the presence of the "why" sentence and the presence of the "who can fix it"
 * sentence, in addition to the die/no-redirect checks the tests already make.
 *
 * CPMS-20261224-078 — expectation repair only. No refusal path, status code or
 * security check is changed by this helper.
 */
final class RefusalPageAssert {

	/** The label that introduces the reason. */
	public const WHY_LABEL = 'چرا:';

	/** The label that names who can put it right. */
	public const WHO_LABEL = 'چه کسی می‌تواند درستش کند:';

	/**
	 * Assert that $message is the explanatory refusal page and carries $title.
	 *
	 * @param string $message the exact string the handler passed to wp_die().
	 * @param string $title   the expected refusal heading.
	 * @param string $context the assertion context message used by the caller.
	 */
	public static function is_explanatory_refusal( string $message, string $title, string $context ): void {
		\PHPUnit\Framework\Assert::assertStringContainsString(
			'<div dir="rtl"',
			$message,
			$context . ' — the refusal must be the explanatory page, not a bare string'
		);
		\PHPUnit\Framework\Assert::assertStringContainsString(
			$title,
			$message,
			$context . ' — the refusal must name what was refused'
		);
		\PHPUnit\Framework\Assert::assertStringContainsString(
			self::WHY_LABEL,
			$message,
			$context . ' — the refusal must explain why it happened'
		);
		\PHPUnit\Framework\Assert::assertStringContainsString(
			self::WHO_LABEL,
			$message,
			$context . ' — the refusal must say who can put it right'
		);
	}
}
