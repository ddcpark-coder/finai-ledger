const { test, expect } = require("@playwright/test");

test("VD-SP03 consolidated designer flow and screenshots", async ({ page }) => {
  await page.goto("/uvd/designer/");

  await expect(page.getByText("DEMO / SINTETIČNI PODATKI")).toBeVisible();
  await expect(page.locator('[data-uvd-sp03-container="flex"]')).toBeVisible();

  // Screenshot 1: extended containers (flex) dark theme
  await page.screenshot({ path: "test-results/uvd-sp03-dark.png", fullPage: true });

  // Switch to tabs and bounded-absolute
  await page.locator('[data-uvd-select-container="tabs"]').click();
  await expect(page.locator('[data-uvd-sp03-container="tabs"]')).toBeVisible();
  await page.locator('[data-uvd-select-container="bounded-absolute"]').click();
  await expect(page.locator('[data-uvd-sp03-container="bounded-absolute"]')).toBeVisible();

  // Open Command Palette via Ctrl+K and jump to Analyst Mode
  await page.locator('[data-uvd-cmd-open]').click();
  await expect(page.locator('[data-uvd-cmd-palette]')).toBeVisible();
  await page.locator('[data-uvd-cmd-palette]').getByRole("button", { name: "Odpri Analyst način", exact: true }).click();
  await expect(page.locator('[data-uvd-analyst-view]')).toBeVisible();

  // Run Discovery Engine & verify safe proposal + rejected script manifest
  await page.locator('[data-uvd-sp03-tab="discovery"]').click();
  await expect(page.locator('[data-uvd-discovery-view]')).toContainText("web.kpi.margin");
  await expect(page.locator('[data-uvd-discovery-view]')).toContainText("FORBIDDEN_EXECUTABLE_FIELD");

  // Open Visual Diff & toggle light theme
  await page.locator('[data-uvd-sp03-tab="diff"]').click();
  await expect(page.locator('[data-uvd-diff-view]')).toContainText("$.root.gridConfig.cols");
  await page.getByRole("button", { name: "Svetla" }).click();
  await page.screenshot({ path: "test-results/uvd-sp03-light.png", fullPage: true });
});
