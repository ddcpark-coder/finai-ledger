import {test} from "node:test";
import assert from "node:assert/strict";
import {readFileSync} from "node:fs";

test("R3.1 review permits exact authenticated GET only",async()=>{
  const previous=process.env.NEXT_PUBLIC_FINAI_API_BASE_URL;
  const oldFetch=globalThis.fetch;
  const oldDocument=Object.getOwnPropertyDescriptor(globalThis,"document");
  try{
    process.env.NEXT_PUBLIC_FINAI_API_BASE_URL="https://api.example.test/api";
    const source=readFileSync(new URL("../app/lib/authGateway.js",import.meta.url),"utf8");
    const {authRequest,fetchApprovedInvoiceReview,fetchApprovedInvoiceCandidates,fetchPendingInvoices,fetchPendingInvoice,confirmPendingInvoice}=await import("data:text/javascript;base64,"+Buffer.from(source).toString("base64"));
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
    await fetchPendingInvoices(3,0);
    await fetchPendingInvoice(3,42);
    assert.equal(calls[2].url,"https://api.example.test/api/companies/3/demo/pending-invoices?after_id=0");
    assert.equal(calls[3].url,"https://api.example.test/api/companies/3/demo/pending-invoices/42");
    assert.throws(()=>confirmPendingInvoice(3,42,"post","0".repeat(64)));
    assert.throws(()=>confirmPendingInvoice(3,42,"approve","invalid"));
    await assert.rejects(authRequest("POST","/api/companies/3/demo/pending-invoices/42",{}));
    Object.defineProperty(globalThis,"document",{value:{cookie:"XSRF-TOKEN=synthetic-csrf"},configurable:true});
    await confirmPendingInvoice(3,42,"approve","a".repeat(64));
    assert.equal(calls[4].url,"https://api.example.test/sanctum/csrf-cookie");
    assert.equal(calls[5].url,"https://api.example.test/api/companies/3/demo/pending-invoices/42/confirm");
    assert.equal(calls[5].options.headers["X-XSRF-TOKEN"],"synthetic-csrf");
    assert.deepEqual(JSON.parse(calls[5].options.body),{action:"approve",snapshot:"a".repeat(64),confirmed:true});
    assert.equal(calls.length,6);
  }finally{
    if(oldDocument)Object.defineProperty(globalThis,"document",oldDocument);
    else delete globalThis.document;
    globalThis.fetch=oldFetch;
    if(previous===undefined)delete process.env.NEXT_PUBLIC_FINAI_API_BASE_URL;
    else process.env.NEXT_PUBLIC_FINAI_API_BASE_URL=previous;
  }
});
