<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Handwriting\HandwritingException;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseStatus;
use ClinicCore\Tests\Support\LicenseRenewalFixture;
use WP_UnitTestCase;

/**
 * LICENSE-RENEW-1 scope D — `addPage()` and `savePage()` follow the stored
 * document's `handwriting` entitlement, and a replacement document takes effect
 * on the next write in the same install.
 *
 * Cells (one class, no data providers):
 *   1) with a signed document whose `handwriting` is the JSON boolean true both
 *      `addPage()` and `savePage()` succeed on a consultation opened before the
 *      document was replaced;
 *   2) after a newer replacement document without `handwriting`, the very next
 *      `addPage()` and `savePage()` are refused with
 *      HANDWRITING_FEATURE_NOT_LICENSED and no page row is written;
 *   3) the same document applied twice keeps the allowance (the paste path is
 *      harmless) and the page writes still succeed.
 *
 * Documents in this class sit inside the ACTIVE band (expiry in the future,
 * issue date in the past) so the refusal under test is the feature flag, not a
 * licence window. Signing uses `LicenseRenewalFixture`.
 */
final class HandwritingReplacementLockTest extends WP_UnitTestCase
{
    use LicenseRenewalFixture;

    private const REFUSAL_CODE = 'HANDWRITING_FEATURE_NOT_LICENSED';

    private int $secretaryUserId = 0;
    private int $doctorUserId = 0;
    private int $clinicianId = 0;
    private ?ClinicScope $previousScope = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        remove_all_filters('cpms_license_dev_mode');
        $this->previousScope = ScopeContext::tryGet();
        App::replaceExplicitScope(ClinicScope::forClinic(1));

        $this->renewal_clear_state();
        $this->install_renewal_keypair();

        $this->secretaryUserId = $this->make_user('hrl_secretary', 'cpms_secretary');
        cpms_test_seed_membership($this->secretaryUserId, 1, 'cpms_secretary');
        $this->doctorUserId = $this->make_user('hrl_doctor', 'cpms_doctor');
        cpms_test_seed_membership($this->doctorUserId, 1, 'cpms_doctor');

        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                     (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
                 VALUES (1, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'Dr Renewal Lock',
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
        App::replaceExplicitScope($this->previousScope);
        $this->previousScope = null;
        $this->remove_renewal_keypair();
        parent::tearDown();
    }

    /**
     * Reached guard: HandwritingService::assert_licensed_new_use() ->
     * assert_handwriting_feature_licensed(), where the stored document answers the
     * boolean true and the method returns before the refusal.
     * Fails without: a reader that does not see the replaced document's flag (a
     * cached entitlement snapshot) refuses this write.
     */
    public function testAddPageAndSavePageAreAllowedWhileTheFlagIsOn(): void
    {
        $this->paste_document($this->document_with_handwriting(true));
        self::assertSame(LicenseStatus::ACTIVE, App::licenseService()->currentState()['status']);

        $visitId = $this->make_consultation();
        $document = App::handwritingService()->createDocument($this->doctorUserId, $visitId, 'Allowed', []);
        $page = App::handwritingService()->addPage($this->doctorUserId, (int) $document['id'], []);
        self::assertGreaterThan(0, (int) $page['id']);

        $saved = App::handwritingService()->savePage($this->doctorUserId, (int) $page['id'], [
            'client_revision' => 1,
            'stroke_data' => $this->stroke_data(),
            'saved_by' => 'manual',
        ], null);
        self::assertSame(200, $saved['status']);
    }

    /**
     * Reached guard: the refusal branch of assert_handwriting_feature_licensed()
     * for the replacement document that omits `handwriting`, reached from both
     * addPage() and savePage().
     * Fails without: an entitlement snapshot captured earlier in the request or a
     * guard that ignores the replacement document allows both writes.
     */
    public function testReplacementWithoutTheFlagRefusesAddPageAndSavePage(): void
    {
        $this->paste_document($this->document_with_handwriting(true));
        $visitId = $this->make_consultation();
        $document = App::handwritingService()->createDocument($this->doctorUserId, $visitId, 'Seeded', []);
        $page = App::handwritingService()->addPage($this->doctorUserId, (int) $document['id'], []);
        $pageId = (int) $page['id'];

        $this->paste_document($this->document_with_handwriting(false));
        self::assertSame(LicenseStatus::ACTIVE, App::licenseService()->currentState()['status']);
        self::assertFalse(App::licenseService()->entitlements()->feature_is_enabled('handwriting'));

        $pagesBefore = $this->page_count();
        $addFailure = null;
        try {
            App::handwritingService()->addPage($this->doctorUserId, (int) $document['id'], []);
        } catch (HandwritingException $exception) {
            $addFailure = $exception;
        }
        self::assertInstanceOf(HandwritingException::class, $addFailure, 'addPage is refused');
        self::assertSame(self::REFUSAL_CODE, $addFailure->errorCode);
        self::assertSame($pagesBefore, $this->page_count(), 'no page row is written');

        $saveFailure = null;
        try {
            App::handwritingService()->savePage($this->doctorUserId, $pageId, [
                'client_revision' => 1,
                'stroke_data' => $this->stroke_data(),
                'saved_by' => 'manual',
            ], null);
        } catch (HandwritingException $exception) {
            $saveFailure = $exception;
        }
        self::assertInstanceOf(HandwritingException::class, $saveFailure, 'savePage is refused');
        self::assertSame(self::REFUSAL_CODE, $saveFailure->errorCode);
        self::assertSame(0, (int) App::handwritingService()->getPage($this->doctorUserId, $pageId)['client_revision']);
    }

    /**
     * Reached guard: the same allowance branch after the identical document is
     * pasted a second time (equal issue date, one stored row).
     * Fails without: a comparison that refuses or corrupts the second application
     * breaks the allowance for the next write.
     */
    public function testApplyingTheSameDocumentTwiceKeepsTheAllowance(): void
    {
        $payload = $this->document_with_handwriting(true);
        $this->paste_document($payload);
        $first = $this->renewal_state_row();
        self::assertIsArray($first);

        $this->paste_document($payload);
        $second = $this->renewal_state_row();
        self::assertIsArray($second);
        self::assertSame(1, $this->renewal_state_row_count());
        self::assertSame((string) $first['payload_json'], (string) $second['payload_json']);
        self::assertSame((string) $first['signature_b64'], (string) $second['signature_b64']);

        $visitId = $this->make_consultation();
        $document = App::handwritingService()->createDocument($this->doctorUserId, $visitId, 'After re-paste', []);
        $page = App::handwritingService()->addPage($this->doctorUserId, (int) $document['id'], []);
        self::assertGreaterThan(0, (int) $page['id']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * A document in the ACTIVE band, with or without the handwriting flag.
     *
     * @return array<string, mixed>
     */
    private function document_with_handwriting(bool $enabled): array
    {
        $features = $enabled ? ['handwriting' => true] : ['updates' => true];

        return $this->renewal_payload([
            'license_id' => $enabled ? 'lic-renewal-hw-on' : 'lic-renewal-hw-off',
            'issued_at' => time() + ($enabled ? 0 : 60),
            'expires_at' => time() + 365 * 86400,
            'entitlements' => ['features' => $features],
        ]);
    }

    /** Real visit taken to in_consultation with an explicit clinic scope. */
    private function make_consultation(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $seq = random_int(1000, 999999);
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                     (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
                 VALUES (1, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'MR-HRL-' . $seq,
                'Renewal',
                'L' . $seq,
                '0917' . sprintf('%07d', $seq),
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

    private function page_count(): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_handwriting_pages')
        );
    }

    private function stroke_data(): string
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

    private function make_user(string $login, string $role): int
    {
        $userId = (int) wp_create_user($login . bin2hex(random_bytes(3)), 'pass-12345', $login . '@test.local');
        $user = get_userdata($userId);
        if ($user !== false) {
            $user->set_role($role);
        }

        return $userId;
    }
}
