import test from "node:test";
import assert from "node:assert/strict";
import {sha256SyncHex} from "../app/lib/sha256Sync.mjs";
import {deliverySample,finalizeDemoDelivery} from "../app/documents/demoDeliveryProof.mjs";
import {encryptDemoProof} from "../app/documents/mobileProofVault.mjs";
import {
 requeueReviewedConflict,SYNC_STATE,createDemoPending,assertDemoPending,syncRequestPayload,
 markSyncAccepted,markSyncConflict,transmitDemoOutbox,demoOutboxKey,reviewIdenticalDemoConflict,transmitAuthenticatedDemoOutbox
} from "../app/documents/demoReceiptOutbox.mjs";
const envelope={
 format:"finai-mobile-synthetic-vault-v1",companyId:1,documentId:"SYNTH-DOB-2026-0048",
 version:1,iterations:250000,salt:"AQIDBAUGBwgJCgsMDQ4PEA==",iv:"AQIDBAUGBwgJCgsM",
 ciphertext:"QUJD".repeat(48)
};
const sample=()=>createDemoPending(envelope,1,{
 uuid:"1069a8cb-93c6-4a6f-8a8c-5fb138f7a801",createdAt:"2026-11-13T08:00:00.000Z"
});
const ack=(version,extra={})=>({
 company_id:1,document_id:envelope.documentId,version,
 client_event_id:sample().clientEventId,expected_version:0,payload_sha256:sha256SyncHex(JSON.stringify(envelope)),
 already_received:false,business_document_created:false,
 encrypted_demo_envelope_stored:true,real_sync_enabled:false,demo_only:true,...extra
});
test("queue preserves encrypted company-bound original and validates event revision",()=>{
 const p=sample();
 assert.equal(p.id,demoOutboxKey(1));
 assert.equal(p.state,SYNC_STATE.queued);
 assert.equal(p.expectedVersion,0);
 assert.equal(syncRequestPayload(p,1).client_event_id,p.clientEventId);
 assert.notEqual(p.envelope,envelope);
 assert.throws(()=>assertDemoPending(p,2),/podjetju/);
 assert.throws(()=>createDemoPending({...envelope,companyId:2},1),/podjetje/);
 assert.throws(()=>createDemoPending({...envelope,plaintext:"secret"},1),/šifrirani/i);
 assert.throws(()=>createDemoPending(envelope,1,{uuid:"invalid"}),/ID/);
 assert.throws(()=>createDemoPending(envelope,1,{expectedVersion:-1}),/verzija/);
});
test("lost acknowledgment repeats exact UUID without a prior GET",async()=>{
 const p=sample(),requests=[];
 const result=await transmitDemoOutbox(p,1,{
  upload:async(companyId,payload)=>{requests.push([companyId,payload]);return ack(1,{already_received:true})},
  latest:async()=>{throw new Error("unexpected GET")}
 });
 assert.equal(result.state,SYNC_STATE.acknowledged);
 assert.equal(result.serverVersion,1);
 assert.equal(result.clientEventId,p.clientEventId);
 assert.deepEqual(result.envelope,p.envelope);
 assert.equal(requests.length,1);
 assert.equal(requests[0][1].eventId,p.clientEventId);
 assert.equal(requests[0][1].expectedVersion,0);
 assert.throws(()=>syncRequestPayload(result,1),/Konfliktnega/);
});
test("409 becomes durable conflict, without replay or overwrite",async()=>{
 const p=sample(),requests=[];
 const result=await transmitDemoOutbox(p,1,{
  upload:async()=>{requests.push("POST");throw Object.assign(new Error("conflict"),{status:409})},
  latest:async()=>{requests.push("GET");return ack(3)}
 });
 assert.deepEqual(requests,["POST","GET"]);
 assert.equal(result.state,SYNC_STATE.conflict);
 assert.equal(result.serverVersion,3);
 assert.equal(result.clientEventId,p.clientEventId);
 assert.deepEqual(result.envelope,p.envelope);
 assert.throws(()=>syncRequestPayload(result,1),/Konfliktnega/);
});
test("offline, 401, wrong ACK and foreign company fail closed",async()=>{
 const p=sample();
 for(const error of [new Error("offline"),Object.assign(new Error("forbidden"),{status:401})]){
  await assert.rejects(transmitDemoOutbox(p,1,{upload:async()=>{throw error}}));
  assert.equal(p.state,SYNC_STATE.queued);
 }
 await assert.rejects(transmitDemoOutbox(p,1,{upload:async()=>ack(9)}),/potrditve/);
 await assert.rejects(transmitDemoOutbox(p,1,{
  upload:async()=>{throw Object.assign(new Error("conflict"),{status:409})},
  latest:async()=>ack(2,{company_id:2})
 }),/Stanja konflikta/);
 assert.throws(()=>markSyncAccepted(p,1,ack(2)),/potrditve/);
 assert.throws(()=>markSyncConflict(p,1,-1),/verziji/);
});

test("manual conflict match keeps original encrypted UUID without claiming POST ACK",()=>{
 const p=markSyncConflict(sample(),1,3);
 const remote={company_id:1,document_id:envelope.documentId,
  version:3,demo_only:true,real_sync_enabled:false,envelope};
 const matched=reviewIdenticalDemoConflict(p,1,remote);
 assert.equal(matched.state,SYNC_STATE.matched);
 assert.equal(matched.clientEventId,p.clientEventId);
 assert.equal(matched.serverVersion,3);
 assert.equal(matched.expectedVersion,0);
 assert.deepEqual(matched.envelope,envelope);
 assert.throws(()=>syncRequestPayload(matched,1),/Konfliktnega/);
 assert.equal(p.state,SYNC_STATE.conflict); // no mutation and no network side effects
});
test("manual conflict review rejects changed ciphertext, moving versions, other tenants and fake ACK",()=>{
 const p=markSyncConflict(sample(),1,3);
 const good={company_id:1,document_id:envelope.documentId,
  version:3,demo_only:true,real_sync_enabled:false,envelope};
 for(const wrong of [
  {...good,version:4},{...good,version:2},
  {...good,company_id:2},{...good,document_id:"SYN-OTHER"},
  {...good,demo_only:false},{...good,real_sync_enabled:true},
  {...good,envelope:{...envelope,ciphertext:"Wkpa".repeat(48)}},
  {...good,envelope:null},
 ]){
  assert.throws(()=>reviewIdenticalDemoConflict(p,1,wrong));
 }
 assert.throws(()=>reviewIdenticalDemoConflict(sample(),1,good),/samo za konfliktni/);
 assert.throws(()=>reviewIdenticalDemoConflict(p,2,good),/podjetju/);
});

test("authenticated transmission rejects wrong password before any transport",async()=>{
 let calls=0;
 const fake={upload:async()=>{calls++;return ack(1)},latest:async()=>{calls++;throw Error("unexpected GET")}};
 await assert.rejects(transmitAuthenticatedDemoOutbox(sample(),1,"wrong-synthetic-phrase",fake),/Obnova ni uspela/);
 assert.equal(calls,0);
});

test("authenticated synthetic upload preserves original event UUID and ciphertext",async()=>{
 const phrase="synthetic-authenticated-transfer-not-real-2026";
 const proof=await finalizeDemoDelivery({companyId:1,document:deliverySample(1),signer:"Sintetična oseba",signature:"data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+Xz9sAAAAASUVORK5CYII=",accepted:true});
 const sealed=await encryptDemoProof(proof,1,phrase);
 const pending=createDemoPending(sealed,1);
 const sent=[];
 const result=await transmitAuthenticatedDemoOutbox(pending,1,phrase,{upload:async(company,payload)=>{sent.push([company,payload]);return ack(1,{client_event_id:payload.eventId,expected_version:payload.expectedVersion,payload_sha256:sha256SyncHex(JSON.stringify(payload.envelope))})},latest:async()=>{throw Error("unexpected GET")}});
 assert.equal(result.state,SYNC_STATE.acknowledged);
 assert.equal(sent.length,1);
 assert.equal(sent[0][1].eventId,pending.clientEventId);
 assert.deepEqual(sent[0][1].envelope,sealed);
});

test("review binds both proofs and requeues only after explicit choice and fresh CAS",async t=>{
 const phrase="synthetic-review-phrase-2026";
 const seal=async signer=>encryptDemoProof(await finalizeDemoDelivery({
  companyId:1,document:deliverySample(1),signer,accepted:true,
  signature:"data:image/png;base64,iVBORw0KGgo"+"A".repeat(100)
 }),1,phrase);
 const prior=markSyncConflict(createDemoPending(await seal("Demo A"),1),1,3);
 const remote={...ack(3),envelope:await seal("Demo B")};
 const run=(choose,latest=async()=>remote,password=phrase)=>
  requeueReviewedConflict(prior,1,password,{latest},choose);
 await assert.rejects(run(()=>true,()=>assert.fail("GET"),"wrong-password-2026"));
 await assert.rejects(run(()=>true,async()=>({...remote,company_id:2})),/različica/);
 await assert.rejects(run(()=>true,async()=>({...remote,envelope:prior.envelope})),/enaki/);
 assert.equal(await run(()=>false),null);
 let reads=0;
 await assert.rejects(run(()=>true,async()=>++reads===1?remote:{...remote,version:4}),/različica/);
 const rows=new Map([[prior.id,prior]]);
 const store={
  get(id){const req={result:{value:rows.get(id)}};queueMicrotask(()=>req.onsuccess());return req},
  add(row){rows.set(row.id,row.value)},
  put(row){rows.set(row.id,row.value);queueMicrotask(()=>tx.oncomplete())}
 };
 const tx={objectStore:()=>store,abort:()=>{}};
 const original=globalThis.indexedDB;
 t.after(()=>{if(original===undefined)delete globalThis.indexedDB;else globalThis.indexedDB=original});
 globalThis.indexedDB={open(){
  const req={result:{transaction:()=>tx,close(){}}};
  queueMicrotask(()=>req.onsuccess());return req;
 }};
 rows.delete(prior.id);
 await assert.rejects(run(()=>true),/Lokalna vrsta/);
 assert.equal(rows.size,0);
 rows.set(prior.id,prior);
 const next=await run(({local,server})=>{
  assert.equal(local.signer,"Demo A");assert.equal(server.signer,"Demo B");return true;
 });
 assert.notEqual(next.clientEventId,prior.clientEventId);
 assert.equal(next.expectedVersion,3);
 assert.equal(next.state,"queued");
 assert.deepEqual(next.envelope,prior.envelope);
 const history=rows.get(prior.id+":review:"+next.clientEventId);
 assert.deepEqual(history.serverEnvelope,remote.envelope);
 assert.deepEqual(history.prior,prior);
 assert.ok(!JSON.stringify(history).includes("Demo A"));
});


test("receipt ACK binds exact original UUID, revision and ciphertext even with a custom client",async()=>{
 const p=sample();
 for(const wrong of [
  {client_event_id:"aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee"},
  {expected_version:1},{payload_sha256:"0".repeat(64)},{already_received:undefined}
 ]) await assert.rejects(transmitDemoOutbox(p,1,{upload:async()=>ack(1,wrong)}),/potrditve/);
 // An untrusted transport may mutate its own payload copy, never the queued record.
 await assert.rejects(transmitDemoOutbox(p,1,{upload:async(_,payload)=>{
  payload.envelope.ciphertext="Wkpa".repeat(48);
  return ack(1,{payload_sha256:sha256SyncHex(JSON.stringify(payload.envelope))});
 }}),/potrditve/);
 assert.equal(p.state,SYNC_STATE.queued);
 assert.deepEqual(p.envelope,envelope);
 for(const wrong of [
  {...p,clientEventId:"-".repeat(36)},{...p,serverVersion:1},
  {...p,state:SYNC_STATE.acknowledged,serverVersion:2},
  {...p,state:SYNC_STATE.conflict,serverVersion:null}
 ]) assert.throws(()=>assertDemoPending(wrong,1),/podjetju/);
});
