import test from "node:test";
import assert from "node:assert/strict";
import {assetDemo,depreciationSchedule} from "../app/accounting/demoFixedAssets.mjs";
import {normalizeContextRoute} from "../app/modules/contextRoute.mjs";
test("asset navigation and exact depreciation rounding",()=>{
 assert.equal(normalizeContextRoute({module:"accounting",view:"Osnovna sredstva",subview:"Inventura"}).subview,"Inventura");
 assert.deepEqual(depreciationSchedule(10000,0,3).map(x=>x.amountCents),[3333,3334,3333]);
 assert.equal(assetDemo().bookValueCents,7000);
 assert.throws(()=>depreciationSchedule(10000,10000,3));
});
test("disposed asset stops depreciation and leaves active inventory",()=>{
 const r=assetDemo({disposition:"sale"});
 assert.equal(r.disposal.gainLossCents,1000);
 assert.equal(r.bookValueCents,0);
 assert.deepEqual(r.schedule.map(x=>x.state),["posted","cancelled","cancelled"]);
 assert.deepEqual(r.inventory.unregisteredObservations,["SYN-FA-1"]);
 assert.equal(assetDemo({disposition:"writeoff"}).disposal.gainLossCents,-7000);
 assert.deepEqual(assetDemo({observed:["SYN-FA-99"]}).inventory.missing,["SYN-FA-1"]);
 assert.throws(()=>assetDemo({observed:["SYN-FA-1","SYN-FA-1"]}));
});
