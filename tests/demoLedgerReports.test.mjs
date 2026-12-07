import test from "node:test";
import assert from "node:assert/strict";
import {demoLedgerReport,ledgerDemoCsv} from "../app/accounting/demoLedgerReports.mjs";
test("February reports reconcile opening, turnover and ending balances",()=>{
 const r=demoLedgerReport("feb");
 assert.deepEqual(Object.values(r.totals),[100000,100000,18300,18300,118300,118300]);
 assert.equal(r.income.periodProfit,5000);
 assert.equal(r.balanceSheet.assets,113300);
 assert.equal(r.balanceSheet.liabilities,8300);
 assert.equal(r.balanceSheet.equityIncludingProfit,105000);
 assert.equal(r.accounts.find(a=>a.code==="1000").card[0].runningNetCents,112200);
 assert.equal(r.officialStatements,false);
});
test("March reversal keeps earlier turnover and yields year-to-date loss",()=>{
 const r=demoLedgerReport("mar");
 assert.equal(r.totals.periodDebitCents,12200);
 assert.equal(r.income.periodProfit,-10000);
 assert.equal(r.income.ytdProfit,-5000);
 assert.equal(r.balanceSheet.assets,101100);
 assert.equal(r.balanceSheet.liabilities,6100);
 assert.equal(r.balanceSheet.equityIncludingProfit,95000);
 assert.equal(demoLedgerReport("q1").income.periodProfit,-5000);
 assert.equal(demoLedgerReport("feb").income.periodProfit,5000);
 assert.throws(()=>demoLedgerReport("unknown"));
});
test("CSV has clear demo marker and exact totals",()=>{
 const csv=ledgerDemoCsv("feb");
 assert.match(csv,/^FINAI DEMO - NI URADNI IZKAZ;/);
 assert.match(csv,/SKUPAJ;Kontrolna vsota;1000,00;1000,00;183,00;183,00;1183,00;1183,00/);
 assert.equal(csv.trim().split("\r\n").length,10);
});
