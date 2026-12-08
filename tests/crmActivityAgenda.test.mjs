import test from "node:test";
import assert from "node:assert/strict";
import {initialCrm360,applyCrm360,crmActivityAgenda} from "../app/crm/crm360Session.mjs";
const add=(s,dueDate)=>applyCrm360(s,s.companyId,{type:"activity.add",dealId:s.contacts[0].dealId,contactId:s.contacts[0].id,kind:"Naloga",subject:"Sintetični nadaljnji stik",dueDate});
test("agenda groups deadlines and completed activities without mutating input",()=>{
 let s=initialCrm360(1);
 for(const d of ["2026-12-07","2026-12-08","2026-12-10",null])s=add(s,d);
 let a=crmActivityAgenda(s,1,"2026-12-08");
 assert.deepEqual(Object.values(a).map(x=>x.length),[1,1,1,1,0]);
 const first=s.activities[0];
 s=applyCrm360(s,1,{type:"activity.reschedule",activityId:first.id,expectedVersion:1,dueDate:"2026-12-11"});
 assert.equal(s.activities[0].version,2);
 assert.throws(()=>applyCrm360(s,1,{type:"activity.complete",activityId:first.id,expectedVersion:1,completedDate:"2026-12-08",confirmed:true}));
 s=applyCrm360(s,1,{type:"activity.complete",activityId:first.id,expectedVersion:2,completedDate:"2026-12-08",confirmed:true});
 a=crmActivityAgenda(s,1,"2026-12-08");
 assert.deepEqual(Object.values(a).map(x=>x.length),[0,1,1,1,1]);
 assert.equal(s.activities[0].completedDate,"2026-12-08");
 assert.equal(s.events.at(-1).action,"activity.complete");
 assert.throws(()=>applyCrm360(s,1,{type:"activity.reschedule",activityId:first.id,expectedVersion:3,dueDate:null}));
 assert.equal(initialCrm360(1).activities.length,0);
});
test("reject invalid dates, foreign companies and unconfirmed completion",()=>{
 const s=add(initialCrm360(1),"2026-12-08");
 assert.throws(()=>add(s,"2026-02-30"));
 assert.throws(()=>crmActivityAgenda(s,2,"2026-12-08"));
 assert.throws(()=>crmActivityAgenda(s,1,"2026-13-01"));
 assert.throws(()=>applyCrm360(s,1,{type:"activity.complete",activityId:s.activities[0].id,expectedVersion:1,completedDate:"2026-12-08",confirmed:false}));
 assert.equal(crmActivityAgenda(initialCrm360(2),2,"2026-12-08").today.length,0);
});
