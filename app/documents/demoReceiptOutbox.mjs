// Synthetic-only manual outbox. No real invoices, identity, sync workers or background POSTs.
// Fixed demo company/document pairs guard against cross-company queue operations.
import {deliverySample} from "./demoDeliveryProof.mjs";
import {decryptDemoProof} from "./mobileProofVault.mjs";
import {sha256SyncHex} from "../lib/sha256Sync.mjs";

const DB_NAME="finai-synthetic-receipt-outbox-v2";
const STORE="pending";
const UUID=/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const validExpected=n=>Number.isSafeInteger(n)&&n>=0&&n<=2147483646;
export const SYNC_STATE=Object.freeze({
 queued:"queued",conflict:"conflict",acknowledged:"acknowledged",matched:"matched"
});

export function demoOutboxKey(companyId){
 const sample=deliverySample(companyId);
 return companyId+":"+sample.id;
}
export function validateDemoEnvelope(envelope,companyId){
 const doc=deliverySample(companyId);
 if(!envelope||envelope.format!=="finai-mobile-synthetic-vault-v1"||
  envelope.companyId!==companyId||envelope.documentId!==doc.id||
  envelope.version!==1||envelope.iterations!==250000||
  typeof envelope.salt!=="string"||typeof envelope.iv!=="string"||
  typeof envelope.ciphertext!=="string"||envelope.ciphertext.length<64||
  envelope.ciphertext.length>220000||
  Object.keys(envelope).sort().join("|")!=="ciphertext|companyId|documentId|format|iterations|iv|salt|version")
  throw new Error("Šifrirani paket ni veljaven za izbrano sintetično podjetje.");
 return doc;
}
export function createDemoPending(envelope,companyId,{uuid=crypto.randomUUID(),createdAt=new Date().toISOString(),expectedVersion=0}={}){
 const sample=validateDemoEnvelope(envelope,companyId);
 if(!validExpected(expectedVersion))throw new Error("Neveljavna verzija dogodka.");
 if(typeof uuid!=="string"||!UUID.test(uuid))
  throw new Error("Neveljaven ID demonstracijskega dogodka.");
 return {
  id:demoOutboxKey(companyId),companyId,documentId:sample.id,
  state:SYNC_STATE.queued,createdAt,
  clientEventId:uuid,expectedVersion,serverVersion:null,
  envelope:structuredClone(envelope)
 };
}
export function assertDemoPending(record,companyId){
 const sample=deliverySample(companyId);
 if(!record||record.id!==demoOutboxKey(companyId)||
  record.companyId!==companyId||record.documentId!==sample.id||
  !Object.values(SYNC_STATE).includes(record.state)||
  (record.serverVersion!==null&&(!Number.isSafeInteger(record.serverVersion)||record.serverVersion<0))||
  !validExpected(record.expectedVersion)||
  typeof record.clientEventId!=="string"||!UUID.test(record.clientEventId)||
  typeof record.createdAt!=="string"||!Number.isFinite(Date.parse(record.createdAt))||
  (record.state===SYNC_STATE.queued&&record.serverVersion!==null)||
  (record.state===SYNC_STATE.acknowledged&&record.serverVersion!==record.expectedVersion+1)||
  ([SYNC_STATE.conflict,SYNC_STATE.matched].includes(record.state)&&record.serverVersion===null)||
  (record.state===SYNC_STATE.matched&&record.serverVersion<=record.expectedVersion))
  throw new Error("Zapis čakalne vrste ne pripada izbranemu podjetju.");
 validateDemoEnvelope(record.envelope,companyId);
 return record;
}
export function syncRequestPayload(record,companyId){
 const pending=assertDemoPending(record,companyId);
 if(pending.state!==SYNC_STATE.queued)
  throw new Error("Konfliktnega oziroma potrjenega zapisa ni mogoče samodejno poslati.");
 return {client_event_id:pending.clientEventId,expected_version:pending.expectedVersion,
  envelope:pending.envelope};
}
export function markSyncConflict(record,companyId,serverVersion){
 const pending=assertDemoPending(record,companyId);
 if(pending.state!==SYNC_STATE.queued)throw new Error("Dogodek ni več v vrsti.");
 if(!Number.isSafeInteger(serverVersion)||serverVersion<0)
  throw new Error("Napačen odgovor o verziji na strežniku.");
 return {...pending,state:SYNC_STATE.conflict,serverVersion};
}
// Manual conflict review NEVER issues a POST or asserts that our original UUID
// was acknowledged. It only recognizes identical ciphertext at the exact
// already-observed server revision. Divergent or moving revisions stay blocked.
function checkedConflict(record,companyId,remote){
 const pending=assertDemoPending(record,companyId);
 if(pending.state!==SYNC_STATE.conflict)
  throw new Error("Pregled je dovoljen samo za konfliktni sintetični dogodek.");
 if(!remote||remote.company_id!==companyId||
  remote.document_id!==pending.documentId||
  remote.demo_only!==true||remote.real_sync_enabled!==false||
  !Number.isSafeInteger(remote.version)||
  remote.version!==pending.serverVersion||
  remote.version<=pending.expectedVersion)
  throw new Error("Strežniška različica se je spremenila; konflikt ostane odprt.");
 validateDemoEnvelope(remote.envelope,companyId);
 return pending;
}
export function reviewIdenticalDemoConflict(record,companyId,remote){
 const pending=checkedConflict(record,companyId,remote);
 if(JSON.stringify(remote.envelope)!==JSON.stringify(pending.envelope))
  throw new Error("Šifrirani kopiji se razlikujeta; obdrži lokalni dogodek za ročni pregled.");
 // Matched is deliberately NOT acknowledged: no delivery ACK for clientEventId.
 return {...pending,state:SYNC_STATE.matched};
}
export function markSyncAccepted(record,companyId,ack){
 const pending=assertDemoPending(record,companyId);
 if(pending.state!==SYNC_STATE.queued)throw new Error("Dogodek je že zaključen.");
 if(!ack||ack.company_id!==companyId||ack.document_id!==pending.documentId||
  ack.business_document_created!==false||ack.real_sync_enabled!==false||
  ack.demo_only!==true||ack.encrypted_demo_envelope_stored!==true||
  ack.client_event_id!==pending.clientEventId||ack.expected_version!==pending.expectedVersion||
  ack.payload_sha256!==sha256SyncHex(JSON.stringify(pending.envelope))||
  typeof ack.already_received!=="boolean"||
  !Number.isSafeInteger(ack.version)||ack.version!==pending.expectedVersion+1)
  throw new Error("Strežnik ni vrnil preverljive sintetične potrditve.");
 return {...pending,state:SYNC_STATE.acknowledged,serverVersion:ack.version};
}
function openDb(){
 if(typeof indexedDB==="undefined")throw new Error("Lokalna čakalna vrsta ni dosegljiva.");
 return new Promise((resolve,reject)=>{
  const req=indexedDB.open(DB_NAME,1);
  req.onupgradeneeded=()=>{
   if(!req.result.objectStoreNames.contains(STORE))
    req.result.createObjectStore(STORE,{keyPath:"id"});
  };
  req.onerror=()=>reject(new Error("Lokalne čakalne vrste ni mogoče odpreti."));
  req.onsuccess=()=>resolve(req.result);
 });
}
async function operation(companyId,mode,handler){
 const key=demoOutboxKey(companyId);
 const db=await openDb();
 return new Promise((resolve,reject)=>{
  const tx=db.transaction(STORE,mode);
  let value, failure;
  const get=tx.objectStore(STORE).get(key);
  get.onsuccess=()=>{
   try{
    const current=get.result?.value??null;
    value=handler(tx.objectStore(STORE),key,current);
   }catch(error){failure=error;tx.abort();reject(error);}
  };
  get.onerror=()=>{reject(new Error("Lokalni zapis ni dosegljiv."));};
  tx.oncomplete=()=>{db.close();resolve(value)};
  tx.onerror=()=>{db.close();reject(failure??new Error("Lokalna transakcija ni uspela."))};
  tx.onabort=()=>{db.close();reject(failure??new Error("Lokalna transakcija je bila preklicana."))};
 });
}
export async function readDemoOutbox(companyId){
 return operation(companyId,"readonly",(_store,_key,current)=>{
  if(current)assertDemoPending(current,companyId);
  return current;
 });
}
export async function queueEncryptedDemoProof(envelope,companyId,expectedVersion,passphrase){
 await decryptDemoProof(envelope,companyId,passphrase);
 const planned=createDemoPending(envelope,companyId,{expectedVersion});
 return operation(companyId,"readwrite",(store,key,current)=>{
  if(current){
   assertDemoPending(current,companyId);
   if(JSON.stringify(current.envelope)===JSON.stringify(envelope)&&current.expectedVersion===expectedVersion)return current;
   throw new Error("Za to podjetje že obstaja drugačen zahtevek. Najprej ga ročno razreši.");
  }
  store.put({id:key,value:planned});
  return planned;
 });
}
// Import only an untouched, encrypted QUEUED synthetic event from a portable
// package. Preserve its original UUID and expected revision; never overwrite
// an existing conflicting local outbox or silently resume a POST.
export async function importEncryptedDemoPending(record,companyId,passphrase){
 assertDemoPending(record,companyId);
 await decryptDemoProof(record.envelope,companyId,passphrase);
 if(record.state!==SYNC_STATE.queued||record.serverVersion!==null)
  throw new Error("Uvoz dovoljuje samo lokalno čakajoče demo dogodke.");
 if(typeof record.createdAt!=="string"||
  !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/.test(record.createdAt)||
  Number.isNaN(Date.parse(record.createdAt)))
  throw new Error("Čas lokalnega sintetičnega dogodka ni veljaven.");
 return operation(companyId,"readwrite",(store,key,current)=>{
  if(current){
   assertDemoPending(current,companyId);
   if(JSON.stringify(current)===JSON.stringify(record))return current;
   throw new Error("Obstoječi dogodek ni enak. Uvoz ne sme prepisati lokalnih sprememb.");
  }
  const saved=structuredClone(record);
  store.put({id:key,value:saved});
  return saved;
 });
}

export async function updateDemoOutbox(record,companyId,passphrase){
 assertDemoPending(record,companyId);
 await decryptDemoProof(record.envelope,companyId,passphrase);
 return operation(companyId,"readwrite",(store,key,current)=>{
  if(!current||current.clientEventId!==record.clientEventId||
   current.expectedVersion!==record.expectedVersion||
   JSON.stringify(current.envelope)!==JSON.stringify(record.envelope)||
   !(current.state===SYNC_STATE.queued &&
      [SYNC_STATE.acknowledged,SYNC_STATE.conflict].includes(record.state) ||
     current.state===SYNC_STATE.conflict &&
      record.state===SYNC_STATE.matched &&
      current.serverVersion===record.serverVersion))
   throw new Error("Čakalna vrsta se je vmes spremenila; osveži status.");
  store.put({id:key,value:record});
  return record;
 });
}
export async function discardDemoOutbox(companyId,expectedEventId,passphrase){
 const prior=await readDemoOutbox(companyId);
 if(!prior)return false;
 if(prior.clientEventId!==expectedEventId)throw new Error("Dogodek se je vmes spremenil.");
 await decryptDemoProof(prior.envelope,companyId,passphrase);
 return operation(companyId,"readwrite",(store,key,current)=>{
  if(!current)return false;
  if(JSON.stringify(current)!==JSON.stringify(prior))
   throw new Error("Nov dogodkovni zahtevek ni bil izbrisan.");
  store.delete(key);
  return true;
 });
}

// Preserve original UUID across failed network attempts. A 409 is the *only*
// reason to mark conflict; never pre-GET because the server can idempotently
// acknowledge a write that succeeded before an acknowledgment was lost.
export async function transmitDemoOutbox(record,companyId,client){
 const pending=structuredClone(assertDemoPending(record,companyId));
 const payload=syncRequestPayload(pending,companyId);
 try{
  const ack=await client.upload(companyId,{
   eventId:payload.client_event_id,expectedVersion:payload.expected_version,
   envelope:structuredClone(payload.envelope)
  });
  return markSyncAccepted(pending,companyId,ack);
 }catch(error){
  if(error?.status!==409)throw error;
  const remote=await client.latest(companyId);
  if(remote?.company_id!==companyId||remote?.document_id!==pending.documentId||
     remote?.demo_only!==true||remote?.real_sync_enabled!==false)
   throw new Error("Stanja konflikta ni mogoče preveriti.");
  return markSyncConflict(pending,companyId,remote.version);
 }
}

// The production-disabled transport's pure protocol helper remains independently
// testable. UI actions must use the authenticated wrapper before any network call.
export async function transmitAuthenticatedDemoOutbox(record,companyId,passphrase,client){
 const pending=structuredClone(assertDemoPending(record,companyId));
 await decryptDemoProof(pending.envelope,companyId,passphrase);
 return transmitDemoOutbox(pending,companyId,client);
}

// A new event requires two authenticated snapshots, explicit operator choice
// and a fresh read. The separate manual upload still enforces expectedVersion.
export async function requeueReviewedConflict(record,companyId,password,client,chooseLocal){
 const prior=structuredClone(assertDemoPending(record,companyId));
 if(prior.state!==SYNC_STATE.conflict)throw new Error("Dogodek ni v konfliktu.");
 const local=await decryptDemoProof(prior.envelope,companyId,password);
 const remote=structuredClone(await client.latest(companyId));
 checkedConflict(prior,companyId,remote);
 const server=await decryptDemoProof(remote.envelope,companyId,password);
 if(local.evidenceSha256===server.evidenceSha256)
  throw new Error("Dokazili sta vsebinsko enaki. Ponovno pošiljanje je blokirano.");
 const summary=({signer,signedAt,evidenceSha256})=>({signer,signedAt,evidenceSha256});
 if(await chooseLocal({local:summary(local),server:summary(server),
    documentId:prior.documentId,version:remote.version})!==true)return null;
 const latest=await client.latest(companyId);
 checkedConflict(prior,companyId,latest);
 if(JSON.stringify(latest.envelope)!==JSON.stringify(remote.envelope))
  throw new Error("Strežniška kopija se je spremenila. Ponovi pregled.");
 const next=createDemoPending(prior.envelope,companyId,{expectedVersion:remote.version});
 return operation(companyId,"readwrite",(store,key,current)=>{
  if(JSON.stringify(current)!==JSON.stringify(prior))
   throw new Error("Lokalna vrsta se je spremenila. Ponovi pregled.");
  // Retain both sealed versions and the UUID link atomically, never plaintext.
  store.add({id:key+":review:"+next.clientEventId,value:{
   prior,serverEnvelope:remote.envelope,replacementId:next.clientEventId,reviewedAt:next.createdAt
  }});
  store.put({id:key,value:next});
  return next;
 });
}

