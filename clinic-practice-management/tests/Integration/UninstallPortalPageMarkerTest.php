<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteTargets;
use ClinicCore\Frontend\DoctorPortalShell;
use ClinicCore\Frontend\ManagementPortalShell;
use ClinicCore\Frontend\PatientPortalShell;
use ClinicCore\Frontend\StaffPortalShell;
use WP_UnitTestCase;

/**
 * F3 — نشانِ ساختِ صفحهٔ پورتال.
 *
 * شاخهٔ ساختِ هر پوسته (wp_insert_post با meta_input) نشان
 * cpms_created_page='1' را می‌نویسد؛ شاخهٔ سرکن‌گرفتن (page موجود با همان
 * اسلاگ، بدون تغییر) نشان را نمی‌نویسد تا حذفِ حالتِ کامل هرگز صفحهٔ
 * سرکن‌گرفته را نبرد.
 */
final class UninstallPortalPageMarkerTest extends WP_UnitTestCase
{
    /** @var list<string> */
    private array $savedOptions = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ($this->shells() as $shell) {
            $this->savedOptions[] = $shell::PAGE_OPTION;
            delete_option($shell::PAGE_OPTION);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedOptions as $option) {
            delete_option($option);
        }

        parent::tearDown();
    }

    public function testCreationBranchSetsTheCreatedPageMarkerOnEveryShell(): void
    {
        foreach ($this->shells() as $shell) {
            $slug   = $shell::PAGE_SLUG;
            $option = $shell::PAGE_OPTION;

            self::assertNull(get_page_by_path($slug), 'shell ' . $shell . ': no page may pre-exist for slug ' . $slug);
            self::assertSame(0, (int) get_option($option, 0), 'shell ' . $shell . ': no page option may pre-exist');

            $pageId = $shell::ensure_portal_page();

            self::assertGreaterThan(0, $pageId, 'shell ' . $shell . ': created page id actual: ' . var_export($pageId, true));
            self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'shell ' . $shell . ': created page fixture must exist');
            self::assertSame(
                '1',
                get_post_meta($pageId, DeleteTargets::PAGE_CREATED_META, true),
                'shell ' . $shell . ': creation marker actual: ' . var_export(get_post_meta($pageId, DeleteTargets::PAGE_CREATED_META, true), true)
            );
        }
    }

    public function testAdoptionBranchDoesNotSetTheCreatedPageMarker(): void
    {
        foreach ($this->shells() as $shell) {
            $slug   = $shell::PAGE_SLUG;
            $option = $shell::PAGE_OPTION;

            $existingId = self::factory()->post->create([
                'post_type'   => 'page',
                'post_status' => 'publish',
                'post_title'  => 'Legacy portal ' . $slug,
                'post_name'   => $slug,
            ]);

            self::assertInstanceOf(\WP_Post::class, get_post($existingId), 'shell ' . $shell . ': fixture must exist for ' . $existingId);
            self::assertSame(
                '',
                get_post_meta($existingId, DeleteTargets::PAGE_CREATED_META, true),
                'shell ' . $shell . ': fixture must start unmarked'
            );

            $pageId = $shell::ensure_portal_page();

            self::assertSame($existingId, $pageId, 'shell ' . $shell . ': adoption must return the existing page, actual: ' . var_export($pageId, true));
            self::assertSame($existingId, (int) get_option($option, 0), 'shell ' . $shell . ': the adopted page must be recorded, actual: ' . var_export(get_option($option, 0), true));
            self::assertSame(
                '',
                get_post_meta($existingId, DeleteTargets::PAGE_CREATED_META, true),
                'shell ' . $shell . ': adoption must not mark the page, actual: ' . var_export(get_post_meta($existingId, DeleteTargets::PAGE_CREATED_META, true), true)
            );
        }
    }

    /**
     * @return list<class-string>
     */
    private function shells(): array
    {
        return [
            PatientPortalShell::class,
            StaffPortalShell::class,
            ManagementPortalShell::class,
            DoctorPortalShell::class,
        ];
    }
}
