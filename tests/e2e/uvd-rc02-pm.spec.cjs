const { test, expect } = require("@playwright/test");

test("RC02 Profile Manager browser flow and screenshots", async ({ page }) => {
  await page.goto("/uvd/");

  const modal = page.locator("[data-uvd-pm-modal]");

  // Open Profile Manager modal from persistent toolbar
  await page.locator("[data-uvd-pm-open]").click();
  await expect(modal).toBeVisible();

  // Screenshot 1: Profile Manager dark theme
  await page.screenshot({ path: "test-results/uvd-rc02-pm-dark.png", fullPage: true });

  // Create Profile B and switch
  await modal.locator("[data-uvd-pm-new-name]").fill("Profil B");
  await modal.locator("[data-uvd-pm-create]").click();
  await expect(modal.locator('[data-uvd-pm-item="Profil B"]')).toBeVisible();

  // Open Template Library (7 templates) — exact match avoids "Računovodstvo" matching "Vodstvo"
  await modal.locator('[data-uvd-pm-tab="templates"]').click();
  await expect(modal.getByText("Računovodstvo", { exact: true })).toBeVisible();
  await expect(modal.getByText("Vodstvo", { exact: true })).toBeVisible();

  // Open Import/Export tab and export active .uvdprofile
  await modal.locator('[data-uvd-pm-tab="io"]').click();
  await modal.getByRole("button", { name: "Izvozi aktivnega (.uvdprofile)", exact: true }).click();
  await expect(modal.locator("[data-uvd-pm-io-text]")).toContainText("uvd-profile-v1");

  // Close modal, resize grid to 4x3, save, switch theme & capture screenshot 2
  await modal.getByRole("button", { name: "Zapri", exact: true }).click();
  await page.locator("#uvd-cols").fill("4");
  await page.locator("#uvd-rows").fill("3");
  await expect(page.locator("[data-uvd-pm-dirty]")).toBeVisible();
  await page.getByRole("button", { name: "Shrani", exact: true }).click();
  await expect(page.locator("[data-uvd-pm-dirty]")).toBeHidden();

  await page.getByRole("button", { name: "Svetla", exact: true }).click();
  await page.locator("[data-uvd-pm-open]").click();
  await expect(modal).toBeVisible();
  await page.screenshot({ path: "test-results/uvd-rc02-pm-light.png", fullPage: true });

  // Reload page and confirm Profile B and 4x3 layout persist after restart
  await page.reload();
  await expect(page.locator("#uvd-cols")).toHaveValue("4");
  await expect(page.locator("#uvd-rows")).toHaveValue("3");
  await page.locator("[data-uvd-pm-open]").click();
  await expect(modal.locator('[data-uvd-pm-item="Profil B"]')).toBeVisible();
});
