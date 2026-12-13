<?php
/**
 * D5 — the licence-blocked refusal is a failure, so the staff page must paint it
 * in the error notice, not the green success notice.
 *
 * The page is rendered for real: the refusal is stored in the page's own notice
 * slot exactly as the write paths store it, and the printed class is read from
 * the output.
 */
declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\StaffManagementPage;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

final class StaffNoticeLicenceBlockedIsErrorTest extends WP_UnitTestCase
{
    /** The refusal text the page's write paths store (same literal, same constant). */
    private const REFUSAL = 'مجوز سامانه اجازهٔ این تغییر را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند.';

    private int $admin = 0;

    private int $clinic = 0;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(0);
        App::resetScope();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();

        $this->admin = (int) wp_create_user('d5_admin_' . bin2hex(random_bytes(3)), 'test-password-123', 'd5-admin@test.local');
        get_userdata($this->admin)->set_role('cpms_manager');

        $this->clinic = (int) App::db()->fetchValue('SELECT id FROM ' . App::db()->table('cpms_clinics') . ' ORDER BY id ASC LIMIT 1');
        self::assertGreaterThan(0, $this->clinic, 'fixture: seeded Clinic');
        cpms_test_seed_membership($this->admin, $this->clinic, 'cpms_manager');

        // The page reads its Clinic from the request selector, as the screen does.
        $_GET['clinic_id'] = (string) $this->clinic;
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        unset($_GET['clinic_id']);
        delete_transient('cpms_staff_notice');
        \ClinicCore\Settings\Settings::flushCache();
        App::resetScope();
        parent::tearDown();
    }

    /** The licence refusal renders in the error notice. */
    public function testLicenceRefusalRendersAsAnErrorNotice(): void
    {
        $html = $this->renderWithNotice(self::REFUSAL);

        self::assertStringContainsString(self::REFUSAL, $html, 'the notice is rendered');
        self::assertMatchesRegularExpression(
            '/<div class="notice notice-error[^"]*"[^>]*><p>' . preg_quote(esc_html(self::REFUSAL), '/') . '/',
            $html,
            'the refusal is an error notice, not a success notice'
        );
        self::assertStringNotContainsString('notice-success', $html, 'no green box for the refusal');
    }

    /** An ordinary save stays green, and a «خطا»-prefixed failure stays red. */
    public function testAnOrdinarySaveStaysGreenAndAPrefixedFailureStaysRed(): void
    {
        $saved = $this->renderWithNotice('ذخیره شد.');
        self::assertMatchesRegularExpression('/<div class="notice notice-success[^"]*"/', $saved, 'a save keeps the green notice');

        $failed = $this->renderWithNotice('خطا: درخواست انتساب نامعتبر است.');
        self::assertMatchesRegularExpression('/<div class="notice notice-error[^"]*"/', $failed, 'an error keeps the red notice');
    }

    /** The one-line refusal read from the page's own constant is the rendered one. */
    public function testTheRenderedRefusalIsThePagesOwnConstant(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Admin/StaffManagementPage.php');
        self::assertMatchesRegularExpression(
            "/private const LICENSE_BLOCKED_MESSAGE = '" . preg_quote(self::REFUSAL, '/') . "';/",
            $source,
            'the page stores exactly this refusal, so the classification matches the real text'
        );
    }

    private function renderWithNotice(string $notice): string
    {
        wp_set_current_user($this->admin);
        set_transient('cpms_staff_notice', $notice, 60);

        $level = ob_get_level();
        ob_start();
        try {
            StaffManagementPage::render();
        } finally {
            $html = (string) ob_get_contents();
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return $html;
    }
}
