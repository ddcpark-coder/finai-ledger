import {test} from "node:test";
import assert from "node:assert/strict";
import {readFileSync} from "node:fs";

test("Issued invoice pilot exact routes and CSRF confirmation",async()=>{
  const old=process.env.NEXT_PUBLIC_FINAI_API_BASE_URL,oldFetch=globalThis.fetch;
  const oldDoc=Object.getOwnPropertyDescriptor(globalThis,"document");
  try{
    process.env.NEXT_PUBLIC_FINAI_API_BASE_URL="https://api.example.test/api";
    const source=readFileSync(new URL("../app/lib/authGateway.js",import.meta.url),"utf8");
    const api=await import("data:text/javascript;base64,"+Buffer.from(source).toString("base64"));
    const calls=[];
    globalThis.fetch=async(url,options)=>{calls.push({url,options});return {ok:true,status:200,json:async()=>({data:null})};};
    Object.defineProperty(globalThis,"document",{value:{cookie:"XSRF-TOKEN=synthetic-csrf"},configurable:true});
    const base="https://api.example.test/api/companies/3/demo/issued-invoices";
    await api.fetchIssuedPilot(3,"write");
    await api.fetchIssuedPilotDraft(3,42,"approve");
    assert.equal(calls[0].url,base+"?view=write");
    assert.equal(calls[1].url,base+"/42?view=approve");
    assert.equal(calls[1].options.cache,"no-store");
    assert.throws(()=>api.fetchIssuedPilot(3,"all"));
    assert.throws(()=>api.fetchIssuedPilotDraft(3,"42","write"));
    assert.throws(()=>api.confirmIssuedPilotAction(3,42,"send",null));
    assert.throws(()=>api.confirmIssuedPilotAction(3,42,"issue","bad"));
    assert.throws(()=>api.confirmIssuedPilotAction(3,42,"simulate_delivery","a".repeat(64)));
    for(const [method,path] of [["DELETE","/42"],["POST","/42/send"],["GET","/42"],["GET","?view=write&x=1"],["PUT","/42/action"]])
      await assert.rejects(api.authRequest(method,"/api/companies/3/demo/issued-invoices"+path,{}));
    assert.equal(calls.length,2);
    await api.createIssuedPilotDraft(3,{reference:"SYN-OUT-2"});
    await api.editIssuedPilotDraft(3,42,{snapshot:"a".repeat(64)});
    await api.confirmIssuedPilotAction(3,42,"approve","a".repeat(64));
    await api.confirmIssuedPilotAction(3,42,"simulate_delivery");
    assert.equal(calls[3].url,base);
    assert.equal(calls[5].url,base+"/42");
    assert.equal(calls[5].options.method,"PUT");
    assert.equal(calls[7].url,base+"/42/action");
    assert.equal(calls[7].options.headers["X-XSRF-TOKEN"],"synthetic-csrf");
    assert.deepEqual(JSON.parse(calls[7].options.body),{action:"approve",confirmed:true,snapshot:"a".repeat(64)});
    assert.deepEqual(JSON.parse(calls[9].options.body),{action:"simulate_delivery",confirmed:true});
    assert.equal(calls.length,10);
    assert.throws(()=>api.createIssuedPilotFromDelivery(3,"42","SYN-OUT-31","2026-11-12","2026-11-30"));
    assert.throws(()=>api.createIssuedPilotFromDelivery(3,42,"SYN-OUT-31","2026-11-30","2026-11-12"));
    await assert.rejects(api.authRequest("GET","/api/companies/3/demo/issued-invoices/from-delivery"));
    await api.createIssuedPilotFromDelivery(3,42,"SYN-OUT-31","2026-11-12","2026-11-30");
    assert.equal(calls[11].url,base+"/from-delivery");
    assert.equal(calls[11].options.method,"POST");
    assert.equal(calls[11].options.headers["X-XSRF-TOKEN"],"synthetic-csrf");
    assert.deepEqual(JSON.parse(calls[11].options.body),{deliveryId:42,reference:"SYN-OUT-31",issueDate:"2026-11-12",dueDate:"2026-11-30",confirmed:true});
    assert.equal(calls.length,12);
    const cb="https://api.example.test/api/companies/3/demo/commercial-documents";
    await api.fetchCommercialPilot(3,"proforma_invoice","approve");
    await api.fetchCommercialDetail(3,"quote",42,"write");
    assert.equal(calls[12].url,cb+"/proforma_invoice?view=approve");
    assert.equal(calls[13].url,cb+"/quote/42?view=write");
    assert.throws(()=>api.fetchCommercialPilot(3,"unknown","write"));
    assert.throws(()=>api.deriveCommercialDraft(3,"quote",42,"2026-11-12"));
    assert.throws(()=>api.saveCommercialDraft(3,"proforma_invoice",null,{}));
    assert.throws(()=>api.commercialAction(3,"proforma_invoice",42,"simulate_acceptance"));
    for(const [method,path] of [["DELETE","/quote/42"],["POST","/proforma_invoice"],["GET","/quote/42"],["POST","/quote/derive"],["PUT","/delivery_note/42"]])
      await assert.rejects(api.authRequest(method,"/api/companies/3/demo/commercial-documents"+path,{}));
    assert.equal(calls.length,14);
    await api.deriveCommercialDraft(3,"proforma_invoice",42,"2026-11-12");
    assert.equal(calls[15].url,cb+"/proforma_invoice/derive");
    assert.equal(calls[15].options.headers["X-XSRF-TOKEN"],"synthetic-csrf");
    assert.deepEqual(JSON.parse(calls[15].options.body),{sourceId:42,date:"2026-11-12",confirmed:true});
    await api.commercialAction(3,"proforma_invoice",43,"release","a".repeat(64));
    assert.equal(calls[17].url,cb+"/proforma_invoice/43/action");
    assert.deepEqual(JSON.parse(calls[17].options.body),{action:"release",snapshot:"a".repeat(64),confirmed:true});
    assert.equal(calls.length,18);
  }finally{
    globalThis.fetch=oldFetch;
    if(oldDoc)Object.defineProperty(globalThis,"document",oldDoc);else delete globalThis.document;
    if(old===undefined)delete process.env.NEXT_PUBLIC_FINAI_API_BASE_URL;else process.env.NEXT_PUBLIC_FINAI_API_BASE_URL=old;
  }
});
