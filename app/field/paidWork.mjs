import {verifyDemoDelivery,deliverySample} from '../documents/demoDeliveryProof.mjs';
import {deriveFieldKey} from '../documents/mobileProofVault.mjs';

const encoder=new TextEncoder();
const format='finai-sp02-work-v1';
function check(ok) { if(!ok) throw new Error('Neveljaven nalog, podjetje ali dokazilo.'); }
export function paidSale({quantity:q,unit_cost_cents:c,unit_price_cents:p,vat_bps:b}) {
  check([q,c,p,b].every(Number.isSafeInteger) && q>=1 && q<=200 && c>=1 && p>=1 &&
    c<=10000000 && p<=10000000 && q*c<=1000000000 && q*p<=1000000000 && b>=0 && b<=10000);
  const vat=n=>Math.floor((n*b+5000)/10000);
  const input=vat(q*c),output=vat(q*p);
  const turnover=2*(q*c+input+q*p+output)+q*c;
  return {purchase_cents:q*c,revenue_cents:q*p,input_tax_cents:input,output_tax_cents:output,
    tax_due_cents:output-input,net_cash_cents:q*p+output-q*c-input,result_cents:q*p-q*c,
    debit_cents:turnover,credit_cents:turnover};
}
async function address(company,code){
  deliverySample(company);
  check(typeof code==='string' && /^SYN-[A-Z0-9_-]{1,48}$/.test(code));
  return [...new Uint8Array(await crypto.subtle.digest('SHA-256',encoder.encode([format,company,code].join('|'))))]
    .map(v=>v.toString(16).padStart(2,'0')).join('');
}
async function validated(work,company,code) {
  check(work?.format===format && work.company===company && work.code===code &&
    /^[A-Za-z0-9._-]{1,64}$/.test(work.barcode) && typeof work.barcode==='string' &&
    (work.photo===null || (typeof work.photo==='string' && work.photo.length<=1200000 &&
      /^data:image\/jpeg;base64,\/9j\/[a-zA-Z0-9+/=]+$/.test(work.photo))) &&
    (!work.proof || await verifyDemoDelivery(work.proof,company)) &&
    JSON.stringify(work.totals)===JSON.stringify(paidSale(work.input)));
  return work;
}
export async function sealWork(company,{code,barcode,input,photo=null,proof=null},phrase) {
  const id=await address(company,code);
  const work=await validated({format,company,code,barcode,input,photo,proof,totals:paidSale(input)},company,code);
  const salt=crypto.getRandomValues(new Uint8Array(16)),iv=crypto.getRandomValues(new Uint8Array(12));
  const key=await deriveFieldKey(phrase,salt);
  const raw=encoder.encode(JSON.stringify(work));
  check(raw.byteLength<=2000000);
  try {
    const cipher=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:encoder.encode(id)},key,raw);
    return {id,salt,iv,cipher};
  } finally { raw.fill(0); }
}
export async function unsealWork(company,code,row,phrase) {
  const id=await address(company,code);
  check(row?.id===id && row.salt?.length===16 && row.iv?.length===12 && row.cipher?.byteLength<=2000016);
  const key=await deriveFieldKey(phrase,row.salt);
  const raw=new Uint8Array(await crypto.subtle.decrypt({name:'AES-GCM',iv:row.iv,additionalData:encoder.encode(id)},key,row.cipher));
  try { return await validated(JSON.parse(new TextDecoder().decode(raw)),company,code); }
  finally { raw.fill(0); }
}
async function store(id,row) {
  return new Promise((resolve,reject)=>{
    const req=indexedDB.open(format,1);
    req.onupgradeneeded=()=>req.result.createObjectStore('work',{keyPath:'id'});
    req.onerror=()=>reject(req.error);
    req.onsuccess=()=>{
      const db=req.result,tx=db.transaction('work',row?'readwrite':'readonly');
      const table=tx.objectStore('work');
      const op=row?table.add(row):table.get(id);
      tx.oncomplete=()=>{db.close();resolve(op.result);};
      tx.onabort=()=>{db.close();reject(tx.error);};
    };
  });
}
export async function saveWork(company,work,phrase) {
  const sealed=await sealWork(company,work,phrase);
  return store(sealed.id,sealed);
}
export async function loadWork(company,code,phrase) {
  return unsealWork(company,code,await store(await address(company,code)),phrase);
}
