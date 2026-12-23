// UVD V4.2 RC04 (SEC14–SEC16) — Universal Project Registry & Isolation Engine.
// Uses STRICTLY synthetic project definitions. NEVER accesses external repositories or infra.
// Guarantees immutability, reserved-ID protection (finai-ledger), and strict identifier validation.

export const RC04_SCHEMA_VERSION = "4.2.0-rc04";
export const SUPPORTED_PLATFORMS = Object.freeze(["WEB", "Windows", "Mobile"]);
export const RESERVED_PROJECT_IDS = Object.freeze(["finai-ledger"]);
export const PROJECT_ID_RE = /^[a-z0-9][a-z0-9-]{2,48}$/;
const CONTROL_CHAR_RE = /[\x00-\x1f\x7f]/;

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

export function assertValidProjectId(id) {
  if (typeof id !== "string") throw new Error("INVALID_PROJECT_ID: identifikator mora biti niz.");
  const trimmed = id.trim();
  if (!PROJECT_ID_RE.test(trimmed)) {
    throw new Error(`INVALID_PROJECT_ID: '${id}' ne ustreza vzorcu ${PROJECT_ID_RE}.`);
  }
  return trimmed;
}

export function assertValidIdentitySegment(value, label) {
  if (typeof value !== "string") throw new Error(`INVALID_${label.toUpperCase()}: mora biti niz.`);
  const trimmed = value.trim();
  if (trimmed.length === 0 || trimmed.length > 128 || CONTROL_CHAR_RE.test(trimmed)) {
    throw new Error(`INVALID_${label.toUpperCase()}: neveljavna dolžina ali kontrolni znaki.`);
  }
  return trimmed;
}

export function assertValidPlatforms(platforms) {
  if (!Array.isArray(platforms) || platforms.length === 0) {
    throw new Error("NO_VALID_PLATFORMS: podana mora biti vsaj ena veljavna platforma.");
  }
  const unique = [];
  for (const p of platforms) {
    if (typeof p !== "string" || !SUPPORTED_PLATFORMS.includes(p)) {
      throw new Error(`INVALID_PLATFORM: '${String(p)}' ni podprta platforma.`);
    }
    if (!unique.includes(p)) unique.push(p);
  }
  return Object.freeze(unique);
}

const SYNTHETIC_PROJECTS = deepFreeze([
  {
    id: "finai-ledger",
    name: "FinAI / e-integrator.si",
    kind: "production-target",
    synthetic: false,
    platforms: ["WEB", "Windows", "Mobile"],
    configSchemaVersion: "4.1.0",
    adapterId: "adapter.finai.v1",
    allowAutoDeploy: false,
  },
  {
    id: "synthetic-crm-demo",
    name: "Synthetic CRM (test profile)",
    kind: "synthetic-sandbox",
    synthetic: true,
    platforms: ["WEB", "Mobile"],
    configSchemaVersion: "4.2.0",
    adapterId: "adapter.synthetic.web.v1",
    allowAutoDeploy: false,
  },
  {
    id: "synthetic-erp-win",
    name: "Synthetic Desktop ERP (test profile)",
    kind: "synthetic-sandbox",
    synthetic: true,
    platforms: ["Windows"],
    configSchemaVersion: "4.2.0",
    adapterId: "adapter.synthetic.winforms.v1",
    allowAutoDeploy: false,
  },
]);

export function createUniversalProjectRegistry(extraSyntheticProjects = []) {
  const projects = new Map();
  for (const p of SYNTHETIC_PROJECTS) projects.set(p.id, p);

  for (const raw of extraSyntheticProjects) {
    if (!raw || typeof raw !== "object" || raw.synthetic !== true) {
      throw new Error("RC04_SANDBOX_ONLY: Dodatni projekti morajo biti označeni kot synthetic: true.");
    }
    const cleanId = assertValidProjectId(raw.id);
    if (RESERVED_PROJECT_IDS.includes(cleanId) || projects.has(cleanId)) {
      throw new Error(`PROJECT_ID_PROTECTED: '${cleanId}' je rezerviran ali že registriran.`);
    }
    const validPlatforms = assertValidPlatforms(raw.platforms);
    projects.set(
      cleanId,
      deepFreeze({
        id: cleanId,
        name: typeof raw.name === "string" && raw.name.trim().length > 0 ? raw.name.trim().slice(0, 64) : cleanId,
        kind: "synthetic-sandbox",
        synthetic: true,
        platforms: [...validPlatforms],
        configSchemaVersion: typeof raw.configSchemaVersion === "string" ? raw.configSchemaVersion : "4.2.0",
        adapterId: typeof raw.adapterId === "string" ? raw.adapterId : "adapter.synthetic.web.v1",
        allowAutoDeploy: false,
        ...(raw.createdAt ? { createdAt: raw.createdAt } : {}),
      })
    );
  }

  return Object.freeze({
    list: () => Object.freeze([...projects.values()]),
    get: (id) => (typeof id === "string" ? projects.get(id.trim().toLowerCase()) ?? null : null),
    isReserved: (id) => typeof id === "string" && RESERVED_PROJECT_IDS.includes(id.trim().toLowerCase()),
    isPlatformSupported(projectId, platform) {
      const p = this.get(projectId);
      if (!p || !SUPPORTED_PLATFORMS.includes(platform)) return false;
      return p.platforms.includes(platform);
    },
    buildIsolatedProfileKey(projectId, platform, tenantId, userId) {
      const cleanProject = assertValidProjectId(projectId);
      const p = projects.get(cleanProject);
      if (!p) throw new Error(`UNKNOWN_PROJECT: '${cleanProject}'`);
      if (!SUPPORTED_PLATFORMS.includes(platform) || !p.platforms.includes(platform)) {
        throw new Error(`UNSUPPORTED_PLATFORM: '${String(platform)}' za '${cleanProject}'`);
      }
      const cleanTenant = assertValidIdentitySegment(tenantId, "tenantId");
      const cleanUser = assertValidIdentitySegment(userId, "userId");
      const enc = (v) => encodeURIComponent(v);
      return `uvd:rc04:p-${enc(cleanProject)}:t-${enc(cleanTenant)}:c-${enc(platform)}:u-${enc(cleanUser)}`;
    },
  });
}
