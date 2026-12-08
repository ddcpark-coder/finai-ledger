// Synthetic scenario only; no actual approvals, statutory rates or API.
export const INITIAL_TRIP=Object.freeze({distanceMeters:250000,rateCentsPerKm:40,days:2,dailyCents:2000,extraCents:6500,advanceCents:10000,budgetCents:20500,maxDistanceMeters:250000});
export function travelPreview(input){
 const keys=Object.keys(INITIAL_TRIP);
 if(!input||keys.some(k=>!Number.isSafeInteger(input[k])||input[k]<0)||input.days<1||input.days>30||input.distanceMeters>10000000||input.maxDistanceMeters>10000000||input.rateCentsPerKm>200||input.dailyCents>20000||input.extraCents>30000000||input.advanceCents>100000000||input.budgetCents>100000000)throw Error("Neveljavni demo podatki.");
 const mileageCents=Math.floor((input.distanceMeters*input.rateCentsPerKm+500)/1000);
 const dailyAllowanceCents=input.days*input.dailyCents,totalCents=mileageCents+dailyAllowanceCents+input.extraCents;
 const payableCents=Math.max(0,totalCents-input.advanceCents),refundDueCents=Math.max(0,input.advanceCents-totalCents);
 return {mileageCents,dailyAllowanceCents,totalCents,payableCents,refundDueCents,withinBudget:totalCents>0&&totalCents<=input.budgetCents&&input.advanceCents<=input.budgetCents&&input.distanceMeters<=input.maxDistanceMeters,syntheticOnly:true,paymentAllowed:false};
}
export function travelTransition(status,action,input){
 const next={draft:{request:"requested"},requested:{approve:"approved",reject:"rejected"},approved:{submit:"submitted"},submitted:{approveClaim:"claimApproved"},claimApproved:{matchJournal:"journalMatched"},journalMatched:{matchSettlement:"settlementMatched"}};
 const target=next[status]?.[action];
 if(!target||(["request","submit"].includes(action)&&!travelPreview(input).withinBudget))throw Error("Nedovoljen demo prehod.");
 return target;
}
