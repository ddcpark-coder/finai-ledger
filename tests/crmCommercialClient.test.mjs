import test from "node:test";
import assert from "node:assert/strict";
import {createCrmCommercialClient} from "../app/crm/crmCommercialClient.mjs";
const origin="http://localhost:3000",base=origin+"/api",snapshot="a".repeat(64);
const deal={companyId:1,id:"SYN-CRM-101",stage:"Ponudba",version:3};
const result={companyId:1,syntheticOnly:true,kind:"quote",documentId:12,snapshot,requiresApproval:true};
const payment={companyId:1,syntheticOnly:true,invoiceId:8,asOf:"2026-11-30",dealId:deal.id,quoteId:12,salesOrderId:3,deliveryId:4,status:"partial",grossCents:67100,allocatedCents:30000,remainingCents:37100,journalId:5,openItemId:6,paymentAllowed:false,postingAllowed:false,bankConfirmed:false,snapshot};
const response=data=>({ok:true,json:async()=>({data})});
test("local source-bound POST uses CSRF and no caller amounts",async()=>{
 const calls=[];const client=createCrmCommercialClient({origin,base,cookie:()=>"XSRF-TOKEN=abc%3D",fetcher:async(url,options)=>{calls.push({url,options});return response(result)}});
 assert.equal((await client.createQuote(1,deal,2,"2026-11-10","2026-11-30",220)).documentId,12);
 assert.equal(calls.length,2);
 assert.equal(calls[0].url,origin+"/sanctum/csrf-cookie");
 assert.equal(calls[1].options.headers["X-XSRF-TOKEN"],"abc=");
 assert.equal(calls[1].options.redirect,"error");
 assert.deepEqual(JSON.parse(calls[1].options.body),{dealId:deal.id,version:3,partnerId:2,date:"2026-11-10",until:"2026-11-30",taxPermille:220,confirmed:true});
 await assert.rejects(client.createQuote(2,deal,2,"2026-11-10","2026-11-30",220));
 await assert.rejects(client.createQuote(1,deal,2,"2026-02-30","2026-11-30",220));
 assert.equal(calls.length,2);
});
test("settlement checks tenant, identity, exact remaining amounts and no financial action",async()=>{
 let data=payment;const client=createCrmCommercialClient({origin,base,fetcher:async()=>response(data)});
 assert.equal((await client.settlement(1,8,"2026-11-30")).remainingCents,37100);
 for(const invalid of [{companyId:2},{invoiceId:9},{remainingCents:1},{bankConfirmed:true},{paymentAllowed:true},{status:"settled"},{journalId:null}]){
  data={...payment,...invalid};await assert.rejects(client.settlement(1,8,"2026-11-30"));
 }
 assert.throws(()=>createCrmCommercialClient({origin:"https://app.e-integrator.si",base:"https://app.e-integrator.si/api"}));
});
test("no retry on an ambiguous or rejected mutation",async()=>{
 let calls=0;const client=createCrmCommercialClient({origin,base,cookie:()=>"XSRF-TOKEN=abc",fetcher:async()=>++calls===1?response(null):({ok:false,status:409})});
 await assert.rejects(client.createQuote(1,deal,2,"2026-11-10","2026-11-30",220));
 assert.equal(calls,2);
});
