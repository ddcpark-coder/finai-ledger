const { test, expect } = require("@playwright/test");

test("VD-SP01.3 consolidated studio scenario with screenshots", async ({ page }) => {
  await page.goto("/uvd/");

  // 1. Confirm synthetic/demo badge and valid schema indicator
  await expect(page.getByText("DEMO / SINTETIČNI PODATKI")).toBeVisible();
  await expect(page.getByText("Shema veljavna")).toBeVisible();

  // Screenshot 1: desktop dark theme (initial 3x2)
  await page.screenshot({ path: "test-results/uvd-desktop-dark.png", fullPage: true });

  // 2. Try duplicating on full 3x2 grid -> must reject and preserve state
  await page.locator('[data-uvd-node-id="widget-kpi-1"]').click();
  await page.getByRole("button", { name: "Podvoji komponento" }).click();
  await expect(page.getByText("Ni prostega neprekrivajočega polja")).toBeVisible();
  await expect(page.locator('[data-uvd-node-id]')).toHaveCount(5);

  // 3. Resize grid 3x2 -> 4x3
  const colsInput = page.locator("#uvd-cols");
  const rowsInput = page.locator("#uvd-rows");
  await colsInput.fill("4");
  await rowsInput.fill("3");

  // 4. Select empty cell (3,0) and add KPI widget from palette
  await page.locator('[data-uvd-empty-cell="3,0"]').click();
  await page.locator('[data-uvd-palette-add="uvd.kpi"]').click();
  await expect(page.locator('[data-uvd-node-id]')).toHaveCount(6);

  // 5. Switch table data source invoices -> partners -> invoices
  await page.locator('[data-uvd-node-id="widget-invoices"]').click();
  await page.locator("#uvd-insp-ds").selectOption("finai.demo.partners");
  await expect(page.locator('[data-uvd-node-id="widget-invoices"]')).toContainText("PAR-001");
  await page.locator("#uvd-insp-ds").selectOption("finai.demo.invoices");
  await expect(page.locator('[data-uvd-node-id="widget-invoices"]')).toContainText("RAC-2026-");

  // 6. Change invoice limit 10 -> 25 and add DDV column
  const limitInput = page.locator("#uvd-insp-limit");
  await limitInput.fill("25");
  await expect(page.locator('[data-uvd-node-id="widget-invoices"] tbody tr')).toHaveCount(25);
  const vatCheckbox = page.locator(".uvd-inspector label", { hasText: "DDV" }).locator('input[type="checkbox"]');
  await vatCheckbox.check();
  await expect(page.locator('[data-uvd-node-id="widget-invoices"] thead th', { hasText: "DDV" })).toBeVisible();

  // 7. Visual edit: switch chart to line & set accent on chart
  await page.locator('[data-uvd-node-id="widget-cashflow"]').click();
  await page.locator("#uvd-insp-chart-type").selectOption("line");
  await expect(page.locator('[data-uvd-chart-type="line"]')).toBeVisible();
  await page.locator("#uvd-insp-accent").selectOption("violet");

  // 8. Test Undo / Redo on accent
  await page.getByRole("button", { name: "Razveljavi" }).click();
  await expect(page.locator("#uvd-insp-accent")).toHaveValue("none");
  await page.getByRole("button", { name: "Ponovi" }).click();
  await expect(page.locator("#uvd-insp-accent")).toHaveValue("violet");

  // 9. Switch to light theme & capture Screenshot 2
  await page.getByRole("button", { name: "Svetla" }).click();
  await page.screenshot({ path: "test-results/uvd-desktop-light.png", fullPage: true });

  // 10. Save locally and reload
  await page.getByRole("button", { name: "Shrani" }).click();
  await expect(page.getByText("Konfiguracija shranjena lokalno.")).toBeVisible();
  await page.reload();

  await expect(page.locator("#uvd-cols")).toHaveValue("4");
  await expect(page.locator("#uvd-rows")).toHaveValue("3");
  await expect(page.locator('[data-uvd-node-id="widget-invoices"] tbody tr')).toHaveCount(25);
  await expect(page.locator('[data-uvd-node-id="widget-invoices"] thead th', { hasText: "DDV" })).toBeVisible();
  await expect(page.locator('[data-uvd-chart-type="line"]')).toBeVisible();
  await expect(page.locator('[data-uvd-theme="light"]')).toBeVisible();

  // 11. Mobile preview screenshot
  await page.getByRole("button", { name: "Mobilno" }).click();
  await page.screenshot({ path: "test-results/uvd-mobile-preview.png", fullPage: true });
});
