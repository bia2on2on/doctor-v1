#!/usr/bin/env python3
"""Regression tests for the companion compatibility gate.

These tests run with the standard library only and execute in seconds, so they
are part of the static lane for every pull request.

Two kinds of assertion live here:

* **live assertions** — the repository's current production plugin and companion
  satisfy the compatibility contract;
* **detector assertions** — each check still *fails* on the shape of the bug it
  exists to catch. A gate that cannot fail is not a gate, so the historical
  defect shapes are reconstructed in memory and handed to the check functions.

These are NOT WordPress runtime evidence. Ownership and deletion correctness
under a real database is proven by the PHP suites and the real-WordPress lanes.
"""

from __future__ import annotations

import json
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCRIPTS = ROOT / ".github" / "scripts" / "companion-compat"
sys.path.insert(0, str(SCRIPTS))

import companion_state as cs  # noqa: E402
import evaluate  # noqa: E402
import production_features as pf  # noqa: E402
import production_schema as ps  # noqa: E402

MANIFEST = ROOT / "tools" / "disposable-demo-installer" / "compatibility.json"
COMPANION = ROOT / "tools" / "disposable-demo-installer"
PLUGIN = ROOT / "clinic-practice-management"

COMPOSITE_TABLES = {
    "cpms_building_finance_consents",
    "cpms_building_totals_grants",
    "cpms_message_participants",
    "cpms_visit_consultation_fees",
    "cpms_visit_fee_snapshot_failures",
}
SCHEMA_0030_TABLES = {
    "cpms_message_threads",
    "cpms_message_participants",
    "cpms_messages",
    "cpms_doctor_consultation_fees",
    "cpms_visit_consultation_fees",
    "cpms_visit_charge_items",
    "cpms_visit_fee_snapshot_failures",
}


def load_manifest() -> dict:
    return json.loads(MANIFEST.read_text(encoding="utf-8"))


class DerivedProductionFacts(unittest.TestCase):
    """The production side is derived, never hand-maintained."""

    @classmethod
    def setUpClass(cls) -> None:
        cls.schema = ps.load(PLUGIN)
        cls.surface = pf.load(PLUGIN)

    def test_schema_head_matches_the_pinned_contract(self) -> None:
        self.assertEqual("2026_12_26_0041", self.schema.head)
        self.assertEqual(40, len(self.schema.versions))
        self.assertEqual(69, len(self.schema.live_tables()))

    def test_schema_0030_tables_are_discovered(self) -> None:
        live = self.schema.live_tables()
        self.assertTrue(SCHEMA_0030_TABLES.issubset(live))
        for table in SCHEMA_0030_TABLES:
            self.assertEqual("2026_10_27_0030", self.schema.tables[table].introduced_by)

    def test_schema_0031_adds_only_the_audit_guard(self) -> None:
        """Schema 0031 adds exactly one table, and it is the singleton guard."""
        self.assertEqual(["cpms_audit_seq"], self.schema.tables_added_in("2026_10_31_0031"))
        guard = self.schema.tables["cpms_audit_seq"]
        self.assertEqual(["id"], guard.primary_key)
        self.assertEqual(["id", "last_audit_id", "created_at", "updated_at"], guard.columns)
        self.assertEqual([], guard.foreign_keys, "the guard references no tenant parent")
        for tenant_column in ("clinic_id", "organization_id"):
            self.assertNotIn(tenant_column, guard.columns)

    def test_tables_without_a_surrogate_id_are_identified(self) -> None:
        without_id = {
            name for name in self.schema.live_tables() if not self.schema.tables[name].surrogate_id
        }
        self.assertEqual(
            COMPOSITE_TABLES | {"cpms_rate_limits", "cpms_schema_migrations"},
            without_id,
        )

    def test_membership_id_is_the_only_schema_wide_ambiguous_column(self) -> None:
        parents: dict[str, set[str]] = {}
        for name in self.schema.live_tables():
            for fk in self.schema.tables[name].foreign_keys:
                parents.setdefault(fk.column, set()).add(fk.references_table)
        ambiguous = {column: sorted(p) for column, p in parents.items() if len(p) > 1}
        self.assertEqual(
            {"membership_id": ["cpms_clinic_memberships", "cpms_organization_memberships"]},
            ambiguous,
        )

    def test_role_and_capability_surface_is_derived(self) -> None:
        self.assertEqual(5, len(self.surface.roles))
        self.assertEqual(47, len(self.surface.capabilities))
        self.assertIn("cpms_doctor", self.surface.roles)

    def test_rest_surface_includes_the_schema_0030_endpoints(self) -> None:
        paths = self.surface.route_paths()
        self.assertIn("clinic/v1/staff/portal/messages/threads", paths)
        self.assertIn("clinic/v1/staff/portal/pricing/default-fee", paths)
        self.assertEqual([], self.surface.unparsed)


class CompanionDeclaredState(unittest.TestCase):
    """The companion's declared state matches the derived production facts."""

    @classmethod
    def setUpClass(cls) -> None:
        cls.state = cs.load(COMPANION)
        cls.manifest = load_manifest()

    def test_schema_pin_is_current(self) -> None:
        self.assertEqual("2026_12_26_0041", self.state.schema_version)
        self.assertEqual("2026_12_26_0041", self.manifest["compatibility"]["companion_schema_pin"])

    def test_inventory_is_the_manifest_inventory(self) -> None:
        self.assertEqual(sorted(self.manifest["tables"]), sorted(self.state.known_tables))
        # Current head 0041: 58 operational + 11 system tables. The manifest
        # is the reviewed inventory of record; the companion partition must match.
        self.assertEqual(69, len(self.manifest["tables"]))
        self.assertEqual(58, len(self.state.operational_tables))
        self.assertEqual(11, len(self.state.system_tables))
        self.assertEqual(69, len(self.state.known_tables))

    def test_membership_id_sets_are_namespaced(self) -> None:
        self.assertNotIn("membership_id", self.state.scoped_column_map)
        self.assertEqual(
            "clinic_membership_ids",
            self.state.scoped_table_to_set["cpms_clinic_memberships"],
        )
        self.assertEqual(
            "org_membership_ids",
            self.state.scoped_table_to_set["cpms_organization_memberships"],
        )
        self.assertEqual(
            "org_membership_ids",
            self.state.scoped_table_ownership["cpms_organization_membership_capabilities"][
                "membership_id"
            ],
        )

    def test_composite_key_tables_are_implemented(self) -> None:
        self.assertEqual(
            {
                "cpms_building_finance_consents": ["clinician_id"],
                "cpms_building_totals_grants": ["clinic_id", "organization_id"],
                "cpms_message_participants": ["thread_id", "wp_user_id"],
                "cpms_visit_consultation_fees": ["visit_id"],
                "cpms_visit_fee_snapshot_failures": ["visit_id"],
            },
            self.state.composite_key_tables,
        )

    def test_volatile_options_are_narrow_and_justified(self) -> None:
        self.assertEqual(
            {"cpms_jobs_last_tick_at", "cpms_backup_last_run_at"},
            set(self.state.baseline_volatile_options),
        )
        for reason in self.state.baseline_volatile_options.values():
            self.assertGreater(len(reason), 20, "every volatile option needs a written justification")

    def test_no_source_element_is_unparsed(self) -> None:
        self.assertEqual([], self.state.unparsed)


class GateBehaviour(unittest.TestCase):
    """The gate passes for compatibility and reports the declared demo gaps."""

    def test_compatibility_scope_passes(self) -> None:
        result = evaluate.evaluate(ROOT, gate="compatibility")
        self.assertTrue(result["ok"], evaluate.render(result))
        self.assertEqual(0, result["counts"]["blocker"])

    def test_declared_demo_gaps_block_the_full_gate(self) -> None:
        """A demo-required feature without a harness journey is a GAP, and a GAP
        fails `--gate all` while `--gate compatibility` still passes.

        The repository itself is expected to be complete, so the gap is injected
        rather than borrowed from whatever state the manifest happens to be in:
        the check must stay a real check even after every feature is covered.
        """
        root = self._root_with_manifest(self._without_journeys("doctor_visit_pricing"))
        result = evaluate.evaluate(root, gate="all")
        self.assertFalse(result["ok"])
        self.assertFalse(result["compatibility_complete"])
        gap_ids = {
            finding["message"]
            for finding in result["findings"]
            if finding["severity"] == "gap" and finding["check"] == "demo_coverage"
        }
        self.assertTrue(
            any("doctor_visit_pricing" in message for message in gap_ids),
            json.dumps(sorted(gap_ids)),
        )
        self.assertEqual(0, evaluate.main(["--root", str(root), "--gate", "compatibility", "--quiet"]))
        self.assertEqual(1, evaluate.main(["--root", str(root), "--gate", "all", "--quiet"]))

    def test_repository_is_complete_for_both_gates(self) -> None:
        """The committed companion really covers every demo-required feature."""
        result = evaluate.evaluate(ROOT, gate="all")
        self.assertTrue(result["ok"], json.dumps(result["findings"])[:2000])
        self.assertTrue(result["compatibility_complete"])
        self.assertEqual([], result["summary"]["demo_required_features_without_journeys"])

    def test_unclaimed_patient_portal_route_is_a_gap(self) -> None:
        """Demo-relevant detection is not limited to the staff portal.

        Dropping the patient portal route from every feature must be reported as
        a GAP, the same as a staff-portal route would be.
        """

        def mutate(manifest: dict) -> dict:
            for feature in manifest.get("features") or []:
                feature["routes"] = [
                    route for route in feature.get("routes") or []
                    if "patient/my-records" not in route
                ]
            return manifest

        root = self._root_with_manifest(mutate)
        result = evaluate.evaluate(root, gate="all")
        self.assertFalse(result["ok"])
        messages = " ".join(
            finding["message"]
            for finding in result["findings"]
            if finding["severity"] == "gap" and finding["check"] == "feature_surface"
        )
        self.assertIn("patient/my-records", messages)

    def test_unclaimed_booking_route_is_a_gap(self) -> None:
        def mutate(manifest: dict) -> dict:
            for feature in manifest.get("features") or []:
                feature["routes"] = [
                    route for route in feature.get("routes") or []
                    if "booking/confirm" not in route
                ]
            return manifest

        root = self._root_with_manifest(mutate)
        result = evaluate.evaluate(root, gate="all")
        messages = " ".join(
            finding["message"]
            for finding in result["findings"]
            if finding["severity"] == "gap" and finding["check"] == "feature_surface"
        )
        self.assertIn("booking/confirm", messages)

    def test_entrypoint_exit_codes(self) -> None:
        self.assertEqual(0, evaluate.main(["--root", str(ROOT), "--gate", "compatibility", "--quiet"]))
        self.assertEqual(0, evaluate.main(["--root", str(ROOT), "--gate", "all", "--quiet"]))

    # -- helpers ---------------------------------------------------------

    @staticmethod
    def _without_journeys(feature_id: str):
        def mutate(manifest: dict) -> dict:
            for feature in manifest.get("features") or []:
                if feature.get("id") == feature_id:
                    feature["journeys"] = []
            return manifest

        return mutate

    def _root_with_manifest(self, mutate) -> Path:
        """A throwaway repository root whose only difference is the manifest."""
        import shutil
        import tempfile

        root = Path(tempfile.mkdtemp(prefix="cpdd-gate-"))
        self.addCleanup(shutil.rmtree, root, True)
        (root / "clinic-practice-management").symlink_to(PLUGIN, target_is_directory=True)
        (root / "tests").symlink_to(ROOT / "tests", target_is_directory=True)
        # The schema-pin scan reads the workflow files, so the throwaway root
        # needs them too; everything else about the checkout is shared.
        (root / ".github").symlink_to(ROOT / ".github", target_is_directory=True)
        companion = root / "tools" / "disposable-demo-installer"
        companion.mkdir(parents=True)
        for entry in sorted(COMPANION.iterdir()):
            if entry.name == "compatibility.json":
                continue
            (companion / entry.name).symlink_to(
                entry, target_is_directory=entry.is_dir()
            )
        manifest = mutate(load_manifest())
        (companion / "compatibility.json").write_text(
            json.dumps(manifest, indent=2, sort_keys=True, ensure_ascii=False) + "\n",
            encoding="utf-8",
        )
        return root

    def test_manifest_is_deterministic(self) -> None:
        """The committed manifest must equal a fresh derivation, byte for byte.

        The sync workflow regenerates this file; non-deterministic output would
        produce a reviewable-looking diff on every run.
        """
        import author_manifest

        regenerated = author_manifest.build(ROOT)
        self.assertEqual(
            json.dumps(regenerated, indent=2, sort_keys=True, ensure_ascii=False) + "\n",
            MANIFEST.read_text(encoding="utf-8"),
        )


class RefundOwnership(unittest.TestCase):
    """The financial claim table has an explicit, fail-closed teardown rule."""

    @classmethod
    def setUpClass(cls) -> None:
        cls.state = cs.load(COMPANION)
        cls.manifest = load_manifest()
        cls.entry = cls.manifest["tables"]["cpms_refunds"]
        cls.scoped_source = (COMPANION / "includes" / "class-cpms-demo-scoped-teardown.php").read_text(
            encoding="utf-8"
        )

    def test_refund_inventory_and_ownership_are_reviewed(self) -> None:
        self.assertEqual("2026_12_26_0041", self.entry["since"])
        self.assertEqual("operational", self.entry["inventory"])
        self.assertEqual("deletable", self.entry["teardown_class"])
        self.assertEqual({"kind": "tenant", "column": "clinic_id"}, self.entry["ownership_rule"])
        self.assertIn("cpms_refunds", self.state.operational_tables)
        self.assertNotIn("actor_wp_user_id", self.entry["ownership_columns"])
        self.assertIn("actor_wp_user_id", self.state.scoped_user_references)

    def test_refund_requires_payment_attribution_and_precedes_its_parents(self) -> None:
        self.assertRegex(
            self.scoped_source,
            r"'cpms_refunds'\s*=>\s*array\( 'cpms_payments', 'payment_id' \)",
        )
        order = self.state.delete_order
        self.assertIn("cpms_refunds", order)
        for parent in ("cpms_payments", "cpms_invoices", "cpms_clinics"):
            self.assertLess(order.index("cpms_refunds"), order.index(parent), parent)


class AuditGuardOwnership(unittest.TestCase):
    """Schema 0031's `cpms_audit_seq` guard is safe in BOTH lanes.

    The guard is a singleton (id = 1) that production's AuditLogger locks and
    fast-forwards on every audit append. It carries no clinic, organization or
    parent reference, so no row in it can ever prove demo ownership. These tests
    pin the consequences of that fact: it is known (so neither lane is blind to
    it), it is system state (so the strict clean-site preflight does not read the
    seeded row as demo residue), and it is unreachable by every deletion path (so
    the scoped lane cannot destroy install-level host state).
    """

    @classmethod
    def setUpClass(cls) -> None:
        cls.state = cs.load(COMPANION)
        cls.manifest = load_manifest()
        cls.entry = cls.manifest["tables"]["cpms_audit_seq"]

    def test_guard_is_known_to_the_companion(self) -> None:
        self.assertIn("cpms_audit_seq", self.state.known_tables)
        self.assertIn("cpms_audit_seq", self.manifest["tables"])
        self.assertEqual(
            "2026_10_31_0031",
            self.entry["since"],
            "the guard must be attributed to the migration that created it",
        )

    def test_guard_is_system_state_not_operational_data(self) -> None:
        """A seeded guard row must not make a clean disposable site look dirty.

        `Preflight::check_cpms_data()` requires every OPERATIONAL_TABLE to be
        empty and tolerates rows in SYSTEM_TABLES (that is how the migration
        bookkeeping table survives teardown). Classifying the guard as
        operational would make every migrated site fail the clean-site preflight.
        """
        self.assertIn("cpms_audit_seq", self.state.system_tables)
        self.assertNotIn("cpms_audit_seq", self.state.operational_tables)
        self.assertEqual("system", self.entry["inventory"])

    def test_guard_is_never_owned_in_scoped_mode(self) -> None:
        self.assertIn("cpms_audit_seq", self.state.scoped_never_owned)
        self.assertEqual(
            self.manifest["ownership_rules"]["never_owned"]["cpms_audit_seq"],
            self.state.scoped_never_owned["cpms_audit_seq"],
            "the companion and the manifest must state the same never-owned reason",
        )
        self.assertGreater(len(self.state.scoped_never_owned["cpms_audit_seq"]), 20)
        self.assertEqual("never", self.entry["ownership_rule"]["kind"])
        self.assertEqual({}, self.entry["ownership_columns"])
        self.assertIsNone(self.entry["feeds_id_set"])

    def test_guard_is_outside_every_deletion_path(self) -> None:
        """Neither lane may delete the guard."""

        self.assertEqual("runner_managed", self.entry["teardown_class"])
        self.assertEqual("never", self.entry["teardown_mode"])
        self.assertNotIn("cpms_audit_seq", self.state.delete_order)
        self.assertNotIn("cpms_audit_seq", self.state.scoped_constants.get("GLOBAL_TABLES", []))
        self.assertNotIn(
            "cpms_audit_seq", self.state.scoped_constants.get("PRESERVED_PARENT_TABLES", [])
        )

    def test_gate_reports_no_audit_guard_finding(self) -> None:
        result = evaluate.evaluate(ROOT, gate="compatibility")
        guard_findings = [
            finding["message"]
            for finding in result["findings"]
            if "cpms_audit_seq" in finding["message"]
        ]
        self.assertEqual([], guard_findings)
        # Inventory and teardown must be clean at BOTH severities: an
        # "info" row here would still mean the table is not fully evaluated.
        for check in ("table_inventory", "inventory_partition", "teardown_coverage"):
            self.assertEqual(
                [],
                [f["message"] for f in result["findings"] if f["check"] == check],
                f"{check} must report nothing for the resolved 0031 inventory",
            )
        guard_blockers = [
            f["message"]
            for f in result["findings"]
            if f["check"] == "ownership_rules" and f["severity"] == evaluate.BLOCKER
        ]
        self.assertEqual([], guard_blockers)

    def test_scoped_baseline_excludes_only_the_two_guard_columns(self) -> None:
        """A demo audit append must not read as baseline drift.

        The baseline hashes baseline rows and refuses teardown when one changed.
        Every audit append rewrites `last_audit_id`/`updated_at`, so those two
        columns are excluded - and nothing else, so the guard's identity stays
        covered. This is a source-level assertion: the PHP suites prove the
        behaviour under a real database.
        """
        source = (COMPANION / "includes" / "class-cpms-demo-scoped-baseline.php").read_text(
            encoding="utf-8"
        )
        self.assertIn(
            "'cpms_audit_seq' => array( 'last_audit_id', 'updated_at' ),",
            source,
            "the guard's mutable columns must be declared volatile, narrowly",
        )
        self.assertIn("return array( 'id' );", source, "the guard's key must be its id alone")


class AuditGuardAgainstProductionWrites(unittest.TestCase):
    """The companion's guard handling is derived from what production WROTE.

    `AuditLogger` (production, schema 0031) locks the singleton guard row
    `FOR UPDATE`, then updates exactly two bookkeeping columns inside the same
    transaction, and throws when the row is absent. Those three facts decide the
    companion's obligations, so they are read out of the production source here
    instead of being restated by hand: if production ever writes another column,
    or stops locking the row, the scoped baseline's narrow volatility list would
    silently become wrong and this test says so.
    """

    AUDIT_LOGGER = PLUGIN / "src" / "Infrastructure" / "Audit" / "AuditLogger.php"

    @classmethod
    def setUpClass(cls) -> None:
        cls.source = cls.AUDIT_LOGGER.read_text(encoding="utf-8")
        cls.state = cs.load(COMPANION)
        cls.manifest = load_manifest()
        cls.baseline_source = (
            COMPANION / "includes" / "class-cpms-demo-scoped-baseline.php"
        ).read_text(encoding="utf-8")

    def test_production_reads_the_guard(self) -> None:
        self.assertIn("cpms_audit_seq", self.source)

    def test_the_guard_is_locked_per_append(self) -> None:
        """A demo append contends on this row, so it is not site data."""
        self.assertRegex(
            self.source,
            r"fetchRowForUpdate\(\s*'SELECT id FROM ' \. \$this->db->table\( 'cpms_audit_seq'",
            "production must lock the guard row for the serialization contract to hold",
        )

    def test_production_fails_closed_when_the_guard_is_missing(self) -> None:
        """Deleting the row would break every audit append on the site."""
        self.assertIn("audit guard row missing", self.source)
        self.assertEqual("runner_managed", self.manifest["tables"]["cpms_audit_seq"]["teardown_class"])
        self.assertNotIn("cpms_audit_seq", self.state.delete_order)

    def test_baseline_volatility_equals_the_columns_production_writes(self) -> None:
        import re

        written = set(
            re.findall(
                r"([a-z_]+) = %[ds]",
                re.search(
                    r"'UPDATE ' \. \$this->db->table\( 'cpms_audit_seq' \) \. ' SET (?P<set>[^']+)'",
                    self.source,
                ).group("set"),
            )
        )
        self.assertEqual({"last_audit_id", "updated_at"}, written, "production's guard writes changed")

        declared = set(
            re.findall(
                r"'([a-z_]+)'",
                re.search(
                    r"'cpms_audit_seq' => array\( (?P<columns>[^)]*)\)",
                    self.baseline_source,
                ).group("columns"),
            )
        )
        self.assertEqual(
            written,
            declared,
            "the scoped baseline must exclude exactly the columns production rewrites, "
            "so a legitimate append cannot read as drift and nothing else is exempted",
        )


class AuditGuardDetectorsStillFail(unittest.TestCase):
    """A wrong rule for the guard must be rejected, not silently accepted."""

    @classmethod
    def setUpClass(cls) -> None:
        cls.schema = ps.load(PLUGIN)
        cls.state = cs.load(COMPANION)
        cls.manifest = load_manifest()

    def test_deletable_classification_without_teardown_entry_is_rejected(self) -> None:
        manifest = json.loads(json.dumps(self.manifest))
        manifest["tables"]["cpms_audit_seq"]["teardown_class"] = "deletable"
        report = evaluate.Report()
        evaluate.check_teardown_coverage(self.schema, self.state, manifest, report)
        blocked = [
            f.message
            for f in report.findings
            if f.check == "teardown_coverage" and f.severity == evaluate.BLOCKER
        ]
        self.assertTrue(
            any("cpms_audit_seq" in message for message in blocked),
            f"a deletable guard must be rejected, got {blocked}",
        )

    def test_never_owned_guard_in_delete_order_is_rejected(self) -> None:
        state = cs.load(COMPANION)
        state.delete_order = list(state.delete_order) + ["cpms_audit_seq"]
        report = evaluate.Report()
        evaluate.check_ownership_rule_agreement(self.schema, state, self.manifest, report)
        blocked = [
            f.message for f in report.findings if f.check == "ownership_rules" and f.severity == evaluate.BLOCKER
        ]
        self.assertTrue(
            any("cpms_audit_seq" in message for message in blocked),
            f"a never-owned guard in DELETE_ORDER must be a blocker, got {blocked}",
        )

    def test_dropping_the_guard_from_the_inventory_is_rejected(self) -> None:
        state = cs.load(COMPANION)
        state.known_tables = [t for t in state.known_tables if t != "cpms_audit_seq"]
        report = evaluate.Report()
        evaluate.check_table_inventory(self.schema, state, self.manifest, report)
        blocked = [
            f.message for f in report.findings if f.check == "table_inventory"
        ]
        self.assertTrue(
            any("cpms_audit_seq" in message for message in blocked),
            f"an inventory that forgets the new table must fail closed, got {blocked}",
        )


class DetectorsStillFail(unittest.TestCase):
    """Reconstruct historical defect shapes and prove each check rejects them."""

    @classmethod
    def setUpClass(cls) -> None:
        cls.schema = ps.load(PLUGIN)
        cls.state = cs.load(COMPANION)
        cls.manifest = load_manifest()

    def _report(self):
        return evaluate.Report()

    def test_membership_id_collision_is_rejected(self) -> None:
        """Defect A: one shared membership_ids set fed by clinic memberships."""
        state = cs.load(COMPANION)
        state.scoped_column_map = dict(state.scoped_column_map)
        state.scoped_column_map["membership_id"] = "membership_ids"
        report = self._report()
        evaluate.check_ownership_rules(self.schema, state, self.manifest, report)
        checks = {f.check for f in report.findings if f.severity == evaluate.BLOCKER}
        self.assertIn("ownership_ambiguity", checks)
        message = " ".join(f.message for f in report.findings if f.check == "ownership_ambiguity")
        self.assertIn("cpms_organization_memberships", message)

    def test_missing_composite_key_rule_is_rejected(self) -> None:
        """Defect B: tables without an `id` column were skipped entirely."""
        state = cs.load(COMPANION)
        state.composite_key_tables = {}
        report = self._report()
        evaluate.check_ownership_rules(self.schema, state, self.manifest, report)
        blocked = {
            f.message
            for f in report.findings
            if f.check == "composite_key" and f.severity == evaluate.BLOCKER
        }
        for table in COMPOSITE_TABLES:
            self.assertTrue(
                any(table in message for message in blocked),
                f"{table} must be reported when its composite-key rule is missing",
            )

    def test_actor_column_as_ownership_is_rejected(self) -> None:
        """Defect H: a WordPress user id was accepted as proof of ownership.

        This is the exact regression. Re-adding one actor column to the global
        ownership map must fail the gate, because a foreign Clinic row can name
        a synthetic demo account and would then be claimed and deleted.
        """
        state = cs.load(COMPANION)
        state.scoped_column_map = dict(state.scoped_column_map)
        state.scoped_column_map["actor_wp_user_id"] = "user_ids"
        report = self._report()
        evaluate.check_ownership_rule_agreement(self.schema, state, self.manifest, report)
        blocked = [
            f.message for f in report.findings if f.check == "ownership_rules" and f.severity == evaluate.BLOCKER
        ]
        self.assertTrue(
            any("actor_wp_user_id" in message for message in blocked),
            f"an actor column mapped to user_ids must be a blocker, got {blocked}",
        )

    def test_actor_column_in_a_costume_table_rule_is_rejected(self) -> None:
        """Defect H, second shape: per-table actor ownership."""
        state = cs.load(COMPANION)
        state.scoped_table_ownership = {
            "cpms_clinicians": {"wp_user_id": "user_ids"},
        }
        report = self._report()
        evaluate.check_ownership_rule_agreement(self.schema, state, self.manifest, report)
        blocked = [
            f.message for f in report.findings if f.check == "ownership_rules" and f.severity == evaluate.BLOCKER
        ]
        self.assertTrue(any("cpms_clinicians.wp_user_id" in message for message in blocked), blocked)

    def test_missing_tenant_boundary_is_rejected(self) -> None:
        """A deletable table with no rule must fail closed, not be skipped."""
        state = cs.load(COMPANION)
        state.scoped_tenant_ownership = dict(state.scoped_tenant_ownership)
        del state.scoped_tenant_ownership["cpms_clinicians"]
        report = self._report()
        evaluate.check_ownership_rule_agreement(self.schema, state, self.manifest, report)
        blocked = [
            f.message for f in report.findings if f.check == "ownership_rules" and f.severity == evaluate.BLOCKER
        ]
        self.assertTrue(any("cpms_clinicians" in message for message in blocked), blocked)

    def test_dropped_user_reference_column_is_rejected(self) -> None:
        """The dependency scan surface must match the reviewed declaration."""
        state = cs.load(COMPANION)
        state.scoped_user_references = [
            column for column in state.scoped_user_references if column != "issued_by_wp_user_id"
        ]
        report = self._report()
        evaluate.check_ownership_rule_agreement(self.schema, state, self.manifest, report)
        blocked = [
            f.message for f in report.findings if f.check == "ownership_rules" and f.severity == evaluate.BLOCKER
        ]
        self.assertTrue(any("issued_by_wp_user_id" in message for message in blocked), blocked)

    def test_undeclared_volatile_option_is_rejected(self) -> None:
        """Defect E: broad exemption of shared options hid unauthorised changes."""
        state = cs.load(COMPANION)
        state.baseline_volatile_options = dict(state.baseline_volatile_options)
        state.baseline_volatile_options["cpms_role_caps_override"] = "made up"
        report = self._report()
        evaluate.check_volatile_options(state, self.manifest, report)
        messages = " ".join(f.message for f in report.findings)
        self.assertIn("cpms_role_caps_override", messages)
        self.assertTrue(any(f.severity == evaluate.BLOCKER for f in report.findings))

    def test_unknown_production_table_is_rejected(self) -> None:
        """Unknown tables must never pass silently."""
        manifest = json.loads(json.dumps(self.manifest))
        manifest["tables"].pop("cpms_message_threads")
        report = self._report()
        evaluate.check_table_inventory(self.schema, self.state, manifest, report)
        messages = " ".join(f.message for f in report.findings if f.check == "table_inventory")
        self.assertIn("cpms_message_threads", messages)

    def test_stale_schema_pin_is_rejected(self) -> None:
        state = cs.load(COMPANION)
        state.schema_version = "2026_10_18_0029"
        report = self._report()
        evaluate.check_schema_head(self.schema, state, self.manifest, report)
        self.assertTrue(
            any(f.check == "schema_head" and f.severity == evaluate.BLOCKER for f in report.findings)
        )

    def test_missing_teardown_coverage_is_rejected(self) -> None:
        state = cs.load(COMPANION)
        state.delete_order = [t for t in state.delete_order if t != "cpms_visit_charge_items"]
        report = self._report()
        evaluate.check_teardown_coverage(self.schema, state, self.manifest, report)
        self.assertTrue(
            any(
                "cpms_visit_charge_items" in f.message and f.severity == evaluate.BLOCKER
                for f in report.findings
            )
        )

    def test_stale_workflow_schema_pin_is_rejected(self) -> None:
        """A lane's hardcoded schema assertion must match the derived head.

        Both companion lanes once asserted `2026_10_18_0029` long after production
        had moved on. Because their path filters exclude the production subtree
        they only ran on a companion change, so the staleness surfaced as a red
        lane on an unrelated pull request instead of being evaluated here.

        The stale version injected below is derived from the migration history
        rather than hardcoded: a hardcoded literal silently stopped mutating
        anything once production advanced past it, which turned this detector
        into a no-op. If a lane no longer asserts the head at all, the mutation
        below cannot be built and this test fails loudly instead of passing.
        """
        manifest = load_manifest()
        scan = manifest["schema_pin_scan"]
        self.assertTrue(scan["files"])
        report = self._report()
        evaluate.check_stale_workflow_pins(self.schema, manifest, report, ROOT)
        self.assertEqual(
            [], [f.message for f in report.findings], "the committed workflows must be current"
        )

        head = self.schema.head
        stale_version = next(v for v in reversed(self.schema.versions) if v != head)
        stale = json.loads(json.dumps(manifest))
        stale["schema_pin_scan"]["allowed_historical_versions"] = []
        stale["schema_pin_scan"]["files"] = [
            rel for rel in scan["files"] if rel.endswith("scoped-demo.yml")
        ]
        target = ROOT / stale["schema_pin_scan"]["files"][0]
        original = target.read_text(encoding="utf-8")
        try:
            mutated = original.replace(head, stale_version)
            self.assertNotEqual(
                original,
                mutated,
                f"{target.name} must assert the current head `{head}` for this detector to mean anything",
            )
            target.write_text(mutated, encoding="utf-8")
            report = self._report()
            evaluate.check_stale_workflow_pins(self.schema, stale, report, ROOT)
            messages = " ".join(f.message for f in report.findings)
            self.assertIn(stale_version, messages)
            self.assertTrue(any(f.severity == evaluate.BLOCKER for f in report.findings))
        finally:
            target.write_text(original, encoding="utf-8")

    def test_unimplemented_safety_invariant_is_rejected(self) -> None:
        manifest = json.loads(json.dumps(self.manifest))
        for invariant in manifest["safety_invariants"]:
            if invariant["id"] == "foreign_identity_link_guard":
                invariant["requires"] = ["THIS_TOKEN_DOES_NOT_EXIST"]
        report = self._report()
        evaluate.check_safety_invariants(ROOT, manifest, report)
        self.assertTrue(
            any(f.severity == evaluate.BLOCKER for f in report.findings),
            "a safety invariant that is no longer implemented must block",
        )


class JourneyContract(unittest.TestCase):
    """A feature may not claim a journey that no harness implements."""

    def test_both_harnesses_declare_journeys(self) -> None:
        manifest = load_manifest()
        report = evaluate.Report()
        discovered: set[str] = set()
        for relpath in manifest["sources"]["browser_journeys"]:
            path = ROOT / relpath
            self.assertTrue(path.is_file(), relpath)
            discovered |= evaluate._declared_journeys(path.read_text(encoding="utf-8"), relpath, report)
        self.assertTrue(discovered)
        self.assertEqual([], [f.message for f in report.findings])

    def test_every_declared_journey_exists(self) -> None:
        manifest = load_manifest()
        report = evaluate.Report()
        discovered: set[str] = set()
        for relpath in manifest["sources"]["browser_journeys"]:
            path = ROOT / relpath
            discovered |= evaluate._declared_journeys(path.read_text(encoding="utf-8"), relpath, report)
        declared = {
            journey
            for feature in manifest["features"]
            for journey in feature.get("journeys") or []
        }
        self.assertEqual(set(), declared - discovered)


if __name__ == "__main__":
    unittest.main(verbosity=2)
