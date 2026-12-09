<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Handwriting\HandwritingException;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseSignature;
use ClinicCore\Domain\Licensing\LicenseStatus;
use WP_UnitTestCase;

/**
 * HANDWRITING-ENFORCE-1 — the `entitlements.features.handwriting` flag of the
 * stored signed document locks new handwriting use.
 *
 * Six cells, each through the real creation path (App::handwritingService()
 * -> createDocument / addPage / savePage / getPage / listDocuments):
 *   1) handwriting = true (JSON boolean) allows creation.
 *   2) handwriting = false refuses with HANDWRITING_FEATURE_NOT_LICENSED and
 *      writes no document and no page row.
 *   3) a document without the handwriting key refuses the same way, no rows.
 *   4) the string "true" and the number 1 are refused (strict boolean).
 *   5) a document and page created while allowed stay readable through the
 *      read path after the same install holds a handwriting = false document.
 *   6) a site with no stored document keeps its pre-change outcome
 *      (NOT_CONFIGURED and ACTIVATION_PENDING both still allow creation).
 *
 * Signing uses a keypair made here; the product receives only its public key
 * through the legacy `cpms_license_public_key` filter (the merged
 * LicensePasteFormSlashedPostTest pattern), and tearDown removes the filter.
 */
final class HandwritingFeatureEnforcementTest extends WP_UnitTestCase
{
    private const REFUSAL_CODE = 'HANDWRITING_FEATURE_NOT_LICENSED';
    private const REFUSAL_TEXT = 'قابلیت دست‌خط در مجوز فعلی فعال نیست.';

    private int $secretaryUserId = 0;
    private int $doctorUserId = 0;
    private int $clinicianId = 0;
    private string $keypair = '';
    private ?ClinicScope $previousScope = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        remove_all_filters('cpms_license_dev_mode');
        $this->previousScope = ScopeContext::tryGet();
        App::replaceExplicitScope(ClinicScope::forClinic(1));

        if (!LicenseSignature::available()) {
            $this->fail('sodium is required for the signed document fixtures');
        }
        $this->keypair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($this->keypair));
        remove_all_filters('cpms_license_public_key');
        add_filter('cpms_license_public_key', static fn (): string => $public);

        // Start each cell from "no stored document"; the per-test transaction
        // rolls this delete back, so the bootstrap fixture returns afterwards.
        App::db()->query('DELETE FROM ' . App::db()->table('cpms_license_state'));

        $this->secretaryUserId = $this->makeUser('hf_secretary', 'cpms_secretary');
        cpms_test_seed_membership($this->secretaryUserId, 1, 'cpms_secretary');
        $this->doctorUserId = $this->makeUser('hf_doctor', 'cpms_doctor');
        cpms_test_seed_membership($this->doctorUserId, 1, 'cpms_doctor');

        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                     (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
                 VALUES (1, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'Dr Hand Feature',
                $this->doctorUserId,
                $now,
                $now
            )
        );
        $this->clinicianId = (int) $wpdb->insert_id;
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        remove_all_filters('cpms_license_public_key');
        remove_all_filters('cpms_license_dev_mode');
        App::replaceExplicitScope($this->previousScope);
        $this->previousScope = null;
        parent::tearDown();
    }

    /**
     * Reached guard: HandwritingService::createDocument() ->
     * assert_licensed_new_use() -> assert_handwriting_feature_licensed(), where
     * the stored document carries features.handwriting = true and the method
     * returns before the refusal.
     * Fails without: a strict reader rejects the boolean `true` and the cell
     * gets HANDWRITING_FEATURE_NOT_LICENSED instead of a document.
     */
    public function testBooleanTrueAllowsDocumentCreation(): void
    {
        $this->installSignedDocument(['handwriting' => true]);
        self::assertSame(LicenseStatus::ACTIVE, App::licenseService()->currentState()['status']);

        $visitId = $this->makeConsultation();
        $doc = App::handwritingService()->createDocument($this->doctorUserId, $visitId, 'Allowed', []);

        self::assertGreaterThan(0, (int) $doc['id']);
        self::assertCount(1, $doc['pages'], 'the default page is created');
        self::assertSame(1, $this->documentCount());
    }

    /**
     * Reached guard: the refusal branch of assert_handwriting_feature_licensed()
     * for a stored document with features.handwriting = false.
     * Fails without: without the new condition the document is written and the
     * row counts move.
     */
    public function testBooleanFalseRefusesCreationAndWritesNoRow(): void
    {
        $this->installSignedDocument(['handwriting' => false]);
        $visitId = $this->makeConsultation();
        $documentsBefore = $this->documentCount();
        $pagesBefore = $this->pageCount();

        $failure = null;
        try {
            App::handwritingService()->createDocument($this->doctorUserId, $visitId, 'Refused', []);
        } catch (HandwritingException $exception) {
            $failure = $exception;
        }

        self::assertInstanceOf(HandwritingException::class, $failure, 'creation must be refused');
        self::assertSame(self::REFUSAL_CODE, $failure->errorCode);
        self::assertSame(403, $failure->httpStatus);
        self::assertSame(self::REFUSAL_TEXT, $failure->getMessage());
        self::assertSame($documentsBefore, $this->documentCount(), 'no document row is written');
        self::assertSame($pagesBefore, $this->pageCount(), 'no page row is written');
    }

    /**
     * Reached guard: the absence branch of the strict reader — a document with
     * no handwriting key reaches the same refusal.
     * Fails without: a permissive default would let the document through.
     */
    public function testMissingHandwritingKeyRefusesCreationAndWritesNoRow(): void
    {
        $this->installSignedDocument(['ocr' => true]);
        self::assertFalse(App::licenseService()->entitlements()->feature_is_enabled('handwriting'));

        $visitId = $this->makeConsultation();
        $documentsBefore = $this->documentCount();

        try {
            App::handwritingService()->createDocument($this->doctorUserId, $visitId, 'Refused', []);
            self::fail('a document without the handwriting key must be refused');
        } catch (HandwritingException $exception) {
            self::assertSame(self::REFUSAL_CODE, $exception->errorCode);
        }

        self::assertSame($documentsBefore, $this->documentCount(), 'no document row is written');
    }

    /**
     * Reached guard: the strict comparison inside feature_is_enabled() — the
     * string "true" and the number 1 are not the JSON boolean true.
     * Fails without: a `(bool)` coercion turns both into an enabled feature and
     * the second and third creations succeed.
     */
    public function testNonBooleanTrueValuesAreRefused(): void
    {
        $visitId = $this->makeConsultation();

        foreach (['"true"' => 'true', '1' => 1] as $label => $value) {
            $this->installSignedDocument(['handwriting' => $value]);
            self::assertFalse(
                App::licenseService()->entitlements()->feature_is_enabled('handwriting'),
                'value ' . $label . ' is not the boolean true'
            );

            try {
                App::handwritingService()->createDocument($this->doctorUserId, $visitId, 'Refused ' . $label, []);
                self::fail('value ' . $label . ' must be refused as not strictly boolean true');
            } catch (HandwritingException $exception) {
                self::assertSame(self::REFUSAL_CODE, $exception->errorCode, 'value ' . $label);
            }
        }
    }

    /**
     * Reached guard: getPage() and listDocuments() return stored strokes while
     * the stored document says features.handwriting = false; the second
     * createDocument() on the same visit is refused, proving the flag flipped.
     * Fails without: the flag would be ignored on the read path too, or the
     * later document would not have reached the store.
     */
    public function testStoredHandwritingStaysReadableAfterTheFlagTurnsOff(): void
    {
        $this->installSignedDocument(['handwriting' => true]);
        $visitId = $this->makeConsultation();
        $doc = App::handwritingService()->createDocument($this->doctorUserId, $visitId, 'History', []);
        $pageId = (int) $doc['pages'][0]['id'];
        $saved = App::handwritingService()->savePage($this->doctorUserId, $pageId, [
            'client_revision' => 1,
            'stroke_data' => $this->strokeData(),
            'saved_by' => 'manual',
        ], null);
        self::assertSame(200, $saved['status']);

        $this->installSignedDocument(['handwriting' => false]);

        $page = App::handwritingService()->getPage($this->doctorUserId, $pageId);
        self::assertCount(1, $page['strokes'], 'stored strokes stay readable');
        self::assertSame(1, (int) $page['client_revision']);
        $listed = App::handwritingService()->listDocuments($this->doctorUserId, $visitId);
        self::assertIsArray($listed['document'], 'the document stays listed');
        self::assertSame((int) $doc['id'], (int) $listed['document']['id']);

        try {
            App::handwritingService()->createDocument($this->doctorUserId, $visitId, 'New use', []);
            self::fail('the flipped flag must refuse a new document');
        } catch (HandwritingException $exception) {
            self::assertSame(self::REFUSAL_CODE, $exception->errorCode);
        }

        self::assertCount(
            1,
            App::handwritingService()->getPage($this->doctorUserId, $pageId)['strokes'],
            'the read path still returns the stored strokes after the refusal'
        );
    }

    /**
     * Reached guard: the early return in assert_handwriting_feature_licensed()
     * when no document row exists; the activation-window states decide exactly
     * as HandwritingFlowTest::testOpenedVisitHandwritingPersistsInNoLicensePlaceholderAndAdverseStates
     * recorded before this change.
     * Fails without: a fail-closed feature read on the no-document site would
     * turn both creations into HANDWRITING_FEATURE_NOT_LICENSED.
     */
    public function testNoDocumentSiteKeepsItsPreChangeOutcome(): void
    {
        global $wpdb;
        $visitId = $this->makeConsultation();
        $service = App::handwritingService();

        // NOT_CONFIGURED: no state row and no activation-window row.
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_license_install'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        self::assertSame(LicenseStatus::NOT_CONFIGURED, App::licenseService()->currentState()['status']);
        self::assertFalse(App::licenseService()->has_signed_document());
        $notConfigured = $service->createDocument($this->doctorUserId, $visitId, 'Not Configured', []);
        self::assertGreaterThan(0, (int) $notConfigured['id']);

        // ACTIVATION_PENDING: a fresh window, still without a document.
        $nowSql = App::db()->nowUtcSql();
        $wpdb->insert($wpdb->prefix . 'cpms_license_install', [
            'install_id' => bin2hex(random_bytes(16)),
            'environment' => 'production',
            'activation_window_started_at' => $nowSql,
            'activation_window_type' => 'fresh',
            'created_at' => $nowSql,
            'updated_at' => $nowSql,
        ]);
        self::assertSame(LicenseStatus::ACTIVATION_PENDING, App::licenseService()->currentState()['status']);
        $pending = $service->createDocument($this->doctorUserId, $visitId, 'Activation Pending', []);
        self::assertGreaterThan(0, (int) $pending['id']);
        $page = $service->addPage($this->doctorUserId, (int) $pending['id'], []);
        self::assertGreaterThan(0, (int) $page['id']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $features
     */
    private function installSignedDocument(array $features): void
    {
        $now = time();
        $payload = [
            'product' => 'cpms',
            'license_id' => 'owner-handwriting-flag',
            'install_id' => App::licenseService()->installId(),
            'issued_at' => $now - 3600,
            'expires_at' => $now + 30 * 86400,
            'revoked' => false,
            'suspended' => false,
            'entitlements' => ['features' => $features],
        ];
        $message = LicenseSignature::canonicalJson($payload);
        $signature = base64_encode(
            sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($this->keypair))
        );
        App::licenseService()->activateWithDocument($message, $signature);
    }

    /** Real visit taken to in_consultation, so the write lanes are open. */
    private function makeConsultation(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $seq = random_int(1000, 999999);
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                     (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
                 VALUES (1, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'MR-HF-' . $seq,
                'Feature',
                'P' . $seq,
                '0916' . sprintf('%07d', $seq),
                $now,
                $now
            )
        );
        $patientId = (int) $wpdb->insert_id;

        $visit = App::visitService()->walkIn($this->secretaryUserId, $patientId, $this->clinicianId);
        $visitId = (int) $visit['id'];
        App::visitService()->transition($this->doctorUserId, $visitId, 'call');
        App::visitService()->transition($this->doctorUserId, $visitId, 'start');

        return $visitId;
    }

    private function documentCount(): int
    {
        return (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_handwriting_documents'));
    }

    private function pageCount(): int
    {
        return (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_handwriting_pages'));
    }

    private function strokeData(): string
    {
        $stroke = [
            'id' => 's1',
            'tool' => 'pen',
            'color' => '#1a1a2e',
            'size' => 4,
            'points' => [[10, 20, 0.5, 1690000000], [40, 60, 0.8, 1690000050]],
        ];

        return base64_encode(gzencode(json_encode([$stroke], JSON_UNESCAPED_UNICODE) ?: '[]') ?: '[]');
    }

    private function makeUser(string $login, string $role): int
    {
        $userId = (int) wp_create_user($login . bin2hex(random_bytes(3)), 'pass-12345', $login . '@test.local');
        $user = get_userdata($userId);
        if ($user !== false) {
            $user->set_role($role);
        }

        return $userId;
    }
}
