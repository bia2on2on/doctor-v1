<?php

declare(strict_types=1);

namespace ClinicCore\Application\Handwriting;

use ClinicCore\Application\Authorization\AuthorizationException;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Machine\VisitMachine;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\HandwritingRepository;
use ClinicCore\Infrastructure\Repository\VisitRepository;
use ClinicCore\Infrastructure\Security\Idempotency;
use ClinicCore\Settings\SettingsFactory;
use Throwable;

/**
 * سرویس دست‌خط پزشک (F7 — FR-9.1..9.3 / ADR-0009 / ADR-0014).
 *
 * Phase 3 Slice 6A: افزون بر cap سراسری و requireOwnVisit، همهٔ عملیات‌ها
 * Clinic-scoped می‌شوند:
 *   - trusted clinic از ScopeContext::tryGet گرفته می‌شود (fail-closed)؛
 *   - object clinic (clinic_id روی document/visit) باید با trusted clinic
 *     یکسان باشد (404 parity پیش از افشای strokes)؛
 *   - AuthorizationService::authorize() عضویت فعال و deny صریح را enforce
 *     می‌کند (سuspended/non-member/explicit-deny ⇒ بسته).
 */
final class HandwritingService
{
    /** سقف Payload خام stroke_data (بازشده) — ~4MB (SRS NFR). */
    private const MAX_STROKE_BYTES = 4_194_304;
    private const MAX_STROKES = 5000;
    private const MAX_POINTS_PER_STROKE = 4096;
    private const TOOLS = ['pen', 'highlighter'];

    private const TEMPLATES = ['blank', 'lined', 'graph', 'form', 'prescription'];

    private const SAVE_SOURCES = ['autosave', 'manual', 'sync_recovery'];

    public const GC_PAGE_BATCH_SIZE = 50;

    public function __construct(
        private readonly CpmsDb $db,
        private readonly HandwritingRepository $handwriting,
        private readonly VisitRepository $visits,
        private readonly SettingsFactory $settingsFactory,
        private readonly AuditLogger $audit,
        private readonly Idempotency $idem,
        private readonly ?\ClinicCore\Domain\Licensing\LicenseGate $license_gate = null
    ) {
    }

    /**
     * Enforce license eligibility and active Visit state for handwriting writes.
     *
     * @param array<string, mixed>|null $visit Persisted cpms_visits row.
     */
    private function assert_licensed_new_use( ?array $visit = null ): void {
        $gate    = $this->license_gate ?? \ClinicCore\Bootstrap\App::licenseGate();
        $context = null !== $visit ? $this->visit_license_context( $visit ) : [];
        if ( ! $gate->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_HANDWRITING_NEW, $context )->allowed ) {
            throw HandwritingException::of( 'CLINIC_LICENSE_BLOCKED', 'استفاده جدید از دست‌خط نیازمند تمدید مجوز است', 503 );
        }
        $this->assert_handwriting_feature_licensed();
        if ( null !== $visit && ! $this->is_visit_opened( $visit ) ) {
            throw HandwritingException::of( 'CLINIC_INVALID_TRANSITION', 'ویزیت فعال نیست و امکان ثبت دست‌خط ندارد', 409 );
        }
    }

    /**
     * Refuse new handwriting use when the stored signed document switches the
     * `handwriting` entitlement off.
     *
     * Scope (HANDWRITING-ENFORCE-1): only a document that is present and whose
     * `entitlements.features.handwriting` is not the JSON boolean `true`
     * refuses. A site with no stored document keeps the behaviour it had
     * before this rule: the activation-window states of the gate decide, and
     * no feature refusal is added there. Reads, list, print and export do not
     * pass through this method, so stored handwriting stays available.
     */
    private function assert_handwriting_feature_licensed(): void {
        $licenses = null;
        try {
            $licenses = \ClinicCore\Bootstrap\App::licenseService();
        } catch ( Throwable ) {
            $licenses = null;
        }
        if ( null === $licenses ) {
            return; // بدونِ سرویسِ مجوز، رفتارِ پیشینِ همین متد دست‌نخورده می‌ماند.
        }
        if ( ! $licenses->has_signed_document() ) {
            return;
        }
        if ( $licenses->entitlements()->feature_is_enabled( 'handwriting' ) ) {
            return;
        }

        throw HandwritingException::of(
            'HANDWRITING_FEATURE_NOT_LICENSED',
            'قابلیت دست‌خط در مجوز فعلی فعال نیست.',
            403
        );
    }

    /**
     * Whether a persisted Visit row is currently open and non-terminal.
     *
     * @param array<string, mixed> $visit Persisted cpms_visits row.
     */
    private function is_visit_opened( array $visit ): bool {
        $status = (string) ( $visit['status'] ?? '' );
        $active = 1 === (int) ( $visit['active'] ?? 0 );

        return $active && in_array( $status, VisitMachine::ACTIVE_STATUSES, true );
    }

    /**
     * Build server-derived Visit provenance context for the license gate.
     *
     * @param array<string, mixed> $visit Persisted cpms_visits row.
     * @return array{visit_id: int, clinic_id: int, visit_opened: bool, visit_created_at: int|null}
     */
    private function visit_license_context( array $visit ): array {
        $created_ts = $this->parse_utc_timestamp( (string) ( $visit['created_at'] ?? '' ) );

        return [
            'visit_id'         => (int) ( $visit['id'] ?? 0 ),
            'clinic_id'        => (int) ( $visit['clinic_id'] ?? 0 ),
            'visit_opened'     => $this->is_visit_opened( $visit ),
            'visit_created_at' => $created_ts,
        ];
    }

    /**
     * Parse a UTC SQL datetime string into a Unix timestamp.
     */
    private function parse_utc_timestamp( string $utc_sql ): ?int {
        if ( '' === $utc_sql ) {
            return null;
        }
        $clean = preg_replace( '/\.\d+$/', '', $utc_sql ) ?? $utc_sql;
        try {
            return ( new \DateTimeImmutable( $clean, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
        } catch ( Throwable ) {
            return null;
        }
    }

    /**
     * Lock and revalidate the persisted Visit inside a write transaction.
     *
     * @return array<string, mixed>
     */
    private function lock_and_revalidate_visit( int $actor_user_id, int $trusted_clinic_id, int $visit_id, string $scope ): array {
        $locked_visit = $this->visits->findForUpdate( $visit_id );
        if ( null === $locked_visit ) {
            throw HandwritingException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
        }
        if ( (int) $locked_visit['clinic_id'] !== $trusted_clinic_id ) {
            $missing_message = match ( $scope ) {
                'add_page' => 'سند دست‌خط یافت نشد',
                'save_page' => 'صفحه دست‌خط یافت نشد',
                default => 'ویزیت یافت نشد',
            };
            throw HandwritingException::of( 'CLINIC_NOT_FOUND', $missing_message, 404 );
        }
        $clinician_id = $this->db->fetchValue(
            'SELECT id FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1',
            [ $actor_user_id ]
        );
        if ( null === $clinician_id || (int) $clinician_id !== (int) $locked_visit['clinician_id'] ) {
            $user = get_userdata( $actor_user_id );
            $this->audit->log(
                'FORBIDDEN_ACCESS_ATTEMPT',
                [
                    'wp_user_id' => $actor_user_id,
                    'role'       => ( $user->roles[0] ?? 'unknown' ),
                ],
                'handwriting',
                $visit_id,
                (int) $locked_visit['patient_id'],
                null,
                null,
                [
                    'reason' => 'not_own_visit',
                    'scope'  => $scope,
                ],
                (int) $locked_visit['clinic_id']
            );

            throw HandwritingException::of( 'CLINIC_NOT_FOUND', 'این ویزیت به حساب شما متصل نیست', 404 );
        }
        $this->assert_licensed_new_use( $locked_visit );

        return $locked_visit;
    }

    // ================= F1 — ایجاد سند =================

    /**
     * @param list<array<string, mixed>> $pages
     * @return array<string, mixed>
     */
    public function createDocument(int $actorUserId, int $visitId, ?string $title, array $pages): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::NOTE_CREATE);
        $trustedClinicId = $this->requireTrustedClinicId();

        // حداقل داده‌های لازم برای تأیید مالکیت ویزیت، پیش از تراکنش.
        $visit = $this->visits->find($visitId);
        if ($visit === null) {
            throw HandwritingException::of('CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404);
        }
        $this->authorizeClinicScoped($actorUserId, $trustedClinicId, RolesAndCapabilities::NOTE_CREATE, (int) $visit['clinic_id'], 'create_document');

        $visit = $this->requireOwnVisit($actorUserId, $visitId, 'create_document');
        $this->assert_licensed_new_use( $visit );

        if ($pages === []) {
            $pages = [['width' => 1240, 'height' => 1754]];
        }

        // Bound to a variable first so the multi-line closure keeps the
        // PEAR.Functions.FunctionCallSignature contract (open parenthesis last
        // on its line) and the legacy camelCase imports stay explicitly scoped.
        $create_document = function () use ( $actorUserId, $trustedClinicId, $visitId, $title, $pages ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy parameter naming preserved inside the transactional boundary.
            $locked_visit = $this->lock_and_revalidate_visit(
                (int) $actorUserId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                (int) $trustedClinicId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                (int) $visitId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                'create_document'
            );
            $document_id  = $this->handwriting->insertDocument(
                (int) $trustedClinicId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                [
                    'visit_id'     => $visitId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                    'patient_id'   => (int) $locked_visit['patient_id'],
                    'clinician_id' => (int) $locked_visit['clinician_id'],
                    'title'        => $title !== null ? mb_substr( trim( $title ), 0, 190 ) : null,
                    'page_count'   => 0,
                ]
            );
            $documentId   = $document_id; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy variable naming preserved.

            $created = [];
            foreach (array_values($pages) as $i => $p) {
                $created[] = $this->handwriting->findPage(
                    $this->handwriting->insertPage($this->pageRow((array) $p, $documentId, $i))
                );
            }
            $this->handwriting->updateDocument($documentId, ['page_count' => count($created)]);

            $doc = $this->handwriting->findDocument($documentId);
            $doc['pages'] = $created;

            // D6 audit atomicity: document, pages, page_count and the mandatory
            // audit commit/roll back together inside this boundary.
            $actor_user_id = (int) $actorUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $visit_id      = (int) $visitId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $document_id   = (int) $documentId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

            $this->audit->log(
                'HW_DOC_CREATE',
                $this->actor( $actor_user_id ),
                'handwriting_document',
                (int) $doc['id'],
                (int) $doc['patient_id'],
                null,
                [ 'visit_id' => $visit_id, 'page_count' => count( $pages ), 'title' => $doc['title'] ],
                [],
                (int) $doc['clinic_id']
            );

            return $doc;
        };
        $doc             = $this->db->transactional( $create_document );

        // D6: HW_DOC_CREATE now commits inside the document transaction above.

        return $doc;
    }

    // ================= F1b — لیست اسناد ویزیت =================

    /**
     * @return array<string, mixed>
     */
    public function listDocuments(int $actorUserId, int $visitId): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::MEDICAL_READ);
        $trustedClinicId = $this->requireTrustedClinicId();

        $visit = $this->visits->find($visitId);
        if ($visit === null) {
            throw HandwritingException::of('CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404);
        }
        $this->authorizeClinicScoped($actorUserId, $trustedClinicId, RolesAndCapabilities::MEDICAL_READ, (int) $visit['clinic_id'], 'list_documents');

        $visit = $this->requireOwnVisit($actorUserId, $visitId, 'list_documents');

        $doc = $this->handwriting->latestDocumentForVisit($visitId);
        if ($doc === null) {
            return ['visit_id' => $visitId, 'document' => null];
        }

        return ['visit_id' => $visitId, 'document' => $this->documentWithPages((int) $doc['id'])];
    }

    // ================= F1c — افزودن صفحه =================

    /**
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    public function addPage(int $actorUserId, int $documentId, array $page): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::NOTE_CREATE);
        $trustedClinicId = $this->requireTrustedClinicId();

        $doc = $this->requireDocument($documentId);
        // برای clinic_id سند، visit باید حتماً از مخزن خوانده شود (زنجیرهٔ بادوام).
        $visit = $this->visits->find((int) $doc['visit_id']);
        if ($visit === null) {
            throw HandwritingException::of('CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404);
        }
        $this->authorizeClinicScoped($actorUserId, $trustedClinicId, RolesAndCapabilities::NOTE_CREATE, (int) $doc['clinic_id'], 'add_page');
        $visit = $this->requireOwnVisit( $actorUserId, (int) $doc['visit_id'], 'add_page' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
        $this->assert_licensed_new_use( $visit );

        // Bound to a variable first so the multi-line closure keeps the
        // PEAR.Functions.FunctionCallSignature contract (open parenthesis last
        // on its line) and the legacy camelCase imports stay explicitly scoped.
        $add_page = function () use ( $actorUserId, $trustedClinicId, $documentId, $page, $doc ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy parameter naming preserved inside the transactional boundary.
            $this->lock_and_revalidate_visit(
                (int) $actorUserId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                (int) $trustedClinicId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                (int) $doc['visit_id'],
                'add_page'
            );
            $existing = $this->handwriting->pagesForDocument( $documentId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $index    = count( $existing );
            $rowId    = $this->handwriting->insertPage( $this->pageRow( $page, $documentId, $index ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $this->handwriting->updateDocument( $documentId, [ 'page_count' => $index + 1 ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

            $row = $this->handwriting->findPage( $rowId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

            // D6 audit atomicity: page insert, document counter and mandatory
            // audit commit/roll back together.
            $actor_user_id = (int) $actorUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $document_id   = (int) $documentId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

            $this->audit->log(
                'HW_PAGE_ADD',
                $this->actor( $actor_user_id ),
                'handwriting_page',
                (int) $row['id'],
                (int) $doc['patient_id'],
                null,
                [ 'document_id' => $document_id, 'page_index' => $index ],
                [],
                (int) $doc['clinic_id']
            );

            return $row;
        };
        $row      = $this->db->transactional( $add_page );

        // D6: HW_PAGE_ADD now commits inside the page transaction above.

        return $row;
    }

    // ================= F3 — خواندن صفحه =================

    /**
     * @return array<string, mixed>
     */
    public function getPage(int $actorUserId, int $pageId): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::MEDICAL_READ);
        $trustedClinicId = $this->requireTrustedClinicId();

        $page = $this->requirePage($pageId);
        $doc = $this->requireDocument((int) $page['document_id']);
        // مجوز اسکوپ‌شده پیش از بازگرداندن stroke_data.
        $this->authorizeClinicScoped($actorUserId, $trustedClinicId, RolesAndCapabilities::MEDICAL_READ, (int) $doc['clinic_id'], 'get_page');
        $this->requireOwnVisit($actorUserId, (int) $doc['visit_id'], 'get_page');

        return [
            'id' => (int) $page['id'],
            'document_id' => (int) $page['document_id'],
            'page_index' => (int) $page['page_index'],
            'width' => (int) $page['width'],
            'height' => (int) $page['height'],
            'background_template' => (string) $page['background_template'],
            'background_attachment_id' => $page['background_attachment_id'] !== null ? (int) $page['background_attachment_id'] : null,
            'client_revision' => (int) $page['client_revision'],
            'version' => (int) $page['version'],
            'stroke_count' => (int) $page['stroke_count'],
            'last_saved_at' => $page['last_saved_at'],
            'strokes' => $this->decodeStored((string) $page['stroke_data']),
        ];
    }

    // ================= F2 — ذخیره صفحه (پروتکل Revision) =================

    /**
     * @param array<string, mixed> $body
     * @return array{response: array<string, mixed>, status: int}
     */
    public function savePage(int $actorUserId, int $pageId, array $body, ?string $idemKey): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::NOTE_CREATE);
        $trustedClinicId = $this->requireTrustedClinicId();

        $page = $this->requirePage($pageId);
        $doc = $this->requireDocument((int) $page['document_id']);
        $this->authorizeClinicScoped($actorUserId, $trustedClinicId, RolesAndCapabilities::NOTE_CREATE, (int) $doc['clinic_id'], 'save_page');
        $visit = $this->requireOwnVisit($actorUserId, (int) $doc['visit_id'], 'save_page');
        $this->assert_licensed_new_use( $visit );

        if ($idemKey !== null) {
            $check = $this->idem->check($idemKey, 'handwriting/page', $actorUserId, $pageId, $trustedClinicId);
            if ($check['is_replay']) {
                if ($check['response'] !== null) {
                    return ['response' => $check['response'], 'status' => (int) $check['response_code']];
                }

                throw HandwritingException::of(
                    'CLINIC_DUPLICATE_IN_FLIGHT',
                    'ذخیره دیگری در حال پردازش است',
                    409
                );
            }
        }

        try {
            $result = $this->applySave($actorUserId, $page, $doc, $body);
        } catch (Throwable $e) {
            if ($idemKey !== null) {
                $this->idem->release($idemKey, 'handwriting/page', $actorUserId, $pageId, $trustedClinicId);
            }
            throw $e;
        }

        if ($idemKey !== null) {
            $this->idem->complete($idemKey, 'handwriting/page', $actorUserId, $pageId, $result['status'], $result['response'], $trustedClinicId);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $body
     * @return array{response: array<string, mixed>, status: int}
     */
    private function applySave(int $actorUserId, array $page, array $doc, array $body): array
    {
        $clientRevision = (int) ($body['client_revision'] ?? -1);
        $serverRevision = (int) $page['client_revision'];
        $pageId = (int) $page['id'];

        $width = (int) ($body['width'] ?? (int) $page['width']);
        $height = (int) ($body['height'] ?? (int) $page['height']);
        if ($width < 100 || $width > 8192 || $height < 100 || $height > 8192) {
            throw HandwritingException::of('CLINIC_VALIDATION', 'ابعاد صفحه نامعتبر است (100..8192)', 422, ['field' => 'width/height']);
        }

        $source = (string) ($body['saved_by'] ?? 'autosave');
        if (!in_array($source, self::SAVE_SOURCES, true)) {
            throw HandwritingException::of('CLINIC_VALIDATION', 'saved_by نامعتبر است', 422, ['field' => 'saved_by']);
        }

        $update = [
            'stroke_data' => '',
            'stroke_count' => 0,
            'width' => $width,
            'height' => $height,
        ];
        if (isset($body['background_template'])) {
            $template = (string) $body['background_template'];
            if (!in_array($template, self::TEMPLATES, true)) {
                throw HandwritingException::of('CLINIC_VALIDATION', 'قالب پس‌زمینه نامعتبر است', 422, ['field' => 'background_template']);
            }
            $update['background_template'] = $template;
        }
        if (array_key_exists('background_attachment_id', $body)) {
            $attachmentId = $body['background_attachment_id'] === null ? null : (int) $body['background_attachment_id'];
            if ($attachmentId !== null) {
                $exists = $this->db->fetchValue(
                    'SELECT id FROM ' . $this->db->table('cpms_medical_attachments') . ' WHERE id = %d LIMIT 1',
                    [$attachmentId]
                );
                if ($exists === null) {
                    throw HandwritingException::of('CLINIC_VALIDATION', 'پیوست پس‌زمینه یافت نشد', 422, ['field' => 'background_attachment_id']);
                }
            }
            $update['background_attachment_id'] = $attachmentId;
        }

        $strokes = $this->validateStrokeData(isset($body['strokes']) ? (string) $body['strokes'] : (isset($body['stroke_data']) ? (string) $body['stroke_data'] : ''));

        if ($clientRevision !== $serverRevision + 1) {
            $this->audit->log(
                'HW_PAGE_SAVE',
                $this->actor($actorUserId),
                'handwriting_page',
                $pageId,
                (int) $doc['patient_id'],
                ['client_revision' => $serverRevision, 'version' => (int) $page['version']],
                null,
                [
                    'conflict' => true,
                    'client_revision' => $clientRevision,
                    'server_revision' => $serverRevision,
                    'reason' => 'revision_mismatch',
                ],
                (int) $doc['clinic_id']
            );

            throw HandwritingException::of(
                'CLINIC_CONFLICT',
                'این صفحه روی سرور تغییر کرده است — نسخه سرور را باز کنید یا نسخه خود را بازنویسی کنید',
                409,
                [
                    'server' => [
                        'client_revision' => $serverRevision,
                        'version' => (int) $page['version'],
                        'last_saved_at' => $page['last_saved_at'],
                        'strokes' => $this->decodeStored((string) $page['stroke_data']),
                    ],
                ]
            );
        }

        $encoded = $this->encodeStored($strokes);

        $trusted_clinic_id = $this->requireTrustedClinicId();

        // Bound to a variable first so the legacy multi-line closure keeps its
        // original body bytes (PEAR.Functions.FunctionCallSignature requires the
        // open parenthesis to be the last content on a multi-line call line).
        $save_page = function () use ( $pageId, $encoded, $strokes, $update, $source, $clientRevision, $actorUserId, $doc, $body, $trusted_clinic_id ): int { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy closure imports retained for pre-existing body.
            $this->lock_and_revalidate_visit(
                (int) $actorUserId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                $trusted_clinic_id,
                (int) $doc['visit_id'],
                'save_page'
            );
            $locked_page = $this->handwriting->find_page_for_update( (int) $pageId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            if ( null === $locked_page ) {
                throw HandwritingException::of( 'CLINIC_NOT_FOUND', 'صفحه دست‌خط یافت نشد', 404 );
            }
            $locked_revision = (int) $locked_page['client_revision'];
            $locked_version  = (int) $locked_page['version'];
            if ( (int) $clientRevision !== $locked_revision + 1 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                throw HandwritingException::of(
                    'CLINIC_CONFLICT',
                    'این صفحه روی سرور تغییر کرده است — نسخه سرور را باز کنید یا نسخه خود را بازنویسی کنید',
                    409,
                    [
                        'server' => [
                            'client_revision' => $locked_revision,
                            'version'         => $locked_version,
                            'last_saved_at'   => $locked_page['last_saved_at'],
                            'strokes'         => $this->decodeStored( (string) $locked_page['stroke_data'] ),
                        ],
                    ]
                );
            }

            $new_version               = $locked_version + 1;
            $update['stroke_data']     = $encoded;
            $update['stroke_count']    = count( $strokes );
            $update['client_revision'] = (int) $clientRevision; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $update['version']         = $new_version;
            $update['last_saved_at']   = $this->db->nowUtcSql();
            $this->handwriting->update_page_or_fail( (int) $pageId, $update ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

            $this->handwriting->insert_version_or_fail(
                [
                    'page_id'     => (int) $pageId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                    'version'     => $new_version,
                    'stroke_data' => $encoded,
                    'saved_by'    => $source,
                    'created_at'  => $this->db->nowUtcSql(),
                ]
            );

            // D6 audit atomicity: page update, append-only version and the
            // mandatory audit commit/roll back together. (The conflict-path
            // HW_PAGE_SAVE above stays outside: it writes nothing and throws.)
            $actor_user_id = (int) $actorUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $page_id       = (int) $pageId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $client_rev    = (int) $clientRevision; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

            $this->audit->log(
                'HW_PAGE_SAVE',
                $this->actor( $actor_user_id ),
                'handwriting_page',
                $page_id,
                (int) $doc['patient_id'],
                [ 'client_revision' => $locked_revision, 'version' => $locked_version ],
                [ 'client_revision' => $client_rev, 'version' => $new_version ],
                [
                    'saved_by'        => $source,
                    'stroke_count'    => count( $strokes ),
                    'conflict_reason' => isset( $body['conflict_reason'] ) ? mb_substr( (string) $body['conflict_reason'], 0, 190 ) : null,
                ],
                (int) $doc['clinic_id']
            );

            return $new_version;
        };

        try {
            $committed_version = $this->db->transactional( $save_page );
        } catch ( HandwritingException $conflict_exception ) {
            if ( 'CLINIC_CONFLICT' === $conflict_exception->errorCode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Established HandwritingException property.
                $server          = is_array( $conflict_exception->data['server'] ?? null ) ? $conflict_exception->data['server'] : [];
                $locked_revision = (int) ( $server['client_revision'] ?? $serverRevision ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                $locked_version  = (int) ( $server['version'] ?? (int) $page['version'] );
                $this->audit->log(
                    'HW_PAGE_SAVE',
                    $this->actor( (int) $actorUserId ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                    'handwriting_page',
                    $pageId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                    (int) $doc['patient_id'],
                    [ 'client_revision' => $locked_revision, 'version' => $locked_version ],
                    null,
                    [
                        'conflict'        => true,
                        'client_revision' => $clientRevision, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                        'server_revision' => $locked_revision,
                        'reason'          => 'revision_mismatch',
                    ],
                    (int) $doc['clinic_id']
                );
            }

            throw $conflict_exception;
        }

        // D6: success-path HW_PAGE_SAVE now commits inside the save transaction
        // above; the conflict-path audit stays outside (it writes nothing).

        return [
            'response' => [
                'page_id'         => $pageId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                'client_revision' => $clientRevision, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                'version'         => $committed_version,
                'stroke_count'    => count( $strokes ),
                'saved_by'        => $source,
                'last_saved_at'   => $this->db->nowUtcSql(),
            ],
            'status'   => 200,
        ];
    }

    // ================= GC =================

    public function purgeVersions(?int $pageBatch = null): int
    {
        $limit = max(1, $pageBatch ?? self::GC_PAGE_BATCH_SIZE);
        $deleted = 0;
        $processed = 0;

        foreach ($this->handwriting->allClinicIds() as $clinicId) {
            if ($processed >= $limit) {
                break;
            }

            try {
                $settings = $this->settingsFactory->forClinic($clinicId);
                $keep = max(1, (int) $settings->get('hw.version_keep', 10));
                $maxAgeDays = max(1, (int) $settings->get('hw.version_max_age_days', 30));
            } catch (Throwable) {
                continue;
            }

            $cutoff = gmdate('Y-m-d H:i:s', time() - $maxAgeDays * 86400) . '.000';
            $pages = $this->handwriting->gcCandidatePages($clinicId, $cutoff, $keep, $limit - $processed);
            foreach ($pages as $pageId) {
                $deleted += $this->handwriting->purgePageVersions($pageId, $keep, $cutoff);
                $processed++;
                if ($processed >= $limit) {
                    break;
                }
            }
        }

        return $deleted;
    }

    // ================= Helpers — داده =================

    /**
     * @param array<string, mixed> $page
     */
    private function pageRow(array $page, int $documentId, int $index): array
    {
        $template = (string) ($page['background_template'] ?? 'lined');
        if (!in_array($template, self::TEMPLATES, true)) {
            throw HandwritingException::of('CLINIC_VALIDATION', 'قالب پس‌زمینه نامعتبر است', 422, ['field' => 'background_template']);
        }
        $width = (int) ($page['width'] ?? 1240);
        $height = (int) ($page['height'] ?? 1754);
        if ($width < 100 || $width > 8192 || $height < 100 || $height > 8192) {
            throw HandwritingException::of('CLINIC_VALIDATION', 'ابعاد صفحه نامعتبر است (100..8192)', 422, ['field' => 'width/height']);
        }

        return [
            'document_id' => $documentId,
            'page_index' => $index,
            'width' => $width,
            'height' => $height,
            'stroke_data' => '',
            'stroke_count' => 0,
            'background_template' => $template,
            'background_attachment_id' => isset($page['background_attachment_id']) && $page['background_attachment_id'] !== null
                ? (int) $page['background_attachment_id']
                : null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function validateStrokeData(string $b64): array
    {
        if ($b64 === '') {
            return [];
        }

        $raw = base64_decode($b64, true);
        if ($raw === false || $raw === '') {
            throw HandwritingException::of('CLINIC_VALIDATION', 'stroke_data باید base64 معتبر باشد', 422, ['field' => 'stroke_data']);
        }
        if (strlen($raw) > self::MAX_STROKE_BYTES) {
            throw HandwritingException::of('CLINIC_PAYLOAD_TOO_LARGE', 'حجم stroke_data بیش از حد مجاز است (~4MB)', 413, ['field' => 'stroke_data']);
        }

        $json = str_starts_with($raw, "\x1f\x8b") ? @gzdecode($raw) : $raw;
        if ($json === false || $json === '') {
            throw HandwritingException::of('CLINIC_VALIDATION', 'gzip/stroke_data قابل خواندن نیست', 422, ['field' => 'stroke_data']);
        }

        $strokes = json_decode($json, true);
        if (!is_array($strokes)) {
            throw HandwritingException::of('CLINIC_VALIDATION', 'stroke_data باید آرایه JSON باشد', 422, ['field' => 'stroke_data']);
        }
        if (count($strokes) > self::MAX_STROKES) {
            throw HandwritingException::of('CLINIC_VALIDATION', 'تعداد Strokeها بیش از حد مجاز است', 422, ['field' => 'stroke_data']);
        }

        $normalized = [];
        foreach (array_values($strokes) as $stroke) {
            if (!is_array($stroke) || !isset($stroke['points']) || !is_array($stroke['points']) || $stroke['points'] === []) {
                throw HandwritingException::of('CLINIC_VALIDATION', 'ساختار Stroke نامعتبر است (points الزامی)', 422, ['field' => 'stroke_data']);
            }
            if (count($stroke['points']) > self::MAX_POINTS_PER_STROKE) {
                throw HandwritingException::of('CLINIC_VALIDATION', 'تعداد نقاط یک Stroke بیش از حد مجاز است', 422, ['field' => 'stroke_data']);
            }
            foreach ($stroke['points'] as $point) {
                if (!is_array($point) || count($point) < 2 || count($point) > 4
                    || !is_numeric($point[0]) || !is_numeric($point[1])) {
                    throw HandwritingException::of('CLINIC_VALIDATION', 'نقطه باید [x, y(, pressure, ts)] باشد', 422, ['field' => 'stroke_data']);
                }
            }
            $normalized[] = [
                'id' => isset($stroke['id']) ? (string) $stroke['id'] : '',
                'tool' => in_array($stroke['tool'] ?? 'pen', self::TOOLS, true) ? (string) ($stroke['tool'] ?? 'pen') : 'pen',
                'color' => isset($stroke['color']) ? (string) $stroke['color'] : '#1a1a2e',
                'size' => isset($stroke['size']) && is_numeric($stroke['size']) ? (float) $stroke['size'] : 3.0,
                'points' => array_map(
                    static fn ($p): array => [
                        (float) $p[0],
                        (float) $p[1],
                        isset($p[2]) && is_numeric($p[2]) ? (float) $p[2] : 0.5,
                        isset($p[3]) && is_numeric($p[3]) ? (int) $p[3] : 0,
                    ],
                    $stroke['points']
                ),
            ];
        }

        return $normalized;
    }

    /**
     * @param list<array<string, mixed>> $strokes
     */
    private function encodeStored(array $strokes): string
    {
        $json = json_encode($strokes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';

        return base64_encode(gzencode($json, 6) ?: $json);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decodeStored(string $b64): array
    {
        if ($b64 === '') {
            return [];
        }
        $raw = base64_decode($b64, true);
        if ($raw === false) {
            return [];
        }
        $json = str_starts_with($raw, "\x1f\x8b") ? @gzdecode($raw) : $raw;
        $decoded = $json === false ? null : json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    // ================= Helpers — مجوز =================

    /**
     * @return array<string, mixed>
     */
    private function documentWithPages(int $documentId): array
    {
        $doc = $this->requireDocument($documentId);

        return [
            'id' => (int) $doc['id'],
            'visit_id' => (int) $doc['visit_id'],
            'patient_id' => (int) $doc['patient_id'],
            'title' => $doc['title'],
            'page_count' => (int) $doc['page_count'],
            'updated_at' => $doc['updated_at'],
            'pages' => array_map(static fn (array $p): array => [
                'id' => (int) $p['id'],
                'page_index' => (int) $p['page_index'],
                'width' => (int) $p['width'],
                'height' => (int) $p['height'],
                'background_template' => (string) $p['background_template'],
                'client_revision' => (int) $p['client_revision'],
                'version' => (int) $p['version'],
                'stroke_count' => (int) $p['stroke_count'],
            ], $this->handwriting->pagesForDocument($documentId)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function requireDocument(int $id): array
    {
        $doc = $this->handwriting->findDocument($id);
        if ($doc === null) {
            throw HandwritingException::of('CLINIC_NOT_FOUND', 'سند دست‌خط یافت نشد', 404);
        }

        return $doc;
    }

    /**
     * @return array<string, mixed>
     */
    private function requirePage(int $id): array
    {
        $page = $this->handwriting->findPage($id);
        if ($page === null) {
            throw HandwritingException::of('CLINIC_NOT_FOUND', 'صفحه دست‌خط یافت نشد', 404);
        }

        return $page;
    }

    /**
     * Scoped-first capability gate (WordPress-independent business access).
     *
     * The trusted Clinic of this request decides first: an ACTIVE membership is
     * final (explicit DENY outranks a WordPress-global capability and a global
     * `has_cap()` can never bypass it). Only an actor with NO membership in this
     * Clinic keeps the legacy WordPress-capability path. A request without a
     * trusted Clinic keeps the original global contract unchanged.
     */
    // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter,Generic.Formatting.MultipleStatementAlignment.NotSameWarning,PEAR.Functions.FunctionCallSignature.Indent -- legacy host API; security, SQL, i18n and escaping sniffs stay active
    private function requireCap(int $wpUserId, string $cap): void
    {
        $scope = ScopeContext::tryGet();
        if ( $scope !== null && (int) $scope->clinicId > 0 ) {
            $decision = App::authorization_service()->scoped_decision( $wpUserId, (int) $scope->clinicId, $cap );
            if ( true === $decision ) {
                return;
            }
            if ( false === $decision ) {
                throw HandwritingException::of('CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403);
            }
        }
        if (!user_can($wpUserId, $cap)) {
            throw HandwritingException::of('CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403);
        }
    }
    // phpcs:enable

    /**
     * Phase 3 Slice 6A: Clinic معتبر از ScopeContext گرفته می‌شود (fail-closed).
     * Clinic هرگز از ردیف ویزیت/سند یا پارامتر ورودی پذیرفته نمی‌شود.
     */
    private function requireTrustedClinicId(): int
    {
        $scope = ScopeContext::tryGet();
        if ($scope === null || (int) $scope->clinicId <= 0) {
            throw HandwritingException::of(
                'CLINIC_SCOPE_REQUIRED',
                'عملیات دست‌خط نیازمند زمینهٔ کلینیک معتبر است',
                400
            );
        }

        return (int) $scope->clinicId;
    }

    /**
     * مجوز Clinic-scoped برای دست‌خط.
     *
     *  - اگر شناسه‌ها نامعتبر باشند یا object Clinic با trusted Clinic برابر
     *    نباشد ⇒ 404 parity (عدم افشا) + audit.
     *  - در غیر این صورت AuthorizationService::authorize را صدا می‌زند که
     *    عضویت فعال، suspended و deny صریح را enforce می‌کند.
     */
    private function authorizeClinicScoped(int $actorUserId, int $trustedClinicId, string $permission, int $objectClinicId, string $scope): void
    {
        if ($actorUserId <= 0 || $trustedClinicId <= 0 || $objectClinicId <= 0) {
            $this->audit->log(
                'FORBIDDEN_ACCESS_ATTEMPT',
                $this->actor($actorUserId),
                'handwriting',
                0,
                null,
                null,
                null,
                ['reason' => 'invalid_clinic_identifiers', 'scope' => $scope],
                // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase locals, established file style.
                $trustedClinicId > 0 ? $trustedClinicId : null
            );

            throw HandwritingException::of('CLINIC_NOT_FOUND', 'سند/صفحه یافت نشد', 404);
        }
        if ($objectClinicId !== $trustedClinicId) {
            $missing_message = match ( $scope ) {
                'create_document', 'list_documents' => 'ویزیت یافت نشد',
                'add_page' => 'سند دست‌خط یافت نشد',
                'get_page', 'save_page' => 'صفحه دست‌خط یافت نشد',
                default => 'سند/صفحه یافت نشد',
            };
            throw HandwritingException::of( 'CLINIC_NOT_FOUND', $missing_message, 404 );
        }
        try {
            App::authorization_service()->authorize($actorUserId, $trustedClinicId, $permission);
        } catch (AuthorizationException $e) {
            $code = $e->getErrorCode();
            $http = $e->getCode() > 0 ? (int) $e->getCode() : 403;
            $msg = match ($code) {
                'AUTH_SUSPENDED' => 'عضویت شما در این Clinic معلق است.',
                'AUTH_NO_MEMBERSHIP' => 'عضویت فعال در این Clinic ندارید.',
                'AUTH_DENIED' => 'دسترسی لازم برای این عملیات را در این Clinic ندارید.',
                default => 'دسترسی لازم را ندارید',
            };
            $this->audit->log(
                'FORBIDDEN_ACCESS_ATTEMPT',
                $this->actor($actorUserId),
                'handwriting',
                0,
                null,
                null,
                null,
                ['reason' => 'scoped_authorization_failed', 'scope' => $scope, 'auth_code' => $code, 'permission' => $permission],
                // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase local, established file style.
                $trustedClinicId
            );

            throw HandwritingException::of('CLINIC_PERMISSION_DENIED', $msg, $http);
        }
    }

    /**
     * requireOwnVisit (ماتریس §4.3) — لایهٔ اضافیِ مالکیتِ پزشک/ویزیت که
     * پس از مجوز scoped اجرا می‌شود.
     *
     * @return array<string, mixed>
     */
    private function requireOwnVisit(int $actorUserId, int $visitId, string $scope): array
    {
        $visit = $this->visits->find($visitId);
        if ($visit === null) {
            throw HandwritingException::of('CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404);
        }

        $clinicianId = $this->db->fetchValue(
            'SELECT id FROM ' . $this->db->table('cpms_clinicians') . ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1',
            [$actorUserId]
        );
        if ($clinicianId === null || (int) $clinicianId !== (int) $visit['clinician_id']) {
            $user = get_userdata($actorUserId);
            $this->audit->log(
                'FORBIDDEN_ACCESS_ATTEMPT',
                ['wp_user_id' => $actorUserId, 'role' => ($user->roles[0] ?? 'unknown')],
                'handwriting',
                $visitId,
                (int) $visit['patient_id'],
                null,
                null,
                ['reason' => 'not_own_visit', 'scope' => $scope],
                (int) $visit['clinic_id']
            );

            throw HandwritingException::of('CLINIC_NOT_FOUND', 'این ویزیت به حساب شما متصل نیست', 404);
        }

        return $visit;
    }

    /**
     * @return array{wp_user_id: int, role: string}
     */
    private function actor(int $wpUserId): array
    {
        $user = get_userdata($wpUserId);

        return ['wp_user_id' => $wpUserId, 'role' => $user->roles[0] ?? 'unknown'];
    }
}
