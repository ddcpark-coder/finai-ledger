import test from "node:test";
import assert from "node:assert/strict";
import {initialPayroll,payrollPreview,payrollTransition} from "../app/accounting/demoPayroll.mjs";
import {normalizeContextRoute} from "../app/modules/contextRoute.mjs";
test("synthetic November calendar and exact gross",()=>{
 const p=initialPayroll();const r=payrollPreview(p);
 assert.equal(r.totals.scheduledMinutes,21*480);assert.equal(r.grossCents,168000);
 const d=p.days.find(v=>v.scheduledMinutes===480);d.regularMinutes=360;d.paidAbsenceMinutes=60;d.unpaidAbsenceMinutes=60;d.overtimeMinutes=90;
 const updated=payrollPreview(p);assert.equal(updated.baseCents,167000);assert.equal(updated.overtimeCents,2250);assert.equal(updated.grossCents,169250);
 assert.equal(updated.paymentAllowed,false);assert.equal(updated.postingAllowed,false);
});
test("reject incomplete, duplicate, inconsistent and invalid rate data",()=>{
 const p=initialPayroll();
 assert.throws(()=>payrollPreview({...p,days:p.days.slice(1)}));
 assert.throws(()=>payrollPreview({...p,days:[p.days[1],...p.days.slice(1)]}));
 assert.throws(()=>payrollPreview({...p,hourlyCents:0}));
 assert.throws(()=>payrollPreview({...p,overtimeFactorBps:30001}));
 p.days[0].regularMinutes=1;assert.throws(()=>payrollPreview(p));
});
test("workflow requires source, submission and approval before match",()=>{
 const p=initialPayroll();let s="draft";
 for(const action of ["registerSource","submit","approve","match"])s=payrollTransition(s,action,p);
 assert.equal(s,"matched");
 assert.throws(()=>payrollTransition("draft","submit",p));
 assert.throws(()=>payrollTransition("submitted","match",p));
 assert.throws(()=>payrollTransition("rejected","approve",p));
 assert.equal(payrollTransition("submitted","reject",p),"rejected");
 assert.equal(normalizeContextRoute({module:"accounting",view:"Kadri in plače",subview:"Odsotnosti"}).subview,"Odsotnosti");
});
