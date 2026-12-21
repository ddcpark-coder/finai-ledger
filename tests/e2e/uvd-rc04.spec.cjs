const { test, expect } = require("@playwright/test");

test("RC04 Universal Project Manager browser flow and screenshots", async ({ page }) => {
  await page.goto("/uvd/projects/");
  await expect(page.getByRole("heading", { name: "FinAI UVD RC04 — Universal Project Manager" })).toBeVisible();

  // Register a new synthetic project
  await page.locator("[data-uvd-rc04-new-id]").fill("synthetic-qa-app");
  await page.locator("[data-uvd-rc04-new-name]").fill("QA Sintetični");
  await page.locator("[data-uvd-rc04-register]").click();
  await expect(page.locator('[data-uvd-project-item="synthetic-qa-app"]')).toBeVisible();

  // Run read-only React/TS discovery and contract proposal
  await page.locator("[data-uvd-rc04-analyze]").click();
  await expect(page.locator("[data-uvd-rc04-proposals]")).toContainText("syn.orders.table");

  await page.screenshot({ path: "test-results/uvd-rc04-dark.png", fullPage: true });
  await page.getByRole("button", { name: "Svetla", exact: true }).click();
  await page.screenshot({ path: "test-results/uvd-rc04-light.png", fullPage: true });

  // Verify persistence after reload
  await page.reload();
  await expect(page.locator('[data-uvd-project-item="synthetic-qa-app"]')).toBeVisible();
});
