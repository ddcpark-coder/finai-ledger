export function reviewAdvanceCase(fixture,step){
 const fail=()=>{throw Error("Invalid synthetic advance scenario")};
 const cents=n=>Number.isSafeInteger(n)&&n>=0;
 if(fixture?.schema!=="finai.advance.clearing.qa.v1"||fixture.syntheticOnly!==true||fixture.currency!=="EUR"||
   !cents(fixture.grossCents)||!cents(fixture.advanceCents)||fixture.advanceCents<1||fixture.advanceCents>fixture.grossCents||
   !Array.isArray(fixture.steps)||fixture.steps.length<1||fixture.steps.length>100||
   !Number.isInteger(step)||step<0||step>fixture.steps.length)fail();
 let remaining=fixture.grossCents,cleared=0,paid=0,state="unapplied";const history=[];
 fixture.steps.forEach((s,i)=>{
  if(!cents(s.amountCents)||s.amountCents<1)fail();
  if(s.kind==="clear"){
   if(state!=="unapplied"||s.amountCents!==fixture.advanceCents||s.amountCents>remaining)fail();
   state="applied";cleared=s.amountCents;remaining-=cleared;
  }else if(s.kind==="reverse"){
   if(state!=="applied"||s.amountCents!==cleared)fail();
   remaining+=cleared;cleared=0;state="reversed";
  }else if(s.kind==="payment"){
   if(s.amountCents>remaining)fail();
   remaining-=s.amountCents;paid+=s.amountCents;
  }else fail();
  if(!cents(remaining)||remaining!==fixture.grossCents-paid-cleared||remaining!==s.expectedRemainingCents)fail();
  history.push({step:i+1,kind:s.kind,amountCents:s.amountCents,remainingCents:remaining,clearedCents:cleared,paidCents:paid,state});
 });
 return {grossCents:fixture.grossCents,advanceCents:fixture.advanceCents,
  ...(step===0?{step:0,remainingCents:fixture.grossCents,clearedCents:0,paidCents:0,state:"unapplied"}:history[step-1]),
  history:history.slice(0,step),syntheticOnly:true,postingAllowed:false,paymentAllowed:false};
}
