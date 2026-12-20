"use client";
import {useState} from "react";
import {deliverySample} from "./demoDeliveryProof.mjs";
import {scans} from "./demoQuantityScans.mjs";
import {proposeQuantities,approveQuantities} from "./demoQuantityReview.mjs";

export default function DemoQuantityReview({companyId}){
 const [proposal,setProposal]=useState(null);
 const [message,setMessage]=useState("");
 const doc=deliverySample(companyId);
 function review(approve){
  try{
   const next=approve?approveQuantities(proposal,companyId,true):proposeQuantities(companyId);
   setProposal(next);
   setMessage(approve?"Količine potrjene za ta pogled. Brez knjiženja.":"Primerjaj vsako sliko s predlogom in dobavnico.");
  }catch(error){setProposal(null);setMessage(error.message)}
 }
 return <details>
  <summary>Preveri količine s prepoznavo številk (OCR)</summary>
  <p>Vgrajene testne slike izbrane dobavnice. Pregled velja le za ta pogled in ne spremeni dobavnice.</p>
  {scans[companyId].map((rows,index)=><div key={index} className="row">
   <span>{doc.lines[index].description}</span>
   <svg width="96" height="48" viewBox="0 0 48 24" role="img" aria-label={"Slika količine za postavko "+(index+1)}>
    <rect width="48" height="24" fill="white"/>
    <path fill="black" d={rows.map((row,y)=>Array.from(row,(bit,x)=>bit==="1"?"M"+x+" "+y+"h1v1h-1Z":"").join("")).join("")}/>
   </svg>
   {proposal&&<span>{proposal.reviewed?"Potrjeno":"Predlog"} · {proposal.quantities[index]} {doc.lines[index].unit}</span>}
  </div>)}
  <p role="status">{message}</p>
  <div className="row">
   {!proposal&&<button type="button" onClick={()=>review(false)}>Preberi količine</button>}
   {proposal&&!proposal.reviewed&&<button type="button" onClick={()=>review(true)}>Preveril sem vse količine in jih potrjujem</button>}
   {proposal&&<button type="button" className="secondary" onClick={()=>{setProposal(null);setMessage("Pregled odstranjen.")}}>
    {proposal.reviewed?"Počisti pregled":"Zavrni predlog"}
   </button>}
  </div>
 </details>;
}
