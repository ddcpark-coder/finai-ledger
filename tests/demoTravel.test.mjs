import test from "node:test";
import assert from "node:assert/strict";
import {INITIAL_TRIP,travelPreview,travelTransition} from "../app/accounting/demoTravel.mjs";
import {normalizeContextRoute} from "../app/modules/contextRoute.mjs";
test("travel figures agree with QA scenario and excess advance",()=>{
 const r=travelPreview(INITIAL_TRIP);
 assert.equal(r.totalCents,20500);assert.equal(r.payableCents,10500);assert.equal(r.withinBudget,true);
 const refund=travelPreview({...INITIAL_TRIP,distanceMeters:0,days:1,extraCents:0});
 assert.equal(refund.refundDueCents,8000);assert.equal(refund.payableCents,0);
 assert.equal(travelPreview({...INITIAL_TRIP,extraCents:6501}).withinBudget,false);
 assert.throws(()=>travelPreview({...INITIAL_TRIP,days:0}));
});
test("local workflow cannot skip stages or submit rejected orders",()=>{
 let s="draft";
 for(const a of ["request","approve","submit","approveClaim","matchJournal","matchSettlement"])s=travelTransition(s,a,INITIAL_TRIP);
 assert.equal(s,"settlementMatched");
 assert.throws(()=>travelTransition("draft","submit",INITIAL_TRIP));
 assert.throws(()=>travelTransition("rejected","submit",INITIAL_TRIP));
 assert.throws(()=>travelTransition("draft","request",{...INITIAL_TRIP,budgetCents:0}));
 assert.equal(normalizeContextRoute({module:"accounting",view:"Potni nalogi",subview:"Poravnave"}).subview,"Poravnave");
});
