import test from "node:test";
import assert from "node:assert/strict";
import {checkFinaiApiReadiness,FINAI_APP_ORIGIN,FINAI_READINESS_URL} from "../app/lib/finaiApiReadiness.mjs";

test("only the official application makes an anonymous, uncached API health request",async()=>{
  let calls=0;
  const signal=new AbortController().signal;
  const fetchImpl=async(url,options)=>{
    calls++;
    assert.equal(url,FINAI_READINESS_URL);
    assert.equal(options.method,"GET");
    assert.equal(options.credentials,"omit");
    assert.equal(options.cache,"no-store");
    assert.equal(options.redirect,"error");
    assert.equal(options.referrerPolicy,"no-referrer");
    assert.equal(options.signal,signal);
    return {ok:true,json:async()=>({status:"database-reachable"})};
  };
  assert.equal(await checkFinaiApiReadiness({origin:FINAI_APP_ORIGIN,fetchImpl,signal}),"online");
  assert.equal(calls,1);
  assert.equal(await checkFinaiApiReadiness({origin:"https://preview.example.test",fetchImpl,signal}),"disabled");
  assert.equal(calls,1);
});

test("health is unavailable on network failure, bad response or wrong body",async()=>{
  for(const fetchImpl of [
    async()=>{throw new Error("offline")},
    async()=>({ok:false}),
    async()=>({ok:true,json:async()=>({status:"unavailable"})}),
    async()=>({ok:true,json:async()=>{throw new Error("not JSON")}})
  ])assert.equal(await checkFinaiApiReadiness({origin:FINAI_APP_ORIGIN,fetchImpl}),"unavailable");
});
