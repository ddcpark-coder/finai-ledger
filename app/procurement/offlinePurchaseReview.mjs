// Read-only synthetic review; no storage or financial mutation.
const need=v=>{if(!v)throw Error("Neveljaven sintetični nabavni primer.");};
const integer=v=>Number.isSafeInteger(v)&&v>=0;
const line=l=>{need(integer(l?.quantity)&&l.quantity>0&&l.quantity<=10000&&integer(l.unitCents)&&l.unitCents>0&&l.unitCents<=100000000&&[0,95,220].includes(l.taxPermille));return l;};
const amounts=l=>{const net=l.quantity*l.unitCents,tax=Math.floor((net*l.taxPermille+500)/1000);return {net,tax};};
export function reviewPurchaseCase(fixture,stageId){
 need(fixture?.schema==="finai.purchase.qa.v1"&&fixture.syntheticOnly===true&&fixture.currency==="EUR"&&Array.isArray(fixture.lines)&&fixture.lines.length>0&&fixture.lines.length<=100&&Array.isArray(fixture.stages));
 const stages=fixture.stages.filter(s=>s.id===stageId);need(stages.length===1);const stage=stages[0];
 need(Array.isArray(stage.received)&&Array.isArray(stage.invoice)&&stage.received.length===fixture.lines.length&&stage.invoice.length===fixture.lines.length&&typeof stage.confirmed==="boolean"&&integer(stage.allocatedCents));
 let net=0,tax=0,variance=false,short=false;
 const lines=fixture.lines.map((value,i)=>{
  const o=line(value),v=line(stage.invoice[i]),received=stage.received[i];need(integer(received)&&received<=o.quantity);
  const a=amounts(v);net+=a.net;tax+=a.tax;
  const differs=o.quantity!==v.quantity||o.unitCents!==v.unitCents||o.taxPermille!==v.taxPermille;
  variance||=differs;short||=received!==o.quantity;
  return {lineNo:i+1,ordered:o.quantity,received,invoiced:v.quantity,netCents:a.net,taxCents:a.tax,variance:differs};
 });
 const status=variance?"variance":short?"awaiting_receipts":"matched",grossCents=net+tax;
 need(Number.isSafeInteger(grossCents)&&stage.allocatedCents<=grossCents&&(!stage.confirmed?stage.allocatedCents===0:status==="matched"));
 const remainingCents=stage.confirmed?grossCents-stage.allocatedCents:null;
 return {stageId,status,lines,grossCents,allocatedCents:stage.allocatedCents,remainingCents,syntheticOnly:true,postingAllowed:false,paymentAllowed:false};
}
