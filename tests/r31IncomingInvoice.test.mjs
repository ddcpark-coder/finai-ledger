import {test} from "node:test";
import assert from "node:assert/strict";
import {readFileSync} from "node:fs";
import {reviewSyntheticIncomingJournal} from "../app/incoming/syntheticInvoiceJournalReview.mjs";

const fixture=JSON.parse(readFileSync(new URL("./fixtures/r31-incoming-invoice.json",import.meta.url),"utf8"));
test("R3.1 synthetic browser preview matches shared amounts and remains non-posting",()=>{
  assert.equal(fixture.syntheticOnly,true);
  const invoice={demo:true,source:"manual",companyId:1,id:"PR-DEMO-1-0001",
    number:fixture.caseId,status:"Odobreno",approved:true,grossCents:fixture.grossCents,vat:"22 %"};
  const result=reviewSyntheticIncomingJournal(invoice,1,{account:"4100",confirmed:true});
  assert.equal(result.totalDebitCents,fixture.grossCents);
  assert.equal(result.totalCreditCents,fixture.grossCents);
  assert.deepEqual(result.lines.map(({accountCode,debitCents,creditCents})=>({accountCode,debitCents,creditCents})),fixture.lines);
  assert.equal(result.postingAllowed,false);
  assert.equal(result.serverVerified,false);
  assert.throws(()=>reviewSyntheticIncomingJournal(invoice,2,{account:"4100",confirmed:true}));
  assert.throws(()=>reviewSyntheticIncomingJournal(invoice,1,{account:"4100",confirmed:false}));
});
