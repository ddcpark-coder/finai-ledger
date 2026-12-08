import test from "node:test";
import assert from "node:assert/strict";
import {financeControl,cashCount,paymentControlCsv,INITIAL_COUNTS} from "../app/banking/demoFinanceControl.mjs";
test("synthetic forecast and payment reserve agree with backend QA fixture",()=>{
 const r=financeControl();
 assert.equal(r.closingCents,10000);
 assert.equal(r.paymentTotalCents,3000);
 assert.equal(r.bankAfterProposalsCents,7000);
 assert.deepEqual(r.reminders.map(x=>x.id),["SYN-OI-1"]);
 assert.equal(r.reminders[0].daysOverdue,16);
 assert.equal(financeControl({collection:50,reserve:8000}).closingCents,9000);
 assert.equal(financeControl({collection:100,reserve:8000}).paymentTotalCents,0);
 assert.equal(financeControl({horizon:90,collection:100}).closingCents,11000);
 assert.throws(()=>financeControl({reserve:-1}));
 assert.equal(r.paymentAllowed,false);
});
test("cash count matches, rejects invalid denominations and finds variance",()=>{
 const r=cashCount(INITIAL_COUNTS);
 assert.equal(r.closingCents,24500);
 assert.equal(r.differenceCents,0);
 assert.equal(cashCount({10000:2,2000:2,200:2}).differenceCents,-100);
 assert.throws(()=>cashCount({3:1}));
 assert.throws(()=>cashCount({100:-1}));
 assert.throws(()=>cashCount({100:1.5}));
});
test("CSV is clearly non-submittable and blocked when no payment is covered",()=>{
 const csv=paymentControlCsv({});
 assert.match(csv,/^FINAI DEMO - NOT FOR SUBMISSION/);
 assert.match(csv,/SYN-OI-3;SYN-PART-3;30.00/);
 assert.match(csv,/SKUPAJ;;30.00/);
 assert.throws(()=>paymentControlCsv({reserve:8000}));
});
