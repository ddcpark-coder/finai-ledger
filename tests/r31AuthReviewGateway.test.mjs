import {test} from "node:test";
import assert from "node:assert/strict";
import {readFileSync} from "node:fs";

test("R3.1 review permits exact authenticated GET only",async()=>{
  const previous=process.env.NEXT_PUBLIC_FINAI_API_BASE_URL;
  const oldFetch=globalThis.fetch;
  try{
    process.env.NEXT_PUBLIC_FINAI_API_BASE_URL="https://api.example.test/api";
    const source=readFileSync(new URL("../app/lib/authGateway.js",import.meta.url),"utf8");
    const {authRequest,fetchApprovedInvoiceReview,fetchApprovedInvoiceCandidates}=await import("data:text/javascript;base64,"+Buffer.from(source).toString("base64"));
    const calls=[];
    globalThis.fetch=async(url,options)=>{
      calls.push({url,options});
      return {ok:true,status:200,json:async()=>({data:null})};
    };
    await fetchApprovedInvoiceReview(3,42);
    assert.equal(calls.length,1);
    assert.equal(calls[0].url,"https://api.example.test/api/companies/3/demo/approved-invoices/42/review");
    assert.equal(calls[0].options.method,"GET");
    assert.equal(calls[0].options.credentials,"include");
    assert.equal(calls[0].options.cache,"no-store");
    await assert.rejects(authRequest("POST","/api/companies/3/demo/approved-invoices/42/review",{}));
    await assert.rejects(authRequest("GET","/api/companies/3/demo/approved-invoices/42/review?x=1"));
    assert.throws(()=>fetchApprovedInvoiceReview(3,0));
    assert.throws(()=>fetchApprovedInvoiceReview(3,"42"));
    await fetchApprovedInvoiceCandidates(3,0);
    assert.equal(calls[1].url,"https://api.example.test/api/companies/3/demo/approved-invoices?after_id=0");
    await assert.rejects(authRequest("POST","/api/companies/3/demo/approved-invoices?after_id=0",{}));
    assert.throws(()=>fetchApprovedInvoiceCandidates(3,-1));
    assert.equal(calls.length,2);
  }finally{
    globalThis.fetch=oldFetch;
    if(previous===undefined)delete process.env.NEXT_PUBLIC_FINAI_API_BASE_URL;
    else process.env.NEXT_PUBLIC_FINAI_API_BASE_URL=previous;
  }
});
