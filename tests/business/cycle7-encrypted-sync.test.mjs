import test from "node:test";
import assert from "node:assert/strict";
import {createSyncEnvelope} from "../../app/lib/sp08OfflineSyncContract.mjs";
import {openTransactionalSyncQueue} from "../../app/lib/sp08TransactionalSync.mjs";

const pwd="Synthetic-password-2026";
const store=()=>{
  const rows=new Map();
  return {rows,failNext:false,async read(t){return rows.get(t)??null;},
    async compareAndSwap(t,old,replacement){
      if(this.failNext){this.failNext=false;throw Error("DISK_FAIL");}
      if((rows.get(t)??null)!==old)return false;
      rows.set(t,replacement);return true;
    }};
};
const env=(eventId="E-1",tenantId="1",idempotencyKey="idem-"+eventId)=>createSyncEnvelope({
  tenantId,eventId,platform:"mobile_pwa",entityType:"delivery_note",entityId:"secret-document-1",
  revision:1,idempotencyKey,payload:{amountCents:12200,description:"synthetic-private"},occurredAt:"2026-12-30T00:00:00Z"});
const open=(storage, extra={})=>openTransactionalSyncQueue({tenant:"1",passphrase:pwd,storage,...extra});
const canonical=v=>v===null||typeof v!=="object"?JSON.stringify(v):Array.isArray(v)?"["+v.map(canonical).join(",")+"]":"{"+Object.keys(v).sort().map(k=>JSON.stringify(k)+":"+canonical(v[k])).join(",")+"}";
const b64=b=>Buffer.from(b).toString("base64");
test("AES-GCM, tenant-bound restore, wrong password, ciphertext tamper",async()=>{
  const s=store(),q=await open(s);
  assert.equal((await q.enqueue(env())).ok,true);
  const original=s.rows.get("1");
  assert.doesNotMatch(original,/secret-document|synthetic-private|12200/);
  assert.equal((await (await open(s)).list())[0].envelope.payload.amountCents,12200);
  await assert.rejects(open(s,{passphrase:"wrong-password-2026"}));
  s.rows.set("2",original);
  await assert.rejects(open(s,{tenant:"2"}));
  const w=JSON.parse(original), buf=Buffer.from(w.ciphertext,"base64");buf[0]^=1;w.ciphertext=b64(buf);
  s.rows.set("1",JSON.stringify(w));await assert.rejects(open(s));
});
test("atomic CAS preserves concurrent event/idempotency and rejects failed durable write",async()=>{
  const s=store(),a=await open(s),b=await open(s);
  const outcomes=await Promise.all([a.enqueue(env("A","1","same")),b.enqueue(env("B","1","same"))]);
  assert.equal(outcomes.filter(x=>x.ok).length,1);
  assert.equal((await a.list()).length,1);
  assert.equal((await b.enqueue(env("C","1","same"))).reason,"DUPLICATE_EVENT_REJECTED");
  s.failNext=true;await assert.rejects(a.enqueue(env("D")),/DISK_FAIL/);
  assert.equal((await a.list()).length,1);
  assert.equal((await b.enqueue(env("D"))).ok,true);
  assert.equal((await a.list()).length,2);
  assert.equal((await a.enqueue(env("bad","2"))).reason,"INVALID_ENVELOPE");
  assert.equal((await a.enqueue({...env("bad"),payloadSha256:"x"})).reason,"INVALID_ENVELOPE");
});
test("lease recovery, bounded retries, stale attempt and explicit conflicts",async(t)=>{
  const s=store(),q=await open(s);
  let now=Date.now(); t.mock.method(Date,"now",()=>now);
  await q.enqueue(env());
  let send=await q.markSending("E-1");
  const b=await open(s);
  assert.equal((await b.recoverExpired()).reason,"NO_EXPIRED_LEASE");
  assert.equal((await b.markSending("E-1")).reason,"INVALID_SEND_STATE");
  for(let i=1;i<=5;i++){
    now+=120001;
    assert.equal((await b.recoverExpired()).ok,true);
    const item=(await b.list())[0];
    assert.equal(item.status,i===5?"failed_terminal":"failed_retryable");
    assert.equal((await q.recordFailure("E-1",send.item.attemptId)).reason,"STALE_ATTEMPT");
    if(i<5){
      assert.equal((await q.markSending("E-1")).reason,"INVALID_SEND_STATE");
      now=item.retryAt;send=await q.markSending("E-1");assert.equal(send.ok,true);
    }
  }
  assert.equal((await b.markSending("E-1")).reason,"INVALID_SEND_STATE");
  await q.enqueue(env("E-2"));
  send=await q.markSending("E-2");
  assert.equal((await q.recordConflict("E-2",send.item.attemptId,2)).ok,true);
  assert.equal((await q.markSending("E-2")).reason,"INVALID_SEND_STATE");
});
test("ACK uses pinned ECDSA signature and actual session membership, receipt distinct from posting",async(t)=>{
  const keys=await crypto.subtle.generateKey({name:"ECDSA",namedCurve:"P-256"},true,["sign","verify"]);
  const origin="https://api.e-integrator.si";
  const config={serverOrigin:origin,pinnedSpki:b64(await crypto.subtle.exportKey("spki",keys.publicKey))};
  let session={id:7,companies:[{id:1}]};
  t.mock.method(globalThis,"fetch",async(url,opts)=>{
    assert.equal(url,origin+"/api/me");assert.equal(opts.credentials,"include");assert.equal(opts.redirect,"error");
    return {ok:true,url,json:async()=>({data:session})};
  });
  const s=store(),q=await open(s,{ackConfig:config}),e=env();
  await q.enqueue(e);await q.markSending(e.eventId);
  async function signed(kind,nonce,journal=null){
    const ack={serverOrigin:origin,ackKind:kind,ackNonce:nonce,tenantId:e.tenantId,eventId:e.eventId,revision:e.revision,payloadSha256:e.payloadSha256,journalEntryId:journal};
    ack.signature=b64(await crypto.subtle.sign({name:"ECDSA",hash:"SHA-256"},keys.privateKey,new TextEncoder().encode(canonical({...ack,userId:"7"}))));
    return ack;
  }
  const receipt=await signed("stored_receipt","nonce-receipt");
  assert.equal((await q.applyAck(e.eventId,{...receipt,signature:b64(new Uint8Array(64))})).reason,"ACK_SIGNATURE_INVALID");
  session={id:7,companies:[{id:2}]};
  assert.equal((await q.applyAck(e.eventId,receipt)).reason,"UNVERIFIED_SESSION");
  session={id:8,companies:[{id:1}]};
  assert.equal((await q.applyAck(e.eventId,receipt)).reason,"ACK_SIGNATURE_INVALID");
  session={id:7,companies:[{id:1}]};
  assert.equal((await q.applyAck(e.eventId,receipt)).item.status,"stored_receipt");
  const q2=await open(s,{ackConfig:config});
  assert.equal((await q2.applyAck(e.eventId,await signed("posted_journal","nonce-receipt","GL-1"))).reason,"ACK_NONCE_REPLAYED");
  const finalAck=await signed("posted_journal","nonce-posted","GL-1");
  s.failNext=true;await assert.rejects(q2.applyAck(e.eventId,finalAck),/DISK_FAIL/);
  assert.equal((await q2.list())[0].status,"stored_receipt");
  assert.equal((await q2.applyAck(e.eventId,finalAck)).item.status,"acked");
  assert.equal((await q2.audit()).at(-1).actor,"7");
  assert.equal((await q2.markSending(e.eventId)).reason,"INVALID_SEND_STATE");
});
