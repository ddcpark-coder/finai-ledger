"use client";
import {useEffect,useState} from "react";
import {fetchCompanyMembers} from "../lib/authGateway";

const roles={owner:"Lastnik",admin:"Administrator",accountant:"Računovodja",operator:"Operater",viewer:"Opazovalec"};

export default function CompanyMemberDirectory({companyId}){
  const [page,setPage]=useState(1);
  const [request,setRequest]=useState(0);
  const [result,setResult]=useState(null);
  const [status,setStatus]=useState("loading");
  const [query,setQuery]=useState("");
  useEffect(()=>{
    let cancelled=false;
    setResult(null);setStatus("loading");
    fetchCompanyMembers(companyId,page).then(reply=>{
      if(cancelled)return;
      if(!Array.isArray(reply?.data)||!Number.isInteger(reply?.last_page)){
        setStatus("error");return;
      }
      setResult(reply);setStatus("ready");
    }).catch(error=>{
      if(!cancelled){setResult(null);setStatus([401,403].includes(error.status)?"denied":"error");}
    });
    return()=>{cancelled=true;};
  },[companyId,page,request]);
  const needle=query.trim().toLocaleLowerCase("sl");
  const visible=(result?.data??[]).filter(row=>[row.name,row.email,roles[row.role]??row.role].some(value=>String(value??"").toLocaleLowerCase("sl").includes(needle)));
  const navigate=next=>{setResult(null);setStatus("loading");setPage(next);};
  return <section aria-label="Uporabniki in dostopi" className="memberDirectory">
    <h2>Uporabniki in dostopi</h2>
    <p>Pregled članstva v izbranem podjetju. Spreminjanje pravic še ni omogočeno.</p>
    <div aria-live="polite">
      {status==="loading"&&<p>Pridobivam seznam …</p>}
      {status==="denied"&&<p>Dostop ni dovoljen. Ponovno preveri prijavo in dovoljenja.</p>}
      {status==="error"&&<p>Seznam trenutno ni dosegljiv.</p>}
    </div>
    <button type="button" disabled={status==="loading"} onClick={()=>{setResult(null);setStatus("loading");setRequest(v=>v+1);}}>Osveži seznam</button>
    {status==="ready"&&result&&<>
      <p>Članstva: {result.total} · stran {page} / {result.last_page}</p>
      <label>Iskanje na trenutni strani<input value={query} onChange={e=>setQuery(e.target.value)} placeholder="Ime, e-naslov ali vloga"/></label>
      {visible.length===0&&<p>Ni zadetkov na trenutni strani.</p>}
      <ul style={{listStyle:"none",padding:0}}>
        {visible.map(row=><li className="companyLine" key={row.id}>
          <b>{row.name}</b><div>{row.email}</div>
          <div>{roles[row.role]??row.role} · {row.membership_status==="active"&&(row.account_active===true||row.account_active===1||row.account_active==="1")?"Aktiven":"Neaktiven"}</div>
        </li>)}
      </ul>
      <div style={{display:"flex",gap:8,flexWrap:"wrap"}}>
        <button type="button" disabled={page<=1} onClick={()=>navigate(page-1)}>Prejšnja</button>
        <button type="button" disabled={page>=result.last_page} onClick={()=>navigate(page+1)}>Naslednja</button>
      </div>
    </>}
  </section>;
}
