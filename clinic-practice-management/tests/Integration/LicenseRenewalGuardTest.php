<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseStatus;
use ClinicCore\Tests\Support\LicenseRenewalFixture;
use WP_UnitTestCase;

/**
 * LICENSE-RENEW-1 scope B — the paste path refuses a document whose issue date
 * is older than the stored one, and only after both documents verified.
 *
 * Cells (one class, no data providers):
 *   1) a newer valid document replaces the stored one (new identifier, later
 *      expiry) and the status is recomputed;
 *   2) an older document with a valid signature is refused with the dedicated
 *      code and the stored row stays byte-identical;
 *   3) a newer document with a broken signature answers the signature refusal,
 *      not the older-document code (order proof for the owner's condition), and
 *      the same holds for an older document with a broken signature;
 *   4) a stored row that no longer verifies is skipped by the comparison, so a
 *      valid incoming document is accepted;
 *   5) an incoming document without a positive issue date is refused while the
 *      stored one carries a positive issue date, and a legacy stored document
 *      without one is not used as a comparison basis;
 *   6) applying the same document twice keeps one row with identical bytes;
 *   7) an equal issue date with a different document is accepted;
 *   8) an expired stored document is replaced and the status and the entitlement
 *      snapshot follow the new document in the same request.
 *
 * Signing uses `LicenseRenewalFixture` (keypair per test, legacy verifier
 * filter, removed in tearDown).
 */
final class LicenseRenewalGuardTest extends WP_UnitTestCase
{
    use LicenseRenewalFixture;

    private const OLDER_THAN_CURRENT = 'CLINIC_LICENSE_DOCUMENT_OLDER_THAN_CURRENT';
    private const INVALID = 'CLINIC_LICENSE_INVALID';

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        \ClinicCore\Settings\Settings::flushCache();
        remove_all_filters('cpms_license_dev_mode');
        $this->renewal_clear_state();
        $this->install_renewal_keypair();
    }

    protected function tearDown(): void
    {
        $this->remove_renewal_keypair();
        \ClinicCore\Settings\Settings::flushCache();
        parent::tearDown();
    }

    /**
     * Reached guard: LicenseService::activateWithPastedDocument() line of the
     * stored-issued-at comparison — incoming issued_at is greater than the stored
     * issued_at, so the refusal branch is not taken and saveVerified() runs.
     * Fails without: a comparison that also refuses an equal-or-newer document,
     * or a guard placed after the write.
     */
    public function testNewerDocumentReplacesTheStoredOne(): void
    {
        $base = time() - 7200;
        $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-old',
            'issued_at' => $base,
            'expires_at' => $base + 30 * 86400,
        ]));
        $before = $this->renewal_state_row();
        self::assertIsArray($before);

        $meta = $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-new',
            'issued_at' => $base + 3600,
            'expires_at' => $base + 400 * 86400,
        ]));

        self::assertSame(LicenseStatus::ACTIVE, $meta['status']);
        self::assertSame(1, $this->renewal_state_row_count(), 'the single state row is updated in place');
        $after = $this->renewal_state_row();
        self::assertIsArray($after);
        self::assertSame('lic-renewal-new', (string) $after['license_id']);
        self::assertSame((int) $before['id'], (int) $after['id'], 'the same row id keeps its place');
        self::assertSame(
            $base + 400 * 86400,
            (int) (json_decode((string) $after['payload_json'], true)['expires_at'] ?? 0),
            'the newer expiry is stored'
        );
    }

    /**
     * Reached guard: the `$incoming_issued_at < $current_issued_at` branch of
     * activateWithPastedDocument(), reached only after assert_document_acceptable()
     * passed for the incoming document and verified_stored_issued_at() returned
     * the stored value.
     * Fails without: removing the comparison stores the older document and the
     * row bytes change.
     */
    public function testOlderDocumentIsRefusedAndTheStoredRowStaysIdentical(): void
    {
        $base = time() - 7200;
        $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-current',
            'issued_at' => $base + 3600,
            'expires_at' => $base + 90 * 86400,
        ]));
        $before = $this->renewal_state_row();
        self::assertIsArray($before);

        $code = $this->paste_document_expecting_refusal($this->renewal_payload([
            'license_id' => 'lic-renewal-rollback',
            'issued_at' => $base,
            'expires_at' => $base + 30 * 86400,
        ]));

        self::assertSame(self::OLDER_THAN_CURRENT, $code);
        $after = $this->renewal_state_row();
        self::assertIsArray($after);
        self::assertSame((string) $before['license_id'], (string) $after['license_id']);
        self::assertSame((string) $before['payload_json'], (string) $after['payload_json'], 'no write on refusal');
        self::assertSame((string) $before['signature_b64'], (string) $after['signature_b64'], 'no write on refusal');
        self::assertSame((string) $before['verified_at'], (string) $after['verified_at']);
        self::assertSame(1, $this->renewal_state_row_count());
    }

    /**
     * Reached guard: assert_document_acceptable() -> LicenseSignature check of the
     * incoming document, which runs before the stored document is read.
     * Fails without: comparing issue dates before verifying the signature would
     * answer the older-document code for a newer document with a broken signature.
     */
    public function testBrokenSignatureAnswersTheSignatureRefusalForNewerAndOlderDocuments(): void
    {
        $base = time() - 7200;
        $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-anchor',
            'issued_at' => $base + 3600,
            'expires_at' => $base + 90 * 86400,
        ]));
        $before = $this->renewal_state_row();
        self::assertIsArray($before);

        $newer = $this->renewal_payload([
            'license_id' => 'lic-renewal-forged-newer',
            'issued_at' => $base + 7200,
            'expires_at' => $base + 200 * 86400,
        ]);
        self::assertSame(
            self::INVALID,
            $this->paste_document_expecting_refusal($newer, $this->renewal_bad_signature($newer))
        );

        $older = $this->renewal_payload([
            'license_id' => 'lic-renewal-forged-older',
            'issued_at' => $base,
            'expires_at' => $base + 30 * 86400,
        ]);
        self::assertSame(
            self::INVALID,
            $this->paste_document_expecting_refusal($older, $this->renewal_bad_signature($older))
        );

        $after = $this->renewal_state_row();
        self::assertIsArray($after);
        self::assertSame((string) $before['payload_json'], (string) $after['payload_json'], 'a broken signature writes nothing');
        self::assertSame((string) $before['signature_b64'], (string) $after['signature_b64']);
        self::assertSame(1, $this->renewal_state_row_count());
    }

    /**
     * Reached guard: the `null` return of verified_stored_issued_at() when the
     * stored row no longer verifies, which skips the comparison.
     * Fails without: comparing against the unverified stored payload would refuse
     * this valid incoming document as older.
     */
    public function testUnverifiableStoredRowIsSkippedAndTheIncomingDocumentIsStored(): void
    {
        $base = time() - 7200;
        $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-tampered',
            'issued_at' => $base + 3600,
            'expires_at' => $base + 90 * 86400,
        ]));

        $tampered = base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_BYTES));
        App::db()->update(
            'cpms_license_state',
            ['signature_b64' => $tampered],
            ['id' => (int) ($this->renewal_state_row()['id'] ?? 0)]
        );

        $meta = $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-after-tamper',
            'issued_at' => $base,
            'expires_at' => $base + 30 * 86400,
        ]));

        self::assertSame(LicenseStatus::ACTIVE, $meta['status']);
        self::assertSame('lic-renewal-after-tamper', (string) ($this->renewal_state_row()['license_id'] ?? ''));
        self::assertSame(1, $this->renewal_state_row_count());
    }

    /**
     * Reached guard: the `$incoming_issued_at <= 0` arm of the same comparison for a
     * document without a positive issue date, and the `null` return of
     * verified_stored_issued_at() for a legacy stored row (issued_at 0).
     * Fails without: treating a missing issue date as "newer" accepts it; a guard
     * that compares unconditionally refuses the legacy-to-legacy case.
     */
    public function testMissingIssueDateIsRefusedAgainstAVerifiedStoredDateAndAcceptedFromALegacyRow(): void
    {
        $base = time() - 7200;
        $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-dated',
            'issued_at' => $base + 3600,
            'expires_at' => $base + 90 * 86400,
        ]));

        $undated = $this->renewal_payload([
            'license_id' => 'lic-renewal-undated',
            'issued_at' => 0,
            'expires_at' => $base + 200 * 86400,
        ]);
        self::assertSame(self::OLDER_THAN_CURRENT, $this->paste_document_expecting_refusal($undated));

        $this->renewal_clear_state();
        $legacy = $this->renewal_payload([
            'license_id' => 'lic-renewal-legacy',
            'issued_at' => 0,
            'expires_at' => $base + 60 * 86400,
        ]);
        $this->paste_document($legacy);

        $meta = $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-legacy-second',
            'issued_at' => 0,
            'expires_at' => $base + 120 * 86400,
        ]));
        self::assertSame(LicenseStatus::ACTIVE, $meta['status']);
        self::assertSame('lic-renewal-legacy-second', (string) ($this->renewal_state_row()['license_id'] ?? ''));
    }

    /**
     * Reached guard: the comparison accepts an equal issue date, and
     * LicenseRepository::saveVerified() updates the first row instead of inserting.
     * Fails without: a strict `<` vs `<=` mix-up refuses the second application, and
     * an insert-instead-of-update path leaves two rows.
     */
    public function testApplyingTheSameDocumentTwiceKeepsOneIdenticalRow(): void
    {
        $payload = $this->renewal_payload([
            'license_id' => 'lic-renewal-idempotent',
            'issued_at' => time() - 3600,
            'expires_at' => time() + 200 * 86400,
        ]);

        $first = $this->paste_document($payload);
        $rowAfterFirst = $this->renewal_state_row();
        self::assertIsArray($rowAfterFirst);

        $second = $this->paste_document($payload);
        $rowAfterSecond = $this->renewal_state_row();
        self::assertIsArray($rowAfterSecond);

        self::assertSame($first['status'], $second['status'], 'the same document keeps the same status');
        self::assertSame(1, $this->renewal_state_row_count(), 'no duplicate row');
        self::assertSame((int) $rowAfterFirst['id'], (int) $rowAfterSecond['id']);
        self::assertSame((string) $rowAfterFirst['license_id'], (string) $rowAfterSecond['license_id']);
        self::assertSame((string) $rowAfterFirst['payload_json'], (string) $rowAfterSecond['payload_json']);
        self::assertSame((string) $rowAfterFirst['signature_b64'], (string) $rowAfterSecond['signature_b64']);
    }

    /**
     * Reached guard: the comparison runs with incoming == stored issue date and a
     * different identifier, so the refusal branch is not taken.
     * Fails without: a comparison written as "different documents must get newer
     * dates" would refuse the same-date replacement.
     */
    public function testEqualIssueDateWithADifferentDocumentIsAccepted(): void
    {
        $issuedAt = time() - 3600;
        $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-same-instant-a',
            'issued_at' => $issuedAt,
            'expires_at' => time() + 90 * 86400,
        ]));

        $meta = $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-same-instant-b',
            'issued_at' => $issuedAt,
            'expires_at' => time() + 180 * 86400,
        ]));

        self::assertSame(LicenseStatus::ACTIVE, $meta['status']);
        self::assertSame('lic-renewal-same-instant-b', (string) ($this->renewal_state_row()['license_id'] ?? ''));
        self::assertSame(1, $this->renewal_state_row_count());
    }

    /**
     * Reached guard: saveVerified() writes the replacement and both readers rebuild
     * from the stored payload inside the same request — the status comes from the
     * dates (LicenseStateMachine::compute()) and the entitlements from
     * `entitlements.features` (EntitlementRegistry::feature_is_enabled()).
     * Fails without: a cached status keeps RESTRICTED after the replacement, or a
     * cached entitlement snapshot keeps the flag of the previous document.
     *
     * The expired document carries `handwriting` true and the replacement switches it
     * off, so the flag flip is part of the stored payload rather than a side effect
     * of the status.
     */
    public function testExpiredStoredDocumentIsReplacedAndTheStatusIsRecomputedAtOnce(): void
    {
        $expiredAt = time() - 20 * 86400;
        $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-expired',
            'issued_at' => $expiredAt - 365 * 86400,
            'expires_at' => $expiredAt,
            'entitlements' => ['features' => ['handwriting' => true, 'updates' => true]],
        ]));
        self::assertSame(LicenseStatus::RESTRICTED, App::licenseService()->currentState()['status']);
        self::assertTrue(
            App::licenseService()->entitlements()->feature_is_enabled('handwriting'),
            'the expired document still declares the flag in its payload'
        );

        $meta = $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-restored',
            'issued_at' => time() - 60,
            'expires_at' => time() + 365 * 86400,
            'entitlements' => ['features' => ['handwriting' => false, 'updates' => true]],
        ]));

        self::assertSame(LicenseStatus::ACTIVE, $meta['status']);
        self::assertSame(LicenseStatus::ACTIVE, App::licenseService()->currentState()['status'], 'same request, new status');
        self::assertFalse(
            App::licenseService()->entitlements()->feature_is_enabled('handwriting'),
            'the entitlement snapshot follows the new document in the same request'
        );
        self::assertTrue(App::licenseService()->entitlements()->hasFeature('updates'));
        self::assertSame(1, $this->renewal_state_row_count(), 'one row after the replacement');
    }
}
