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
  }finally{
    globalThis.fetch=oldFetch;
    if(oldDoc)Object.defineProperty(globalThis,"document",oldDoc);else delete globalThis.document;
    if(old===undefined)delete process.env.NEXT_PUBLIC_FINAI_API_BASE_URL;else process.env.NEXT_PUBLIC_FINAI_API_BASE_URL=old;
  }
});
