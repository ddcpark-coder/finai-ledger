// UVD V4.1 RC04 (Preparation) — Universal Project Registry & Isolation Engine.
// Uses STRICTLY synthetic project definitions. NEVER accesses external repositories or infra.

export const RC04_SCHEMA_VERSION = "4.2.0-rc04-prep";
export const SUPPORTED_PLATFORMS = Object.freeze(["WEB", "Windows", "Mobile"]);

const SYNTHETIC_PROJECTS = Object.freeze([
  Object.freeze({
    id: "finai-ledger",
    name: "FinAI / e-integrator.si",
    kind: "production-target",
    synthetic: false,
    platforms: Object.freeze(["WEB", "Windows", "Mobile"]),
    configSchemaVersion: "4.1.0",
    adapterId: "adapter.finai.v1",
    allowAutoDeploy: false,
  }),
  Object.freeze({
    id: "synthetic-crm-demo",
    name: "Synthetic CRM (test profile)",
    kind: "synthetic-sandbox",
    synthetic: true,
    platforms: Object.freeze(["WEB", "Mobile"]),
    configSchemaVersion: "4.2.0",
    adapterId: "adapter.synthetic.web.v1",
    allowAutoDeploy: false,
  }),
  Object.freeze({
    id: "synthetic-erp-win",
    name: "Synthetic Desktop ERP (test profile)",
    kind: "synthetic-sandbox",
    synthetic: true,
    platforms: Object.freeze(["Windows"]),
    configSchemaVersion: "4.2.0",
    adapterId: "adapter.synthetic.winforms.v1",
    allowAutoDeploy: false,
  }),
]);

export function createUniversalProjectRegistry(extraSyntheticProjects = []) {
  const projects = new Map();
  for (const p of SYNTHETIC_PROJECTS) projects.set(p.id, p);
  for (const p of extraSyntheticProjects) {
    if (!p || typeof p.id !== "string" || p.synthetic !== true) {
      throw new Error("RC04_SANDBOX_ONLY: Dodatni projekti morajo biti označeni kot synthetic: true.");
    }
    projects.set(p.id, Object.freeze({ ...p, allowAutoDeploy: false }));
  }

  return Object.freeze({
    list: () => [...projects.values()],
    get: (id) => projects.get(id) ?? null,
    isPlatformSupported(projectId, platform) {
      const p = projects.get(projectId);
      if (!p || !SUPPORTED_PLATFORMS.includes(platform)) return false;
      return p.platforms.includes(platform);
    },
    buildIsolatedProfileKey(projectId, platform, tenantId, userId) {
      const p = projects.get(projectId);
      if (!p) throw new Error(`UNKNOWN_PROJECT: '${projectId}'`);
      if (!p.platforms.includes(platform)) throw new Error(`UNSUPPORTED_PLATFORM: '${platform}' za '${projectId}'`);
      const enc = (v) => encodeURIComponent(String(v).trim());
      return `uvd:rc04:p-${enc(projectId)}:t-${enc(platform)}:c-${enc(tenantId)}:u-${enc(userId)}`;
    },
  });
}
