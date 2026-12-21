const { test, expect } = require("@playwright/test");

test("VD-SP01 consolidated studio flow: 3x2 -> 4x3, invoices limit 10 -> 25, add column, save, reload", async ({ page }) => {
  await page.goto("/uvd/");

  // Confirm synthetic/demo badge and valid schema indicator
  await expect(page.getByText("DEMO / SINTETIČNI PODATKI")).toBeVisible();
  await expect(page.getByText("Shema veljavna")).toBeVisible();

  // Resize grid 3x2 -> 4x3
  const colsInput = page.locator("#uvd-cols");
  const rowsInput = page.locator("#uvd-rows");
  await expect(colsInput).toHaveValue("3");
  await expect(rowsInput).toHaveValue("2");
  await colsInput.fill("4");
  await rowsInput.fill("3");

  // Select invoices table widget
  await page.locator('[data-uvd-node-id="widget-invoices"]').click();

  // Change record limit 10 -> 25
  const limitInput = page.locator("#uvd-insp-limit");
  await expect(limitInput).toHaveValue("10");
  await limitInput.fill("25");
  await expect(page.locator('[data-uvd-node-id="widget-invoices"] tbody tr')).toHaveCount(25);

  // Add DDV ('vat') column via inspector checkbox
  const vatCheckbox = page.locator(".uvd-inspector label", { hasText: "DDV" }).locator('input[type="checkbox"]');
  await vatCheckbox.check();
  await expect(page.locator('[data-uvd-node-id="widget-invoices"] thead th', { hasText: "DDV" })).toBeVisible();

  // Save locally
  await page.getByRole("button", { name: "Shrani" }).click();
  await expect(page.getByText("Konfiguracija shranjena lokalno.")).toBeVisible();

  // Reload page and confirm persistence
  await page.reload();
  await expect(page.locator("#uvd-cols")).toHaveValue("4");
  await expect(page.locator("#uvd-rows")).toHaveValue("3");
  await expect(page.locator('[data-uvd-node-id="widget-invoices"] tbody tr')).toHaveCount(25);
  await expect(page.locator('[data-uvd-node-id="widget-invoices"] thead th', { hasText: "DDV" })).toBeVisible();
});
