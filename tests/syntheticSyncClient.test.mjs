import {createHash} from "node:crypto";
import test from "node:test";
import assert from "node:assert/strict";
import {syntheticSyncAvailable,createSyntheticSyncClient,planSyntheticUpload}
 from "../app/documents/syntheticSyncClient.mjs";
const origin="http://127.0.0.1:3000",base=origin+"/api";
const env={format:"finai-mobile-synthetic-vault-v1",companyId:1,
 documentId:"SYNTH-DOB-2026-0048",version:1,
 salt:"AQIDBAUGBwgJCgsMDQ4PEA==",iv:"AQIDBAUGBwgJCgsM",
 iterations:250000,ciphertext:"U0lOVEhFVElDLU9OTFk="};
test("production hosts, cross origins, missing flags and arbitrary API paths fail closed",()=>{
 assert.equal(syntheticSyncAvailable("",origin),false);
 assert.equal(syntheticSyncAvailable("https://e-integrator.si/api","https://e-integrator.si"),false);
 assert.equal(syntheticSyncAvailable(base,"https://e-integrator.si"),false);
 assert.equal(syntheticSyncAvailable("http://localhost:3001/api","http://localhost:3000"),false);
 assert.equal(syntheticSyncAvailable(origin+"/api-extra",origin),false);
 assert.equal(syntheticSyncAvailable(base,origin),true);
 assert.throws(()=>createSyntheticSyncClient({base:"https://e-integrator.si/api",origin}),/samo v lokalnem/);
});
test("client sends no remote write on GET; one explicit encrypted upload uses session CSRF",async()=>{
 const calls=[];
 const fetcher=async(url,init)=>{
  calls.push({url,init});
  if(url.endsWith("/sanctum/csrf-cookie"))return {ok:true};
  const data=url.endsWith("/latest")
   ?{company_id:1,document_id:env.documentId,version:0,envelope:null,demo_only:true,real_sync_enabled:false}
   :{company_id:1,document_id:env.documentId,version:init.method==="POST"?1:0,
     demo_only:true,real_sync_enabled:false};
  if(init.method==="POST")Object.assign(data,receipt());
  return {ok:true,json:async()=>({data})};
 };
 const client=createSyntheticSyncClient({
  base,origin,fetcher,cookie:()=>"XSRF-TOKEN=test%3Dcsrf"
 });
 assert.equal((await client.status(1)).version,0);
 assert.equal((await client.latest(1)).envelope,null);
 assert.equal(calls.length,2);
 assert.ok(calls.every(x=>x.init.method==="GET"));
 const result=await client.upload(1,{
  eventId:"1069a8cb-93c6-4a6f-8a8c-5fb138f7a801",expectedVersion:0,envelope:env
 });
 assert.equal(result.version,1);
 assert.equal(calls.length,4);
 assert.ok(calls[2].url.endsWith("/sanctum/csrf-cookie"));
 assert.equal(calls[3].init.credentials,"include");
 assert.equal(calls[3].init.headers["X-XSRF-TOKEN"],"test=csrf");
 const payload=JSON.parse(calls[3].init.body);
 assert.equal(payload.envelope.ciphertext,env.ciphertext);
 assert.equal(payload.expected_version,0);
 assert.throws(()=>client.upload(2,{eventId:"id",expectedVersion:0,envelope:env}),/Neveljaven/);
});
test("401/403/409 conflicts are visible and never silently retried",async()=>{
 const client=createSyntheticSyncClient({
  base,origin,fetcher:async()=>({ok:false,status:409})
 });
 await assert.rejects(client.latest(1),error=>error.status===409&&/Konflikt/.test(error.message));
 const clientDenied=createSyntheticSyncClient({
  base,origin,fetcher:async()=>({ok:false,status:403})
 });
 await assert.rejects(clientDenied.status(1),error=>error.status===403&&/ni dovoljen/.test(error.message));
});
test("two devices: stale revision cannot replace remote and no automatic merge",()=>{
 assert.deepEqual(planSyntheticUpload({remoteVersion:0,localEnvelope:env}),{
  state:"ready",expectedVersion:0
 });
 assert.deepEqual(planSyntheticUpload({remoteVersion:1,ackVersion:undefined,localEnvelope:env}),{
  state:"conflict",remoteVersion:1
 });
 assert.deepEqual(planSyntheticUpload({remoteVersion:2,ackVersion:1,localEnvelope:env}),{
  state:"conflict",remoteVersion:2
 });
 assert.deepEqual(planSyntheticUpload({remoteVersion:2,ackVersion:2,localEnvelope:env}),{
  state:"ready",expectedVersion:2
 });
 assert.deepEqual(planSyntheticUpload({remoteVersion:2,ackVersion:2,localEnvelope:env,remoteEnvelope:env}),{
  state:"already-synced",remoteVersion:2
 });
 assert.deepEqual(planSyntheticUpload({remoteVersion:0,localEnvelope:null}),{
  state:"no-local-proof"
 });
});

function receipt(){
 return {company_id:1,document_id:env.documentId,version:1,demo_only:true,real_sync_enabled:false,
  client_event_id:"1069a8cb-93c6-4a6f-8a8c-5fb138f7a801",expected_version:0,
  payload_sha256:createHash("sha256").update(JSON.stringify(env)).digest("hex"),
  encrypted_demo_envelope_stored:true,business_document_created:false,already_received:false};
}
test("a retry needs the original event, revision and ciphertext even across async session refresh",async()=>{
 let ack={...receipt(),already_received:true};
 const client=createSyntheticSyncClient({base,origin,cookie:()=>"XSRF-TOKEN=qa",
  fetcher:async(_url,init)=>{
   if(init.method==="POST")assert.deepEqual(JSON.parse(init.body).envelope,env);
   return {ok:true,json:async()=>({data:ack})};
  }});
 const send=()=>{
  const envelope={...env};
  const result=client.upload(1,{eventId:receipt().client_event_id,expectedVersion:0,envelope});
  envelope.ciphertext="changed";
  return result;
 };
 assert.equal((await send()).already_received,true);
 for(const mismatch of [{client_event_id:"other"},{expected_version:1},{version:2},
  {company_id:2},{document_id:"other"},{payload_sha256:"0".repeat(64)},
  {payload_sha256:undefined},{business_document_created:true},{encrypted_demo_envelope_stored:false}]){
  ack={...receipt(),...mismatch};
  await assert.rejects(send(),/Potrditev/);
 }
});

test("reviewed event links only after matching tenant, revision, document, OCR, explicit approval and distinct ACK",async()=>{
 const sample={...env,companyId:2,documentId:"SYNTH-DOB-2026-B001"};
 const record={companyId:2,documentId:sample.documentId,envelope:sample,state:"acknowledged",expectedVersion:0,
  serverVersion:1,clientEventId:"1069a8cb-93c6-4a6f-8a8c-5fb138f7a801"};
 const review={companyId:2,documentId:sample.documentId,quantities:[1],units:["kos"],reviewed:true};
 const binding={company_id:2,document_id:sample.documentId,client_event_id:record.clientEventId,version:1,
  payload_sha256:createHash("sha256").update(JSON.stringify(sample)).digest("hex"),delivery_id:8,delivery_number:"SYN-DN-2",
  source_fingerprint:"b".repeat(64),quantities:[1],posted:false,qualified:false,demo_only:true,real_sync_enabled:false};
 let posts=0,alterView={},alterAck={};
 const client=createSyntheticSyncClient({origin,base,cookie:()=>"XSRF-TOKEN=ok",fetcher:async(url,init)=>{
  if(url.endsWith("csrf-cookie"))return {ok:true};
  assert.ok(url.endsWith("/"+sample.documentId+"/delivery"));
  const write=init.method==="POST";
  if(write){
   posts++;
   const body=JSON.parse(init.body);
   assert.equal(body.confirmed,true);
   assert.equal(body.source_fingerprint,binding.source_fingerprint);
   assert.equal(body.envelope,undefined);
   assert.equal(body.signer,undefined);
   assert.equal(init.headers["X-XSRF-TOKEN"],"ok");
  }
  return {ok:true,json:async()=>({data:{...binding,review_only:!write,
   ...(write?{delivery_linked:true,already_linked:false,...alterAck}:alterView)}})};
 }});
 for(const change of [{state:"matched"},{companyId:1},{serverVersion:2}])
  await assert.rejects(client.linkDelivery(2,{...record,...change},review,()=>true));
 await assert.rejects(client.linkDelivery(2,record,{...review,quantities:[1,5]},()=>true));
 assert.equal(await client.linkDelivery(2,record,review,()=>false),null);
 for(alterView of [{units:["m²"]},{version:3},{quantities:[2]},{payload_sha256:"0".repeat(64)}])
  await assert.rejects(client.linkDelivery(2,record,review,()=>true));
 assert.equal(posts,0);
 alterView={};
 assert.equal((await client.linkDelivery(2,record,review,()=>true)).delivery_id,8);
 for(alterAck of [{delivery_linked:false},{posted:true},{source_fingerprint:"0".repeat(64)},{delivery_id:7}])
  await assert.rejects(client.linkDelivery(2,record,review,()=>true));
});
test("synthetic cropped quantity pixels reject transparent, blank and invalid input",async()=>{
 const {quantityPixels,readQuantity}=await import("../app/documents/demoQuantityReview.mjs");
 const {scans}=await import("../app/documents/demoQuantityScans.mjs");
 const bytes=new Uint8ClampedArray([...scans[1][1].join("")].flatMap(b=>b==="1"?[2,3,4,255]:[234,235,236,255]));
 assert.equal(readQuantity(quantityPixels(bytes)),5);
 bytes[3]=0;assert.throws(()=>quantityPixels(bytes));
 assert.throws(()=>quantityPixels(bytes.fill(255)));
 assert.throws(()=>quantityPixels(bytes.slice(4)));
});
test("field module settings require a matching company, allowed IDs, dependency set and exact save response",async()=>{
 const {fieldSelection}=await import("../app/documents/syntheticSyncClient.mjs");
 const state={company_id:2,version:4,licensed:["B04","B11","B05","D03"],enabled:[],
  requires:{B04:[],B11:[],B05:["B04","B11"],D03:["B05"]},demo_only:true,real_sync_enabled:false};
 const calls=[];
 const client=createSyntheticSyncClient({origin,base,cookie:()=>"XSRF-TOKEN=csrf",fetcher:async(url,init)=>{
  calls.push(init);
  if(url.endsWith("csrf-cookie"))return {ok:true};
  assert.ok(url.endsWith("/companies/2/demo/field-modules"));
  return {ok:true,json:async()=>({data:structuredClone(state)})};
 }});
 assert.deepEqual(fieldSelection(await client.fieldModules(2),["B05","D03"]),["B04","B11"]);
 assert.deepEqual(fieldSelection(state,state.licensed),[]);
 await assert.rejects(client.fieldModules(2,{version:4,enabled:["S11"]}));
 assert.equal(calls.length,1);
 state.enabled=["B04","B05","B11","D03"];state.version=5;
 assert.equal((await client.fieldModules(2,{version:4,enabled:state.licensed})).version,5);
 assert.equal(calls.at(-1).headers["X-XSRF-TOKEN"],"csrf");
 await assert.rejects(client.fieldModules(2,{version:5,enabled:[]}));
 state.company_id=1;await assert.rejects(client.fieldModules(2));
});

test("mixed receipt binds ordered units and requires explicit approval after storage",async()=>{
 const record={companyId:1,documentId:env.documentId,envelope:env,state:"acknowledged",expectedVersion:0,
  serverVersion:1,clientEventId:"1069a8cb-93c6-4a6f-8a8c-5fb138f7a801"};
 const review={companyId:1,documentId:env.documentId,quantities:[2,5],units:["kos","m²"],reviewed:true};
 const binding={company_id:1,document_id:env.documentId,client_event_id:record.clientEventId,version:1,
  payload_sha256:createHash("sha256").update(JSON.stringify(env)).digest("hex"),delivery_id:9,delivery_number:"SYN-DN-1",
  source_fingerprint:"c".repeat(64),quantities:[2,5],posted:false,qualified:false,demo_only:true,real_sync_enabled:false};
 let posts=0,units=["m²","kos"];
 const client=createSyntheticSyncClient({origin,base,cookie:()=>"XSRF-TOKEN=ok",fetcher:async(url,init)=>{
  if(url.endsWith("csrf-cookie"))return {ok:true};
  const write=init.method==="POST";
  if(write){
   posts++;
   assert.deepEqual(JSON.parse(init.body).units,review.units);
  }
  return {ok:true,json:async()=>({data:{...binding,units,review_only:!write,delivery_linked:write,already_linked:false}})};
 }});
 const link=confirmed=>client.linkDelivery(1,record,review,()=>confirmed);
 await assert.rejects(link(true));
 units=undefined;
 await assert.rejects(link(true));
 units=review.units;
 assert.equal(await link(false),null);
 assert.equal(posts,0);
 assert.equal((await link(true)).posted,false);
 assert.equal(posts,1);
});

import {retainLicensedModules} from "../app/documents/syntheticSyncClient.mjs";
test("revoked entitlement removes dependent modules from preview only",()=>{
 const state={licensed:["B04","B05","D03"],requires:{B04:[],B11:[],B05:["B04","B11"],D03:["B05"]}};
 const original=["D03","B05","B04","B11"];
 assert.deepEqual(retainLicensedModules(state,original),["B04"]);
 assert.equal(original.length,4);
});

test("a second reviewer must see a balanced tenant-bound snapshot before a single manual POST",async()=>{
 const flags={demo_only:true,real_sync_enabled:false};
 const review={company:2,actor:8,period:12,document:"SYNTH-DOB-2026-B001",invoice:41,number:"SYN-OUT-41",
  delivery:5,receipt_version:1,source:"c".repeat(64),snapshot:"a".repeat(64),receipt_digest:"b".repeat(64),
  gross:13.42,net:11,vat:2.42,currency:"EUR",accounts:{receivable:{code:"9104"},revenue:{code:"9105"},vat:{code:"9106"}}};
 const posts=[];
 const client=createSyntheticSyncClient({base,origin,cookie:()=>"XSRF-TOKEN=synthetic",fetcher:async(url,init)=>{
  if(url.endsWith("/sanctum/csrf-cookie"))return {ok:true};
  assert.ok(url.endsWith("/companies/2/demo/sync-receipts/SYNTH-DOB-2026-B001/invoices/41/journal"));
  if(init.method==="POST")posts.push(JSON.parse(init.body));
  return {ok:true,json:async()=>({data:init.method==="GET"?{...flags,review,posted:false}:{...flags,posted:true,journal:9,invoice:41}})};
 }});
 await assert.rejects(client.reviewJournal(1,41,()=>true));
 assert.equal(await client.reviewJournal(2,41,()=>false),null);
 review.company=3;
 await assert.rejects(client.reviewJournal(2,41,()=>true));
 review.company=2;review.vat=2.41;
 await assert.rejects(client.reviewJournal(2,41,()=>true));
 review.vat=2.42;
 assert.equal(posts.length,0);
 assert.equal(await client.reviewJournal(2,41,r=>r.number==="SYN-OUT-41"),9);
 assert.deepEqual(posts,[{confirmed:true,snapshot:review.snapshot}]);
});
