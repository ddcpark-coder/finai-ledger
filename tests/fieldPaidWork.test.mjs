import {test} from 'node:test';
import assert from 'node:assert/strict';
import {randomUUID} from 'node:crypto';
import {readFileSync} from 'node:fs';
import {paidSale,sealWork,unsealWork} from '../app/field/paidWork.mjs';
const sample=JSON.parse(readFileSync(new URL('./fixtures/sp02-paid-sale.json', import.meta.url)));
test('same cent results, half-cent rounding, limits and negative inputs',()=>{
  assert.deepEqual(paidSale(sample),sample.expected);
  assert.equal(paidSale({...sample,quantity:1,unit_price_cents:5,vat_bps:1000}).output_tax_cents,1);
  for(const bad of [{quantity:0},{unit_cost_cents:0.1},{vat_bps:10001},{unit_price_cents:'7500'},{quantity:200,unit_price_cents:10000000}])
    assert.throws(()=>paidSale({...sample,...bad}));
});
test('encrypted work order rejects another tenant, wrong passphrase, substitution and damaged bytes',async()=>{
  const code='SYN-012',phrase=randomUUID();
  const work={code,input:sample,barcode:'TEST-012'};
  const row=await sealWork(1,work,phrase);
  assert.deepEqual((await unsealWork(1,code,row,phrase)).totals,sample.expected);
  await assert.rejects(unsealWork(1,code,row,randomUUID()));
  await assert.rejects(unsealWork(2,code,row,phrase));
  await assert.rejects(unsealWork(1,'SYN-100',row,phrase));
  await assert.rejects(sealWork(1,{...work,proof:{demoOnly:true}},phrase));
  new Uint8Array(row.cipher)[0]^=1;
  await assert.rejects(unsealWork(1,code,row,phrase));
});
