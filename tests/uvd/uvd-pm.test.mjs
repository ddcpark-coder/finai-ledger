import test from "node:test";
import assert from "node:assert/strict";

import { createDefaultRegistries } from "../../app/uvd/core/registries.mjs";
import { createDefaultWorkspace, findNodeById, updateGridDimensions, updateNode } from "../../app/uvd/core/defaults.mjs";
import { createVerifiedHostContext } from "../../app/uvd/sp02/profiles.mjs";
import { createProfileManager, UVD_PROFILE_FORMAT } from "../../app/uvd/pm/profileManager.mjs";

function makeMemoryStorage() {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
    removeItem: (k) => map.delete(k),
  };
}

const HOST_A = createVerifiedHostContext({
  tenantId: "company-a",
  userId: "user-1",
  role: "accountant",
  permissions: ["uvd.read", "uvd.customize", "uvd.publish"],
});

const HOST_OTHER_USER = createVerifiedHostContext({
  tenantId: "company-a",
  userId: "user-2",
  role: "accountant",
  permissions: ["uvd.read", "uvd.customize"],
});

const HOST_OTHER_TENANT = createVerifiedHostContext({
  tenantId: "company-b",
  userId: "user-1",
  role: "accountant",
  permissions: ["uvd.read", "uvd.customize"],
});

test("RC02 PM consolidated 10-step scenario: create A(3x2) & B(4x3), switch, reload, duplicate, export/import, restore, reject invalid/foreign", () => {
  const registries = createDefaultRegistries();
  const storage = makeMemoryStorage();
  const pm = createProfileManager({ storage, registries });

  // 7 starter templates available
  assert.equal(pm.listTemplates().length, 7);

  // 1. Create Profile A (3x2)
  const layoutA = updateNode(createDefaultWorkspace(), "widget-kpi-1", (n) => ({ ...n, style: { accent: "teal" } }));
  const resA = pm.createProfile({ hostContext: HOST_A, name: "Profil A", layout: layoutA });
  assert.equal(resA.ok, true);
  const idA = resA.profile.id;

  // 2–3. Create Profile B (4x3) with distinct table limit & chart style
  let layoutB = updateGridDimensions(createDefaultWorkspace(), 4, 3);
  layoutB = updateNode(layoutB, "widget-invoices", (n) => ({
    ...n,
    props: { ...n.props, limit: 25, columns: ["number", "partner", "date", "amount", "vat", "status"] },
  }));
  layoutB = updateNode(layoutB, "widget-cashflow", (n) => ({
    ...n,
    props: { ...n.props, chartType: "line" },
  }));
  const resB = pm.createProfile({ hostContext: HOST_A, name: "Profil B", layout: layoutB });
  assert.equal(resB.ok, true);
  const idB = resB.profile.id;

  // 4. Save updated revision on Profile B (OCC enforced)
  const bEdited = updateNode(layoutB, "widget-kpi-1", (n) => ({ ...n, label: "Posodobljen B" }));
  const conflict = pm.saveProfile({ hostContext: HOST_A, profileId: idB, layout: bEdited, expectedRevision: 99 });
  assert.equal(conflict.ok, false);
  assert.equal(conflict.reason, "REVISION_CONFLICT");

  const savedB = pm.saveProfile({ hostContext: HOST_A, profileId: idB, layout: bEdited, expectedRevision: 1, note: "v2" });
  assert.equal(savedB.ok, true);
  assert.equal(savedB.revision, 2);

  // 5. Switch between A and B without restart
  assert.equal(pm.setActiveProfile({ hostContext: HOST_A, profileId: idA }).payload.layout.root.gridConfig.cols, 3);
  assert.equal(pm.setActiveProfile({ hostContext: HOST_A, profileId: idB }).payload.layout.root.gridConfig.cols, 4);

  // 6. Simulate app restart (fresh manager instance reading same storage)
  const pmReloaded = createProfileManager({ storage, registries });
  const reloadedList = pmReloaded.listProfiles({ hostContext: HOST_A, search: "Profil" });
  assert.equal(reloadedList.length, 3); // Privzeti profil + Profil A + Profil B
  assert.ok(reloadedList.some((p) => p.name === "Profil A"));
  assert.ok(reloadedList.some((p) => p.name === "Profil B"));
  assert.equal(pmReloaded.getActiveProfile({ hostContext: HOST_A }).id, idB);

  // 7. Duplicate Profile A and edit copy
  const dup = pmReloaded.duplicateProfile({ hostContext: HOST_A, profileId: idA, newName: "Profil A Kopija" });
  assert.equal(dup.ok, true);
  assert.equal(dup.profile.name, "Profil A Kopija");

  // 8. Export .uvdprofile and re-import (plus verify RC01 raw config migration!)
  const exported = pmReloaded.exportProfileFile({ hostContext: HOST_A, profileId: idB });
  assert.equal(exported.ok, true);
  const parsedExport = JSON.parse(exported.json);
  assert.equal(parsedExport.format, UVD_PROFILE_FORMAT);
  const imported = pmReloaded.importProfile({ hostContext: HOST_A, rawJson: exported.json });
  assert.equal(imported.ok, true);
  assert.equal(imported.importedCount, 1);

  const rc01Migration = pmReloaded.previewImport(JSON.stringify(createDefaultWorkspace()));
  assert.equal(rc01Migration.ok, true);
  assert.equal(rc01Migration.migratedFromRc01, true);

  // 9. Restore older revision 1 of Profile B
  const restored = pmReloaded.restoreRevision({ hostContext: HOST_A, profileId: idB, targetRevision: 1, expectedRevision: 2 });
  assert.equal(restored.ok, true);
  assert.equal(restored.revision, 3);
  assert.equal(findNodeById(restored.profile.payload.layout.root, "widget-kpi-1").label, "Prihodki");

  // 10. Reject invalid import (tampered checksum & forbidden keys) and foreign access
  const tampered = JSON.parse(exported.json);
  tampered.checksum = "0000000000000000";
  assert.equal(pmReloaded.previewImport(JSON.stringify(tampered)).ok, false);
  assert.equal(pmReloaded.previewImport('{"root":{"props":{"permissions":["admin"]}}}').ok, false);

  assert.throws(() => pmReloaded.getProfile({ hostContext: HOST_OTHER_USER, profileId: idA }));
  assert.throws(() => pmReloaded.getProfile({ hostContext: HOST_OTHER_TENANT, profileId: idA }));
});
