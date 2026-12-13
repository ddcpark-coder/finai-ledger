import test from "node:test";
import assert from "node:assert/strict";
import {readFileSync} from "node:fs";
import {reviewProductionCase} from "../app/documents/offlineProductionReview.mjs";
const f=JSON.parse(readFileSync(new URL("./fixtures/r82-production-review.json",import.meta.url),"utf8"));
test("offline production and compensation use shared cent-exact fixture",()=>{
 const a=reviewProductionCase(f),b=reviewProductionCase(f,true);
 assert.equal(a.originalDebitCents,30200);assert.equal(a.outputCents,15100);
 assert.deepEqual(a.positions.map(x=>x.remainingPieces),[2,3]);assert.equal(a.finishedPieces,3);
 assert.deepEqual(b.positions.map(x=>x.remainingPieces),[10,5]);assert.equal(b.finishedPieces,0);
 assert.equal(b.compensationDebitCents,30200);assert.deepEqual(b.rows.map(x=>x.netCents),[0,0,0,0,0]);
 assert.equal(b.postingAllowed,false);assert.equal(b.stockChanged,false);
 for(const bad of [{syntheticOnly:false},{goodPieces:4},{expectedJournalCents:1},{materials:[{...f.materials[0],consumedPieces:11}]}])
  assert.throws(()=>reviewProductionCase({...f,...bad}));
});
