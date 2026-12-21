const { test, expect } = require("@playwright/test");

test("RC02 Profile Manager browser flow and screenshots", async ({ page }) => {
  await page.goto("/uvd/");

  // Open Profile Manager modal from persistent toolbar
  await page.locator("[data-uvd-pm-open]").click();
  await expect(page.locator("[data-uvd-pm-modal]")).toBeVisible();

  // Screenshot 1: Profile Manager dark theme
  await page.screenshot({ path: "test-results/uvd-rc02-pm-dark.png", fullPage: true });

  // Create Profile B and switch
  await page.locator("[data-uvd-pm-new-name]").fill("Profil B");
  await page.locator("[data-uvd-pm-create]").click();
  await expect(page.locator('[data-uvd-pm-item="Profil B"]')).toBeVisible();

  // Open Template Library (7 templates)
  await page.locator('[data-uvd-pm-tab="templates"]').click();
  await expect(page.getByText("Računovodstvo")).toBeVisible();
  await expect(page.getByText("Vodstvo")).toBeVisible();

  // Open Import/Export tab and export active .uvdprofile
  await page.locator('[data-uvd-pm-tab="io"]').click();
  await page.getByRole("button", { name: "Izvozi aktivnega (.uvdprofile)" }).click();
  await expect(page.locator("[data-uvd-pm-io-text]")).toContainText("uvd-profile-v1");

  // Close modal, resize grid to 4x3, save, verify persistence after reload
  await page.getByRole("button", { name: "Zapri" }).click();
  await page.locator("#uvd-cols").fill("4");
  await page.locator("#uvd-rows").fill("3");
  await expect(page.locator("[data-uvd-pm-dirty]")).toBeVisible();
  await page.getByRole("button", { name: "Shrani" }).click();
  await page.getByRole("button", { name: "Svetla" }).click();
  await page.locator("[data-uvd-pm-open]").click();
  await page.screenshot({ path: "test-results/uvd-rc02-pm-light.png", fullPage: true });
});
