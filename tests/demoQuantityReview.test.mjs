import test from "node:test";
import assert from "node:assert/strict";
import {proposeQuantities,approveQuantities,readQuantity} from "../app/documents/demoQuantityReview.mjs";
import {scans} from "../app/documents/demoQuantityScans.mjs";

test("fixed scan recognition and explicit review for all demo tenants",()=>{
 for(const [id,values] of [[1,[2,5]],[2,[1]],[3,[2]]]){
  const proposal=proposeQuantities(id);
  assert.deepEqual(proposal.quantities,values);
  assert.equal(approveQuantities(proposal,id,true).reviewed,true);
  assert.equal(proposal.reviewed,undefined);
  assert.throws(()=>approveQuantities({...proposal,units:["m²","kos"]},id,true));
  assert.throws(()=>approveQuantities(proposal,id,false));
  assert.throws(()=>approveQuantities(proposal,id%3+1,true));
  assert.throws(()=>approveQuantities({...proposal,quantities:[99]},id,true));
  assert.throws(()=>approveQuantities({...proposal,documentId:"other"},id,true));
 }
});
test("reject malformed and blank scans, tolerate one stray pixel",()=>{
 assert.throws(()=>readQuantity(["001"]));
 assert.throws(()=>readQuantity(Array(24).fill("0".repeat(48))));
 const rows=scans[1][1].slice();
 rows[0]="1"+rows[0].slice(1);
 assert.equal(readQuantity(rows),5);
});

import {reviewedQuantity} from "../app/documents/demoQuantityReview.mjs";
test("review converts area exactly and cannot change signed quantities",()=>{
 const proposal=proposeQuantities(1);
 assert.equal(reviewedQuantity("0,0123","m²","m²"),reviewedQuantity("123","cm²","m²"));
 for(const input of ["1.00001","-1","1e4","",0])assert.throws(()=>reviewedQuantity(input,"m²","m²"));
 assert.throws(()=>reviewedQuantity("1.2","kos","kos"));
 assert.throws(()=>reviewedQuantity("1","kos","m²"));
 proposal.quantities[1]=reviewedQuantity("49999","cm²","m²");
 assert.throws(()=>approveQuantities(proposal,1,true));
 proposal.quantities[1]=reviewedQuantity("50000","cm²","m²");
 assert.equal(approveQuantities(proposal,1,true).reviewed,true);
});
