"use client";
import {useState,useRef,useEffect} from "react";
import {deliverySample} from "./demoDeliveryProof.mjs";
import {scans} from "./demoQuantityScans.mjs";
import {proposeQuantities,approveQuantities,readQuantity,quantityPixels,reviewedQuantity} from "./demoQuantityReview.mjs";

export default function DemoQuantityReview({companyId,onReview=()=>{},busy=false}){
 const [proposal,setProposal]=useState(null);
 const [message,setMessage]=useState("");
 const doc=deliverySample(companyId);
 const [images,setImages]=useState(()=>scans[companyId]);
 const [entries,setEntries]=useState([]);
 const [failed,setFailed]=useState(null);
 const [capturing,setCapturing]=useState(false);
 const mounted=useRef(false);
 useEffect(()=>{mounted.current=true;return()=>{mounted.current=false}},[]);
 function clear(){setProposal(null);onReview(null)}
 async function capture(file,index){
  if(!file||busy||capturing)return;
  clear();setCapturing(true);
  let bitmap;
  try{
   if(!["image/jpeg","image/png","image/webp"].includes(file.type)||file.size>6000000)
    throw new Error("Uporabi testno sliko PNG, JPEG ali WebP do 6 MB.");
   bitmap=await createImageBitmap(file,{resizeWidth:480,resizeHeight:240});
   if(!mounted.current)return;
   const canvas=document.createElement("canvas");
   canvas.width=48;canvas.height=24;
   const ctx=canvas.getContext("2d");ctx.drawImage(bitmap,0,0,48,24);
   const rows=quantityPixels(ctx.getImageData(0,0,48,24).data);
   const qty=readQuantity(rows);
   const differs=qty!==doc.lines[index].quantity;
   setFailed(null);setImages(old=>old.map((v,i)=>i===index?rows:v));
   setMessage(differs?"Odstopanje od dobavnice. Preglej izvirnik in popravi samo napako prepoznave.":"Slika preverjena. Ponovno preberi in potrdi vse količine.");
  }catch(error){if(mounted.current){setFailed(index);setMessage("Zajem zavrnjen. "+error.message)}}
  finally{bitmap?.close();if(mounted.current)setCapturing(false)}
 }
 function review(approve){
  try{
   const next=approve?approveQuantities({...proposal,quantities:entries.map((entry,i)=>
     reviewedQuantity(entry.value,entry.unit,doc.lines[i].unit))},companyId,true)
     :{...proposeQuantities(companyId),quantities:images.map(readQuantity)};
   if(!approve)setEntries(next.quantities.map((value,i)=>({value:String(value),unit:doc.lines[i].unit})));
   setProposal(next);onReview(approve?next:null);
   setMessage(approve?"Količine potrjene za ta pogled. Brez knjiženja.":"Primerjaj vsako sliko s predlogom in dobavnico.");
  }catch(error){onReview(null);setMessage(error.message)}
 }
 return <details>
  <summary>Preveri količine s prepoznavo številk (OCR)</summary>
  <p>Vgrajene testne slike izbrane dobavnice. Zajemi samo izrez sintetične slike treh števk v razmerju 2 : 1. Slika ostane v pomnilniku. Pri zavrnitvi ostane prejšnji vzorec.</p>
  {images.map((rows,index)=><div key={index} className="row">
   <span>{doc.lines[index].description}</span>
   <svg width="96" height="48" viewBox="0 0 48 24" role="img" aria-label={"Slika količine za postavko "+(index+1)}>
    <rect width="48" height="24" fill="white"/>
    <path fill="black" d={rows.map((row,y)=>Array.from(row,(bit,x)=>bit==="1"?"M"+x+" "+y+"h1v1h-1Z":"").join("")).join("")}/>
   </svg>
   <label>Zajem testne količine {index+1}
    <input type="file" accept="image/png,image/jpeg,image/webp" capture="environment" disabled={busy||capturing||(failed!==null&&failed!==index)}
     onChange={event=>{const file=event.target.files?.[0];event.target.value="";capture(file,index)}}/>
   </label>
   {proposal&&!proposal.reviewed&&<><label>Preverjena količina {index+1}
    <input inputMode="decimal" maxLength={8} disabled={busy||capturing} value={entries[index].value}
     onChange={e=>setEntries(entries.map((v,i)=>i===index?{...v,value:e.target.value}:v))}/>
    </label>
    {doc.lines[index].unit==="m²"&&<select aria-label={"Enota za pregled "+(index+1)}
      disabled={busy||capturing} value={entries[index].unit}
      onChange={e=>setEntries(entries.map((v,i)=>i===index?{value:"",unit:e.target.value}:v))}>
      <option>m²</option><option>cm²</option></select>}
   </>}
   {proposal&&<span>{proposal.reviewed?"Potrjeno":"Predlog"} · {proposal.quantities[index]} {doc.lines[index].unit}</span>}
  </div>)}
  <p role="status">{message}</p>
  <div className="row">
   {failed!==null&&<button type="button" disabled={busy||capturing} onClick={()=>{setImages(scans[companyId]);setFailed(null);setMessage("Obnovljene so vgrajene slike.")}}>Ponastavi na testni vzorec</button>}
   {!proposal&&failed===null&&<button type="button" disabled={busy||capturing} onClick={()=>review(false)}>Preberi količine</button>}
   {proposal&&!proposal.reviewed&&<button type="button" disabled={busy||capturing} onClick={()=>review(true)}>Preveril sem vse količine in jih potrjujem</button>}
   {proposal&&<button type="button" disabled={busy||capturing} className="secondary" onClick={()=>{clear();setImages(scans[companyId]);setMessage("Pregled odstranjen.")}}>
    {proposal.reviewed?"Počisti pregled":"Zavrni predlog"}
   </button>}
  </div>
 </details>;
}
