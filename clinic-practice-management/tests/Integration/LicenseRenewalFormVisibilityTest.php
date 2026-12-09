<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SystemPage;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseStatus;
use ClinicCore\Tests\Support\LicenseRenewalFixture;
use WP_UnitTestCase;

/**
 * LICENSE-RENEW-1 scope A — the offline paste form is drawn in each readable
 * licence state for an operator who holds the existing capability, stays hidden
 * for a role without it, and the unreadable-state branch still shows the error
 * and no form.
 *
 * Cells (one class, no data providers):
 *   1) a site without a document renders the form and no renewal sentence;
 *   2) an ACTIVE document renders the form, the renewal sentence and the
 *      valid-document sentence;
 *   3) EXPIRING and GRACE render the form plus the renewal sentence and no
 *      valid-document sentence;
 *   4) an INVALID stored row renders the form plus the renewal sentence;
 *   5) a role without `cpms_config` gets the existing denial and no form;
 *   6) when the licence state read fails, the error block is drawn and no form
 *      reaches the page.
 *
 * State control: documents are installed through the real signed path for the
 * ACTIVE case; EXPIRING/GRACE/RESTRICTED are produced by shifting the stored
 * `issued_at`/`expires_at` to known offsets and re-signing, which keeps the
 * stored row verifiable. The unreadable case breaks the install-id read with a
 * `query` filter plus the strict database flag, which is the production shape
 * of that branch and needs no DDL.
 */
final class LicenseRenewalFormVisibilityTest extends WP_UnitTestCase
{
    use LicenseRenewalFixture;

    private const PAGE_MESSAGE = 'دسترسی ندارید';
    private const RENEWAL_HINT = 'تمدید یا جایگزینی سند';
    private const VALID_SENTENCE = 'سند مجوز معتبر است.';

    private int $administrator = 0;
    private int $subscriber = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        RolesAndCapabilities::register();
        \ClinicCore\Settings\Settings::flushCache();

        $this->administrator = (int) self::factory()->user->create(['role' => 'administrator']);
        $this->subscriber = (int) self::factory()->user->create(['role' => 'subscriber']);

        wp_set_current_user($this->administrator);
        self::assertTrue(current_user_can(RolesAndCapabilities::CONFIG));
        $this->renewal_clear_state();
        $this->install_renewal_keypair();
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        $this->remove_renewal_keypair();
        parent::tearDown();
    }

    /**
     * Reached guard: SystemPage::render() licence section — the readable-state
     * branch now draws the form without a status condition, so a site with no
     * document gets it, and the `configured` condition keeps the renewal
     * sentence out.
     * Fails without: the previous status list (which needed a pre-activation
     * status) or a hint that is printed unconditionally.
     */
    public function testFormIsRenderedWithoutADocumentAndWithoutTheRenewalSentence(): void
    {
        $rendered = $this->render_page();
        self::assertFalse($rendered['died'], 'the administrator reaches the system page');
        self::assertContains(
            $rendered['status'],
            [LicenseStatus::ACTIVATION_PENDING, LicenseStatus::ACTIVATION_GRACE, LicenseStatus::RESTRICTED],
            'a site without a document sits in the activation window, actual: ' . $rendered['status']
        );
        $this->assert_form_markup($rendered['html']);
        self::assertStringNotContainsString(self::RENEWAL_HINT, $rendered['html'], 'no renewal sentence without a document');
        self::assertStringNotContainsString(self::VALID_SENTENCE, $rendered['html'], 'no valid-document sentence without a document');
    }

    /**
     * Reached guard: the ACTIVE branch — form + renewal sentence + the
     * valid-document sentence, which the previous markup printed only in the
     * else-branch of the old status list.
     * Fails without: keeping the old status list hides the form for ACTIVE.
     */
    public function testFormAndSentencesAreRenderedWhileTheLicenceIsActive(): void
    {
        $this->paste_document($this->renewal_payload(['license_id' => 'lic-renewal-form-active']));
        $rendered = $this->render_page();

        self::assertFalse($rendered['died']);
        self::assertSame(LicenseStatus::ACTIVE, $rendered['status'], 'actual: ' . $rendered['status']);
        $this->assert_form_markup($rendered['html']);
        self::assertStringContainsString(self::RENEWAL_HINT, $rendered['html'], 'the renewal sentence is drawn above the form');
        self::assertStringContainsString(self::VALID_SENTENCE, $rendered['html'], 'the valid-document sentence stays for ACTIVE');
    }

    /**
     * Reached guard: the same form block for EXPIRING and GRACE (statuses the old
     * list carried), plus the renewal sentence in each.
     * Fails without: a status condition left in the render decision, or a
     * renewal sentence that is not tied to the stored document.
     */
    public function testFormAndRenewalSentenceAreRenderedInExpiringAndGrace(): void
    {
        foreach ([LicenseStatus::EXPIRING, LicenseStatus::GRACE] as $expected) {
            $this->renewal_clear_state();
            $this->paste_document($this->document_for_status($expected));

            $rendered = $this->render_page();
            self::assertFalse($rendered['died']);
            self::assertSame($expected, $rendered['status'], 'actual: ' . $rendered['status']);
            $this->assert_form_markup($rendered['html']);
            self::assertStringContainsString(self::RENEWAL_HINT, $rendered['html'], 'renewal sentence for ' . $expected);
            self::assertStringNotContainsString(self::VALID_SENTENCE, $rendered['html'], 'no valid-document sentence for ' . $expected);
        }
    }

    /**
     * Reached guard: the same form block for a stored row the state machine reads as
     * INVALID (verified document without a usable expiry), and the renewal sentence
     * driven by the stored row rather than by the status.
     * Fails without: an INVALID status dropped from the render decision loses the
     * only way an operator can replace a broken document.
     */
    public function testFormAndRenewalSentenceAreRenderedForAnInvalidDocument(): void
    {
        $this->renewal_clear_state();
        $this->paste_document($this->document_without_expiry());

        $rendered = $this->render_page();
        self::assertFalse($rendered['died']);
        self::assertSame(LicenseStatus::INVALID, $rendered['status'], 'actual: ' . $rendered['status']);
        $this->assert_form_markup($rendered['html']);
        self::assertStringContainsString(self::RENEWAL_HINT, $rendered['html'], 'renewal sentence for INVALID');
        self::assertStringNotContainsString(self::VALID_SENTENCE, $rendered['html']);
    }

    /**
     * Reached guard: SystemPage::render() first capability check (cpms_config) —
     * wp_die fires before the licence markup is produced.
     * Fails without: removing the capability check lets a subscriber read the
     * paste form.
     */
    public function testFormStaysHiddenFromARoleWithoutTheCapability(): void
    {
        $this->paste_document($this->renewal_payload(['license_id' => 'lic-renewal-form-denied']));
        $rendered = $this->render_page($this->subscriber);

        self::assertTrue($rendered['died'], 'the guard stops the request');
        self::assertSame(self::PAGE_MESSAGE, $rendered['message']);
        self::assertStringNotContainsString('name="payload_json"', $rendered['html'], 'no form reaches a denied role');
        self::assertStringNotContainsString(self::RENEWAL_HINT, $rendered['html']);
    }

    /**
     * Reached guard: the `$licError !== null || $lic === null` branch of the licence
     * section, which answers the error and skips the form block.
     * Fails without: rendering the form outside that guard would offer the paste
     * box on a page whose licence state is unreadable.
     *
     * The unreadable state is produced without DDL: the strict database flag plus
     * a `query` filter that breaks the install-id read make `statusMeta()` throw,
     * which is the production shape of that branch. The filter and the flag are
     * removed in the finally block.
     */
    public function testUnreadableStateStillShowsTheErrorAndNoForm(): void
    {
        global $wpdb;
        $installTable = App::db()->table('cpms_license_install');
        $db = App::db();
        $previousSuppression = (bool) $wpdb->suppress_errors(true);
        $fault = static function ($query) use ($installTable): string {
            $sql = (string) $query;
            if (str_contains($sql, $installTable)) {
                return 'SELECT cpms_fault_injection_no_such_column FROM ' . $installTable . ' LIMIT 1';
            }

            return $sql;
        };
        add_filter('query', $fault, 5);
        $db->setStrict(true);

        try {
            $rendered = $this->render_page();
            self::assertFalse($rendered['died'], 'the page still renders');
            self::assertStringContainsString('وضعیت مجوز قابل خواندن نیست', $rendered['html'], 'the error block is drawn');
            self::assertStringNotContainsString('name="payload_json"', $rendered['html'], 'no form without a readable state');
        } finally {
            $db->setStrict(false);
            remove_filter('query', $fault, 5);
            $wpdb->suppress_errors($previousSuppression);
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function assert_form_markup(string $html): void
    {
        self::assertStringContainsString('<h2>مجوز</h2>', $html, 'the licence section is drawn');
        self::assertStringContainsString('name="payload_json"', $html, 'the document field is rendered');
        self::assertStringContainsString('name="signature_b64"', $html, 'the signature field is rendered');
        self::assertStringContainsString('value="cpms_license_offline"', $html, 'the form posts to the offline action');
        self::assertStringContainsString('id="cpms-install-id-full"', $html, 'the full install id stays available for the document');
        self::assertStringContainsString('cpms_license_offline', $html, 'the nonce action of the paste form is unchanged');
    }

    /**
     * A verifiable document whose stored row has no usable expiry: the service
     * accepts it (issued_at is 0, so the date-order rule is skipped) and the state
     * machine reads it as INVALID/missing_expiry.
     *
     * @return array<string, mixed>
     */
    private function document_without_expiry(): array
    {
        return array_merge(
            $this->renewal_payload(['license_id' => 'lic-renewal-form-invalid', 'issued_at' => 0]),
            ['expires_at' => 0]
        );
    }

    /**
     * A verifiable document that lands in the requested status band.
     *
     * @return array<string, mixed>
     */
    private function document_for_status(string $status): array
    {
        $now = time();
        if (LicenseStatus::EXPIRING === $status) {
            $expiresAt = $now + 2 * 86400;
        } elseif (LicenseStatus::GRACE === $status) {
            $expiresAt = $now - 3 * 86400;
        } else {
            $expiresAt = $now - 20 * 86400;
        }

        return $this->renewal_payload([
            'license_id' => 'lic-renewal-form-' . $status,
            'issued_at' => $expiresAt - 200 * 86400,
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * @return array{died: bool, message: string, html: string, status: string}
     */
    private function render_page(?int $actor = null): array
    {
        wp_set_current_user($actor ?? $this->administrator);
        ScopeContext::clear();
        App::resetScope();
        $development = static fn (): bool => false;
        add_filter('cpms_license_dev_mode', $development, 99);

        $captured = ['died' => false, 'message' => '', 'html' => '', 'status' => ''];
        $die = static function ($message) use (&$captured): void {
            $captured['died'] = true;
            $captured['message'] = is_scalar($message) ? (string) $message : '';
            throw new \RuntimeException('RENEWAL_FORM_DIE');
        };
        $dieFilter = static fn () => $die;
        add_filter('wp_die_handler', $dieFilter);

        try {
            try {
                $captured['status'] = (string) App::licenseService()->statusMeta()['status'];
            } catch (\Throwable) {
                $captured['status'] = '';
            }
            ob_start();
            try {
                SystemPage::render();
            } catch (\RuntimeException $exception) {
                if ('RENEWAL_FORM_DIE' !== $exception->getMessage()) {
                    throw $exception;
                }
            } finally {
                $captured['html'] = (string) ob_get_clean();
            }
        } finally {
            remove_filter('wp_die_handler', $dieFilter);
            remove_filter('cpms_license_dev_mode', $development, 99);
            wp_set_current_user(0);
            ScopeContext::clear();
            App::resetScope();
        }

        return $captured;
    }
}
