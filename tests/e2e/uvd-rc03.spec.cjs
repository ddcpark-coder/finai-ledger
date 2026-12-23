const { test, expect } = require("@playwright/test");

test("RC03 Implementation Center browser flow and screenshots", async ({ page }) => {
  await page.goto("/uvd/implementation/");

  // Verify heading and screen selector
  await expect(page.getByRole("heading", { name: "FinAI UVD RC03 — Implementation Center" })).toBeVisible();
  await page.locator("#ic-screen").selectOption("finai.screen.issued_invoices");

  // Activate Mode A (Personal)
  await page.locator('[data-uvd-im-mode="A"]').click();
  await page.locator("[data-uvd-im-apply]").click();
  await expect(page.locator("[data-uvd-im-status]")).toContainText("Osebni profil (A) aktiviran lokalno.");

  // Screenshot 1: Dark theme with history entry
  await page.screenshot({ path: "test-results/uvd-rc03-dark.png", fullPage: true });

  // Switch to Mode C (Development) and confirm honest blocked_no_scoped_token reporting
  await page.locator('[data-uvd-im-mode="C"]').click();
  await page.locator("[data-uvd-im-apply]").click();
  await expect(page.locator("[data-uvd-im-mode-c-info]")).toContainText("blocked_no_scoped_token");

  // Switch to Light theme and capture screenshot 2
  await page.getByRole("button", { name: "Svetla", exact: true }).click();
  await page.screenshot({ path: "test-results/uvd-rc03-light.png", fullPage: true });

  // Confirm history persists after reload
  await page.reload();
  await expect(page.getByText("impl-1", { exact: true })).toBeVisible();
});
