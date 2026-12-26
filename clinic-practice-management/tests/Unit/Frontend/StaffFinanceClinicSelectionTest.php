<?php
/** Source + runtime gate for the finance Clinic selection and the pricing context target. */
declare(strict_types=1);

namespace ClinicCore\Tests\Unit\Frontend;

use PHPUnit\Framework\TestCase;

/**
 * Pack B:
 *  - the finance board names its trusted Clinic before its first request, so a
 *    staff account with two memberships no longer meets 400 CLINIC_SCOPE_REQUIRED
 *    on the first context read;
 *  - the pricing context query carries no `location_id` for the clinic-wide
 *    target, because that target is 0 and the read route rejects 0;
 *  - the fee-save write keeps `location_id` 0 as the clinic-wide target.
 *
 * This is a NEW test file: existing specs are untouched. The runtime behaviour
 * (real inline scripts in a Node `vm`) is proven by
 * tests/js/staff-finance-clinic-first-request.spec.js, shelled out below so that
 * a missing node FAILS instead of skipping.
 */
final class StaffFinanceClinicSelectionTest extends TestCase
{
    /** @return string */
    private function finance(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/templates/staff-finance-board.php');
    }

    /** @return string */
    private function pricing(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/templates/staff-pricing.php');
    }

    public function test_finance_board_names_the_clinic_before_its_first_request(): void
    {
        $finance = $this->finance();
        self::assertNotSame('', $finance);

        // The page config carries the actor's active memberships, from the same
        // service the pricing module reads.
        self::assertStringContainsString(
            'App::membership_service()->active_memberships_for_user( (int) get_current_user_id() )',
            $finance,
            'the finance page config reads the active memberships'
        );
        self::assertStringContainsString("'clinics'   => \$cpms_finance_board_clinics,", $finance);

        // A Clinic picker exists for an actor with two memberships.
        self::assertStringContainsString('data-role="finance-clinic"', $finance, 'the board renders a Clinic picker');
        self::assertStringContainsString('data-role="finance-clinic-field"', $finance, 'the Clinic picker has a labelled field');
        self::assertStringContainsString("aria-label=\"انتخاب مطب\"", $finance);

        // The header path is unchanged: the id travels as the trusted selector.
        self::assertStringContainsString("value['X-CPMS-Clinic-Id'] = String(state.clinicId);", $finance);

        // Order inside the inline script: the Clinic is chosen before the context
        // read that needs it, so the first request already carries the header.
        self::assertStringContainsString(
            // 067 — refreshUnitLabels() sits between the Clinic selection and the
            // first context read; the contract (Clinic chosen before the context
            // read that needs it) is unchanged.
            "    renderClinics();\n    refreshUnitLabels();\n    loadContext();",
            $finance,
            'the script selects the Clinic before it reads the context'
        );
        self::assertStringContainsString(
            "function loadContext() {\n        return request('/staff/portal/finance/context')",
            $finance,
            'the context read sits in loadContext, which runs after the selection'
        );

        // A Clinic change re-reads the context instead of keeping stale rows.
        self::assertStringContainsString('resetForClinicChange();', $finance);
        self::assertStringContainsString("clinicSelect.addEventListener('change'", $finance);
    }

    public function test_pricing_context_omits_the_zero_target(): void
    {
        $pricing = $this->pricing();
        self::assertNotSame('', $pricing);

        self::assertStringContainsString(
            "if (!Number(locationId)) return path;",
            $pricing,
            'the clinic-wide target skips the location_id query part'
        );
        self::assertStringContainsString(
            "+ 'location_id=' + encodeURIComponent(String(locationId))",
            $pricing,
            'a positive target keeps its location_id'
        );

        // The write contract is untouched: 0 still travels as clinic-wide.
        self::assertStringContainsString('location_id: locationId', $pricing);
        self::assertStringContainsString('<option value="0">همهٔ موقعیت‌ها (سراسری مطب)</option>', $pricing);
    }

    public function test_node_vm_clinic_and_context_spec(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        self::assertNotSame('', $node, 'node is required');
        $spec = dirname(__DIR__, 2) . '/js/staff-finance-clinic-first-request.spec.js';
        self::assertFileExists($spec);
        $output = [];
        $exit   = 0;
        exec(escapeshellarg($node) . ' ' . escapeshellarg($spec) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }
}
