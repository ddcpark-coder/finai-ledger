// VD-SP03 extended container policy and safe geometry adapters:
// flex, split, dock, tabs, bounded-absolute (plus grid & stack from VD-SP01).

export const SP03_CONTAINER_TYPES = Object.freeze([
  "grid",
  "stack",
  "flex",
  "split",
  "dock",
  "tabs",
  "bounded-absolute",
]);

export const SP03_POLICY_OVERRIDE = Object.freeze({
  supportedContainerTypesInSp01: SP03_CONTAINER_TYPES,
});

export function clampBoundedAbsolute(geom, bounds = { width: 960, height: 540 }) {
  const w = Math.max(80, Math.min(bounds.width, Math.trunc(geom?.w ?? 240)));
  const h = Math.max(60, Math.min(bounds.height, Math.trunc(geom?.h ?? 140)));
  const x = Math.max(0, Math.min(bounds.width - w, Math.trunc(geom?.x ?? 0)));
  const y = Math.max(0, Math.min(bounds.height - h, Math.trunc(geom?.y ?? 0)));
  return { x, y, w, h };
}

export function createSampleSp03Containers() {
  return {
    flex: {
      id: "sp03-flex-demo",
      type: "flex",
      label: "Flex vrstica",
      direction: "horizontal",
      children: [
        { id: "flex-a", type: "widget", label: "Povzetek A", componentId: "uvd.summary", props: { value: "42", subtitle: "Aktivni (demo)" } },
        { id: "flex-b", type: "widget", label: "Povzetek B", componentId: "uvd.summary", props: { value: "12", subtitle: "V pregledu (demo)" } },
      ],
    },
    split: {
      id: "sp03-split-demo",
      type: "split",
      label: "Split pogled",
      direction: "horizontal",
      children: [
        { id: "split-left", type: "widget", label: "Seznam", componentId: "uvd.badge", props: { text: "Levi panel (demo)", tone: "ok" } },
        { id: "split-right", type: "widget", label: "Podrobnosti", componentId: "uvd.badge", props: { text: "Desni panel (demo)", tone: "info" } },
      ],
    },
    dock: {
      id: "sp03-dock-demo",
      type: "dock",
      label: "Dock postavitev",
      children: [
        { id: "dock-top", type: "widget", label: "Zgoraj", componentId: "uvd.badge", props: { text: "Orodna vrstica (demo)", tone: "accent" } },
        { id: "dock-main", type: "widget", label: "Osrednji del", componentId: "uvd.summary", props: { value: "148.240 €", subtitle: "Skupni prihodki (demo)" } },
      ],
    },
    tabs: {
      id: "sp03-tabs-demo",
      type: "tabs",
      label: "Zavihki",
      children: [
        { id: "tab-overview", type: "widget", label: "Pregled", componentId: "uvd.summary", props: { value: "35", subtitle: "Sintetičnih računov" } },
        { id: "tab-partners", type: "widget", label: "Partnerji", componentId: "uvd.summary", props: { value: "12", subtitle: "Sintetičnih partnerjev" } },
      ],
    },
    "bounded-absolute": {
      id: "sp03-abs-demo",
      type: "bounded-absolute",
      label: "Omejeno absolutno platno",
      children: [
        { id: "abs-1", type: "widget", label: "Kartica 1", componentId: "uvd.summary", geometry: { x: 16, y: 16, w: 220, h: 110 }, props: { value: "A", subtitle: "x:16 y:16" } },
        { id: "abs-2", type: "widget", label: "Kartica 2", componentId: "uvd.summary", geometry: { x: 260, y: 40, w: 220, h: 110 }, props: { value: "B", subtitle: "x:260 y:40" } },
      ],
    },
  };
}
