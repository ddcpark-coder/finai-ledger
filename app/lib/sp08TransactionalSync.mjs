// SP08 W02: encrypted transactional browser/WebView2 queue candidate.
// Reuses the existing PWA AES-GCM/PBKDF2 key derivation and shared envelope.
// No business posting, network upload or signing key is implemented here.
import { deriveFieldKey } from "../documents/mobileProofVault.mjs";
import { createSyncEnvelope, SYNC_SCHEMA_VERSION } from "./sp08OfflineSyncContract.mjs";

const FORMAT = "finai-sp08-transactional-v2";
const enc = new TextEncoder(), dec = new TextDecoder("utf-8", { fatal: true });
const STATUSES = ["queued", "sending", "failed_retryable", "failed_terminal", "conflict", "stored_receipt", "acked"];
const MAX_BYTES = 4 * 1024 * 1024;
const MAX_RETRIES = 5, LEASE_MS = 120000;
const fail = reason => ({ ok: false, reason });
const good = item => ({ ok: true, item });
const validId = x => typeof x === "string" && x.length > 0 && x.length <= 256 && x.trim() === x;
const tenantValid = x => typeof x === "string" && /^[1-9][0-9]{0,14}$/.test(x);
const exact = (x, keys) => x !== null && typeof x === "object" && !Array.isArray(x) &&
  Object.keys(x).sort().join("|") === [...keys].sort().join("|");
const b64 = bytes => { let s = ""; for (let i=0;i<bytes.length;i+=8192) s+=String.fromCharCode(...bytes.subarray(i,i+8192)); return btoa(s); };
const unb64 = (s, max) => {
  if(typeof s!=="string"||s.length>max||!s.length||!/^[A-Za-z0-9+/]+={0,2}$/.test(s)) throw Error("INVALID_CIPHERTEXT");
  const b=Uint8Array.from(atob(s),c=>c.charCodeAt(0));
  if(b64(b)!==s) throw Error("INVALID_CIPHERTEXT");
  return b;
};
const canonical = v => v === null || typeof v !== "object" ? JSON.stringify(v) :
  Array.isArray(v) ? "["+v.map(canonical).join(",")+"]" :
  "{"+Object.keys(v).sort().map(k=>JSON.stringify(k)+":"+canonical(v[k])).join(",")+"}";
const aad = tenant => enc.encode(JSON.stringify([FORMAT,tenant]));
const identical = (a,b) => canonical(a)===canonical(b);
const initial = tenant => ({ format:FORMAT, tenant, revision:0, events:[], nonces:[], audit:[] });

function checkedEnvelope(value, tenant) {
  if (!exact(value,["schemaVersion","tenantId","eventId","platform","entityType","entityId","revision","idempotencyKey","payloadSha256","payload","occurredAt"]) ||
      value.schemaVersion!==SYNC_SCHEMA_VERSION || value.tenantId!==tenant ||
      ![value.eventId,value.entityType,value.entityId,value.idempotencyKey].every(validId) ||
      typeof value.occurredAt!=="string" || !Number.isFinite(Date.parse(value.occurredAt))) throw Error("INVALID_ENVELOPE");
  const checked=createSyncEnvelope(value);
  if(!identical(checked,value)) throw Error("INVALID_ENVELOPE");
  return checked;
}
function validateState(s, tenant) {
  if(!exact(s,["format","tenant","revision","events","nonces","audit"])||s.format!==FORMAT||s.tenant!==tenant||
     !Number.isSafeInteger(s.revision)||s.revision<0||!Array.isArray(s.events)||!Array.isArray(s.nonces)||!Array.isArray(s.audit)) throw Error("INVALID_STATE");
  const ids=new Set(), idem=new Set(), nonces=new Set();
  for(const item of s.events){
    if(!exact(item,["envelope","status","attempts","attemptId","leaseUntil","retryAt","serverRevision","journalEntryId"])||
       !STATUSES.includes(item.status)||!Number.isSafeInteger(item.attempts)||item.attempts<0||item.attempts>MAX_RETRIES||
       !Number.isSafeInteger(item.retryAt)||item.retryAt<0) throw Error("INVALID_ITEM");
    const e=checkedEnvelope(item.envelope,tenant);
    if(ids.has(e.eventId)||idem.has(e.idempotencyKey)) throw Error("DUPLICATE_STATE");
    ids.add(e.eventId); idem.add(e.idempotencyKey);
    if(item.status==="sending" ? (!validId(item.attemptId)||!Number.isSafeInteger(item.leaseUntil)||item.leaseUntil<=0) :
       (item.attemptId!==null||item.leaseUntil!==null)) throw Error("INVALID_LEASE");
    if((item.status==="queued") !== (item.attempts===0)) throw Error("INVALID_ATTEMPTS");
    if(item.status==="failed_retryable" && item.attempts>=MAX_RETRIES) throw Error("INVALID_ATTEMPTS");
    if(item.status==="failed_terminal" && item.attempts!==MAX_RETRIES) throw Error("INVALID_ATTEMPTS");
    if(item.status==="conflict" ? (!Number.isSafeInteger(item.serverRevision)||item.serverRevision<1) : item.serverRevision!==null) throw Error("INVALID_CONFLICT");
    if(item.status==="acked" ? !validId(item.journalEntryId) : item.journalEntryId!==null) throw Error("INVALID_JOURNAL");
  }
  for(const n of s.nonces){if(!validId(n)||n.length<8||nonces.has(n)) throw Error("INVALID_NONCE"); nonces.add(n);}
  const actions=["enqueue","sending","failure","recover","conflict","stored_receipt","posted_journal"];
  const auditedNonces=new Set();
  for(const a of s.audit){
    if(!exact(a,["action","eventId","at","actor","nonce"])||!actions.includes(a.action)||!ids.has(a.eventId)||
       !Number.isSafeInteger(a.at)||a.at<0) throw Error("INVALID_AUDIT");
    if(["stored_receipt","posted_journal"].includes(a.action)){
      if(!tenantValid(a.actor)||!nonces.has(a.nonce)||auditedNonces.has(a.nonce)) throw Error("INVALID_AUDIT_ACK");
      auditedNonces.add(a.nonce);
    }else if(a.actor!==null||a.nonce!==null) throw Error("INVALID_AUDIT_LOCAL");
  }
  if(auditedNonces.size!==nonces.size) throw Error("INVALID_REPLAY_STATE");
  for(const item of s.events){
    const history=s.audit.filter(a=>a.eventId===item.envelope.eventId);
    if(history[0]?.action!=="enqueue"||history.filter(a=>a.action==="enqueue").length!==1||
       history.filter(a=>a.action==="sending").length!==item.attempts||
       (item.status==="acked")!==history.some(a=>a.action==="posted_journal")||
       (item.status==="stored_receipt"&&!history.some(a=>a.action==="stored_receipt"))) throw Error("INVALID_AUDIT_HISTORY");
    const last=history.at(-1)?.action;
    const expected={queued:"enqueue",sending:"sending",failed_retryable:["failure","recover"],failed_terminal:["failure","recover"],conflict:"conflict",stored_receipt:"stored_receipt",acked:"posted_journal"}[item.status];
    if(![].concat(expected).includes(last)) throw Error("INVALID_AUDIT_STATUS");
  }
  return s;
}

// One IndexedDB row per tenant. Compare the exact prior ciphertext inside the
// native readwrite transaction; resolve only on commit, not request success.
export function createIndexedDbSyncStorage() {
  const DB="finai-sp08-encrypted-sync-v2", STORE="snapshots";
  const open=()=>new Promise((resolve,reject)=>{
    const req=indexedDB.open(DB,1);
    req.onupgradeneeded=()=>req.result.createObjectStore(STORE);
    req.onerror=()=>reject(Error("SYNC_DB_OPEN_FAILED"));
    req.onsuccess=()=>resolve(req.result);
  });
  async function operation(tenant, write, expected, replacement){
    const db=await open();
    return new Promise((resolve,reject)=>{
      let tx;
      try{tx=write?db.transaction(STORE,"readwrite",{durability:"strict"}):db.transaction(STORE,"readonly");}
      catch(e){db.close();reject(e);return;}
      let result;
      const store=tx.objectStore(STORE), get=store.get(tenant);
      get.onsuccess=()=>{
        const prior=get.result??null;
        if(!write){result=prior;return;}
        result=prior===expected;
        if(result)store.put(replacement,tenant);
      };
      tx.oncomplete=()=>{db.close();resolve(result);};
      tx.onabort=()=>{db.close();reject(Error("SYNC_DB_ABORTED"));};
      tx.onerror=()=>{db.close();reject(Error("SYNC_DB_FAILED"));};
    });
  }
  return Object.freeze({read:tenant=>operation(tenant,false),compareAndSwap:(tenant,expected,replacement)=>operation(tenant,true,expected,replacement)});
}

// The ACK key is trusted deployment configuration (pinned SPKI, P-256), never
// obtained from the ACK, HTTP body or end-user UI. No production key is bundled.
export async function createPinnedSyncAckVerifier({serverOrigin,pinnedSpki}){
  const origin=new URL(serverOrigin);
  if(origin.protocol!=="https:"||origin.origin!==serverOrigin||!pinnedSpki) throw Error("INVALID_ACK_CONFIGURATION");
  const key=await crypto.subtle.importKey("spki",unb64(pinnedSpki,1024),{name:"ECDSA",namedCurve:"P-256"},false,["verify"]);
  return Object.freeze({
    async verify(tenant, envelope, ack) {
      if(!exact(ack,["serverOrigin","ackKind","ackNonce","tenantId","eventId","revision","payloadSha256","journalEntryId","signature"])||
         ack.serverOrigin!==serverOrigin||ack.tenantId!==tenant||ack.eventId!==envelope.eventId||
         ack.revision!==envelope.revision||ack.payloadSha256!==envelope.payloadSha256||
         !["stored_receipt","posted_journal"].includes(ack.ackKind)||!validId(ack.ackNonce)||ack.ackNonce.length<8||
         (ack.ackKind==="posted_journal"?!validId(ack.journalEntryId):ack.journalEntryId!==null)) return fail("ACK_INTEGRITY_MISMATCH");
      try{
        const endpoint=serverOrigin+"/api/me";
        const response=await fetch(endpoint,{credentials:"include",cache:"no-store",redirect:"error",headers:{Accept:"application/json"}});
        if(!response.ok||response.url!==endpoint) return fail("UNVERIFIED_SESSION");
        const {data}=await response.json();
        if(!Number.isSafeInteger(data?.id)||data.id<1||!Array.isArray(data.companies)||
           !data.companies.some(c=>Number.isSafeInteger(c?.id)&&String(c.id)===tenant)) return fail("UNVERIFIED_SESSION");
        const actor=String(data.id);
        const {signature,...signed}=ack;
        const bytes=unb64(signature,128);
        if(bytes.length!==64||!await crypto.subtle.verify({name:"ECDSA",hash:"SHA-256"},key,bytes,enc.encode(canonical({...signed,userId:actor})))) return fail("ACK_SIGNATURE_INVALID");
        return {ok:true,actor};
      }catch{return fail("ACK_VERIFICATION_FAILED");}
    }
  });
}

// Local unlock uses the existing vault passphrase policy; local audit actor is
// explicitly null, not a purported authenticated identity. Online ACKs require
// verification against the live session and trusted configured public key.
export async function openTransactionalSyncQueue({tenant,passphrase,storage=createIndexedDbSyncStorage(),ackConfig=null}={}){
  if(!tenantValid(tenant)||typeof passphrase!=="string"||passphrase.length<12||passphrase.length>128||
     typeof storage?.read!=="function"||typeof storage?.compareAndSwap!=="function") throw Error("INVALID_QUEUE_CONFIGURATION");
  const verifier=ackConfig?await createPinnedSyncAckVerifier(ackConfig):null;
  // Do not retain the passphrase once initial unlock succeeds. Reopening derives
  // the key again. Every writer compares the exact persisted ciphertext.
  let record=await storage.read(tenant), salt;
  if(record!==null){
    if(typeof record!=="string"||record.length>MAX_BYTES*2) throw Error("INVALID_ENCRYPTED_SNAPSHOT");
    const wrapper=JSON.parse(record);
    salt=unb64(wrapper.salt,32);
    if(salt.length!==16) throw Error("INVALID_SALT");
  }else salt=crypto.getRandomValues(new Uint8Array(16));
  const saltText=b64(salt), key=await deriveFieldKey(passphrase,salt);
  passphrase=null;
  async function decode(raw){
    if(raw===null) throw Error("SYNC_SNAPSHOT_MISSING");
    if(typeof raw!=="string"||raw.length>MAX_BYTES*2) throw Error("INVALID_ENCRYPTED_SNAPSHOT");
    const w=JSON.parse(raw);
    if(!exact(w,["format","tenant","salt","iv","ciphertext"])||w.format!==FORMAT||w.tenant!==tenant||w.salt!==saltText) throw Error("INVALID_ENCRYPTED_SNAPSHOT");
    const iv=unb64(w.iv,24), cipher=unb64(w.ciphertext,MAX_BYTES*2);
    if(iv.length!==12||cipher.length<16||cipher.length>MAX_BYTES+16) throw Error("INVALID_ENCRYPTED_SNAPSHOT");
    const plain=await crypto.subtle.decrypt({name:"AES-GCM",iv,additionalData:aad(tenant),tagLength:128},key,cipher);
    return validateState(JSON.parse(dec.decode(plain)),tenant);
  }
  async function encode(s){
    validateState(s,tenant);
    const plain=enc.encode(JSON.stringify(s));
    if(plain.length>MAX_BYTES) throw Error("SYNC_QUEUE_CAPACITY");
    const iv=crypto.getRandomValues(new Uint8Array(12));
    const cipher=await crypto.subtle.encrypt({name:"AES-GCM",iv,additionalData:aad(tenant),tagLength:128},key,plain);
    return JSON.stringify({format:FORMAT,tenant,salt:saltText,iv:b64(iv),ciphertext:b64(new Uint8Array(cipher))});
  }
  if(record===null){
    record=await encode(initial(tenant));
    if(!await storage.compareAndSwap(tenant,null,record)) throw Error("SYNC_UNLOCK_RACE_REOPEN");
  }
  await decode(record);
  const read=async()=>decode(await storage.read(tenant));
  const append=(state,action,eventId,actor=null,nonce=null)=>state.audit.push({action,eventId,at:Date.now(),actor,nonce});
  async function mutate(fn){
    const prior=await storage.read(tenant), state=await decode(prior);
    const result=await fn(state);
    if(!result.ok) return result;
    state.revision++;
    const next=await encode(state);
    if(!await storage.compareAndSwap(tenant,prior,next)) return fail("CONCURRENT_WRITE_RETRY");
    return structuredClone(result);
  }
  const find=(s,id)=>s.events.find(x=>x.envelope.eventId===id);
  function clearLease(item){item.attemptId=null;item.leaseUntil=null;}
  function retry(item,now){
    item.status=item.attempts>=MAX_RETRIES?"failed_terminal":"failed_retryable";
    item.retryAt=item.status==="failed_terminal"?0:now+2000*2**(item.attempts-1);
    clearLease(item);
  }
  return Object.freeze({
    async list(){return structuredClone((await read()).events);},
    async audit(){return structuredClone((await read()).audit);},
    async enqueue(envelope){
      let e;try{e=checkedEnvelope(envelope,tenant);}catch{return fail("INVALID_ENVELOPE");}
      return mutate(s=>{
        if(s.events.some(x=>x.envelope.eventId===e.eventId||x.envelope.idempotencyKey===e.idempotencyKey)) return fail("DUPLICATE_EVENT_REJECTED");
        const item={envelope:e,status:"queued",attempts:0,attemptId:null,leaseUntil:null,retryAt:0,serverRevision:null,journalEntryId:null};
        s.events.push(item);append(s,"enqueue",e.eventId);return good(item);
      });
    },
    async markSending(eventId){return mutate(s=>{
      const item=find(s,eventId), now=Date.now();
      if(!item||!["queued","failed_retryable"].includes(item.status)||item.attempts>=MAX_RETRIES||item.retryAt>now) return fail("INVALID_SEND_STATE");
      item.status="sending";item.attempts++;item.attemptId=crypto.randomUUID();item.leaseUntil=now+LEASE_MS;item.retryAt=0;
      append(s,"sending",eventId);return good(item);
    });},
    async recordFailure(eventId,attemptId){return mutate(s=>{
      const item=find(s,eventId);
      if(!item||item.status!=="sending"||item.attemptId!==attemptId) return fail("STALE_ATTEMPT");
      retry(item,Date.now());append(s,"failure",eventId);return good(item);
    });},
    async recoverExpired(){return mutate(s=>{
      const now=Date.now(), items=s.events.filter(x=>x.status==="sending"&&x.leaseUntil<=now);
      if(!items.length)return fail("NO_EXPIRED_LEASE");
      for(const item of items){retry(item,now);append(s,"recover",item.envelope.eventId);}
      return {ok:true,recovered:items.length};
    });},
    async recordConflict(eventId,attemptId,serverRevision){return mutate(s=>{
      const item=find(s,eventId);
      if(!item||item.status!=="sending"||item.attemptId!==attemptId||!Number.isSafeInteger(serverRevision)||serverRevision<1) return fail("INVALID_CONFLICT");
      item.status="conflict";item.serverRevision=serverRevision;clearLease(item);append(s,"conflict",eventId);return good(item);
    });},
    async applyAck(eventId,ack){
      if(!verifier)return fail("ACK_TRUST_NOT_CONFIGURED");
      // Defensive copy prevents async caller mutation after signature checking.
      let input;try{input=structuredClone(ack);}catch{return fail("INVALID_ACK");}
      return mutate(async s=>{
        const item=find(s,eventId);
        if(!item||!(item.status==="sending"||(item.status==="stored_receipt"&&input?.ackKind==="posted_journal")))return fail("INVALID_ACK_STATE");
        if(s.nonces.includes(input?.ackNonce))return fail("ACK_NONCE_REPLAYED");
        const verified=await verifier.verify(tenant,item.envelope,input);
        if(!verified.ok)return verified;
        s.nonces.push(input.ackNonce);
        item.status=input.ackKind==="posted_journal"?"acked":"stored_receipt";
        item.journalEntryId=input.journalEntryId;clearLease(item);
        append(s,input.ackKind,eventId,verified.actor,input.ackNonce);return good(item);
      });
    }
  });
}
