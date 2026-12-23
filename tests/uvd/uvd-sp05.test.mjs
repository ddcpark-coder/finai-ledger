import test from "node:test";
import assert from "node:assert/strict";

import { createDefaultRegistries } from "../../app/uvd/core/registries.mjs";
import { createDefaultWorkspace } from "../../app/uvd/core/defaults.mjs";
import {
  buildGitHubPublicationManifest,
  computeMultiDimensionPivot,
  createIsolatedProjectAdapter,
  createSyntheticProjectProfiles,
  generateAiLayoutDraft,
  migrateConfigVersion,
  runUniversalDiscovery,
} from "../../app/uvd/sp05/universalEngine.mjs";

test("synthetic project profiles and isolated adapters enforce synthetic-only boundary", () => {
  const profiles = createSyntheticProjectProfiles();
  assert.equal(profiles.length, 3);
  const adapter = createIsolatedProjectAdapter(profiles[0]);
  assert.equal(adapter.syntheticOnly, true);
  assert.equal(adapter.getConfig().scope.companyId, profiles[0].tenantScope);
  assert.throws(() => createIsolatedProjectAdapter({ id: "real-prod", syntheticOnly: false }));
});

test("universal discovery proposes safe web + Windows controls and rejects disallowed ones", () => {
  const res = runUniversalDiscovery({
    webManifests: [
      { id: "web.kpi.ok", category: "kpi", title: "KPI" },
      { id: "web.bad", category: "kpi", script: "evil()" },
    ],
    winFormsControls: [
      { controlType: "DataGridView", name: "invoiceGrid" },
      { controlType: "Process", name: "shellRunner" },
    ],
  });
  assert.equal(res.webProposals.length, 1);
  assert.equal(res.webRejected.length, 1);
  assert.equal(res.windowsProposals.length, 1);
  assert.equal(res.windowsRejected.length, 1);
});

test("migrations, dry-run GitHub manifest, AI draft-only assistant, and multi-dim pivot", () => {
  const registries = createDefaultRegistries();
  const v40 = createDefaultWorkspace();
  v40.schemaVersion = "4.0.0";
  delete v40.density;

  const mig = migrateConfigVersion(v40, "4.1.0", registries);
  assert.equal(mig.ok, true);
  assert.equal(mig.config.schemaVersion, "4.1.0");
  assert.equal(mig.config.density, "comfortable");

  const manifest = buildGitHubPublicationManifest({ projectId: "finai-demo", config: mig.config, registries });
  assert.equal(manifest.ok, true);
  assert.equal(manifest.dryRun, true);
  assert.match(manifest.sha256, /^[0-9a-f]{64}$/);

  const draft = generateAiLayoutDraft("Pripravi 4x3 svetlo postavitev z črtastim grafikonom v angleščini", registries);
  assert.equal(draft.draftOnly, true);
  assert.equal(draft.mode, "deterministic_template");
  assert.equal(draft.liveAiConnected, false);
  assert.equal(draft.modelProvider, null);
  assert.equal(draft.autoApplied, false);
  assert.equal(draft.requiresHumanApproval, true);
  assert.equal(draft.config.root.gridConfig.cols, 4);
  assert.equal(draft.config.theme, "light");
  assert.equal(draft.config.locale, "en");
  assert.equal(draft.validation.valid, true);

  const pivot = computeMultiDimensionPivot(
    [
      { status: "plačano", category: "storitve", amount: 100 },
      { status: "plačano", category: "storitve", amount: 50 },
      { status: "odprto", category: "blago", amount: 300 },
    ],
    "status",
    "category",
    "amount"
  );
  assert.equal(pivot[0].primary, "odprto");
  assert.equal(pivot[1].total, 150);
});
