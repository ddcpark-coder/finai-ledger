import {test} from "node:test";
import assert from "node:assert/strict";
import {createHash} from "node:crypto";
import {PDFDocument} from "pdf-lib";
import {validDocument,validStrokes,verifyScreenEvidence,buildScreenEvidencePdf} from "../app/lib/screenDeliveryEvidence.mjs";

const doc={companyId:3,deliveryId:42,number:"SYN-DN-81",salesOrderId:11,date:"2026-11-12",quantities:Array(26).fill(2),sourceFingerprint:"a".repeat(64)};
const meta={format:"finai-synthetic-screen-mark-v1",document:doc,actorId:7,recordedAt:"2026-12-02T19:00:00Z",strokes:[[[100,700],[350,200],[600,700]]],syntheticOnly:true,receiptSigned:false,qualified:false};
const proof={...meta,evidenceSha256:createHash("sha256").update(JSON.stringify(meta)).digest("hex")};
test("synthetic screen evidence rejects invalid geometry, tenant and changed content",async()=>{
 assert.equal(validDocument(doc,3,42),true);
 assert.equal(validDocument(doc,4,42),false);
 assert.equal(validStrokes(meta.strokes),true);
 for(const strokes of [[],[[[0,0],[1,1]]],[[[0,0],[1001,0]]],[[[0,0],[1.5,100]]],[Array(513).fill([0,0])]])
  assert.equal(validStrokes(strokes),false);
 assert.equal(await verifyScreenEvidence(proof,doc),true);
 for(const modified of [{...proof,actorId:8},{...proof,qualified:true},{...proof,receiptSigned:true},{...proof,strokes:[[[0,0],[100,100]]]}])
  assert.equal(await verifyScreenEvidence(modified,doc),false);
 assert.equal(await verifyScreenEvidence(proof,{...doc,quantities:[3]}),false);
});
test("unsigned synthetic PDF supports multiple pages and refuses tampered evidence",async()=>{
 const bytes=await buildScreenEvidencePdf(proof,doc);
 const pdf=await PDFDocument.load(bytes);
 assert.equal(pdf.getPageCount(),2);
 assert.match(pdf.getSubject(),/NOT a legally or cryptographically signed PDF/);
 assert.ok(pdf.getKeywords().includes(proof.evidenceSha256));
 await assert.rejects(buildScreenEvidencePdf({...proof,evidenceSha256:"b".repeat(64)},doc));
});
test("mixed delivery preserves PHP evidence digest and ordered units across screen and PDF",async()=>{
 const document={...doc,quantities:[2,5],units:["kos","m²"]};
 const data={...meta,document};
 const evidenceSha256=createHash("sha256").update(JSON.stringify(data).replaceAll("²","\\u00b2")).digest("hex");
 const evidence={...data,evidenceSha256};
 assert.equal(await verifyScreenEvidence(evidence,document),true);
 assert.equal(await verifyScreenEvidence(evidence,{...document,units:["m²","kos"]}),false);
 for(const units of [["kos"],["kos","kg"],["kos","kos"]])assert.equal(validDocument({...document,units},3,42),false);
 const pdf=await PDFDocument.load(await buildScreenEvidencePdf(evidence,document));
 assert.equal(pdf.getPageCount(),1);
});
