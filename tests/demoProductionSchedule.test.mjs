import test from "node:test";
import assert from "node:assert/strict";
import {initialDemoSchedule,moveDemoOperation,demoCapacity,minuteLabel,demoDates} from "../app/projects/demoProductionSchedule.mjs";
test("daily weighted capacity excludes breaks and filters machines",()=>{
  const ops=initialDemoSchedule(),p=demoCapacity(ops,demoDates[0]);
  assert.equal(p.capacity,1260);assert.equal(p.busy,540);assert.equal(p.free,720);
  assert.equal(p.utilization,42.86);assert.equal(p.operationCount,4);
  assert.equal(demoCapacity(ops,demoDates[0],"SYN-M-1").busy,240);
  assert.equal(minuteLabel(780),"13:00");
});
test("move preserves duration and original fixture while updating daily totals",()=>{
  const ops=initialDemoSchedule();
  const next=moveDemoOperation(ops,"SYN-OP-102",{date:demoDates[1],machine:"SYN-M-1",start:480});
  assert.equal(ops[1].date,demoDates[0]);assert.equal(next[1].end,600);
  assert.equal(demoCapacity(next,demoDates[0]).busy,420);
  assert.equal(demoCapacity(next,demoDates[1]).busy,300);
});
test("reject breaks, machine overlap, same-order overlap and invalid resources",()=>{
  const ops=initialDemoSchedule();
  for(const candidate of [
    {date:demoDates[0],machine:"SYN-M-1",start:660},
    {date:demoDates[0],machine:"SYN-M-1",start:480},
    {date:demoDates[0],machine:"SYN-M-3",start:600},
    {date:demoDates[0],machine:"SYN-M-9",start:480},
    {date:"2026-12-05",machine:"SYN-M-1",start:480},
  ])assert.throws(()=>moveDemoOperation(ops,"SYN-OP-102",candidate));
  assert.throws(()=>moveDemoOperation(ops,"SYN-OP-103",{date:demoDates[0],machine:"SYN-M-2",start:480}));
  assert.equal(ops[1].start,780);
});
