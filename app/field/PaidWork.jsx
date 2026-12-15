"use client";
import {useState} from 'react';
import {paidSale,saveWork,loadWork} from './paidWork.mjs';

const euro=n=>(n/100).toLocaleString('sl-SI',{style:'currency',currency:'EUR'});
const fields={quantity:'Kosi',unit_cost_cents:'Nabava na kos v centih',unit_price_cents:'Prodaja na kos v centih',vat_bps:'Stopnja DDV v bazičnih točkah'};
export default function PaidWork({company,proof}){
  const [values,set]=useState({quantity:'2',unit_cost_cents:'5000',unit_price_cents:'7500',vat_bps:'2200'});
  const [code,setCode]=useState(''),[barcode,setBarcode]=useState(''),[phrase,setPhrase]=useState('');
  const [photo,setPhoto]=useState(null),[notice,notify]=useState(''),[busy,lock]=useState(false);
  const [attached,setAttached]=useState(null);
  const input=Object.fromEntries(Object.keys(fields).map(k=>[k,/^\d+$/.test(values[k])?Number(values[k]):NaN]));
  let totals;
  try { totals=paidSale(input); } catch { totals=null; }
  async function capture(file) {
    if(!file || busy) return;
    lock(true); notify(''); setPhoto(null);
    let bitmap;
    try {
      if(!['image/jpeg','image/png'].includes(file.type) || file.size>8000000) throw new Error();
      bitmap=await createImageBitmap(file);
      if(bitmap.width*bitmap.height>25000000) throw new Error();
      const ratio=Math.min(1,1200/Math.max(bitmap.width,bitmap.height));
      const canvas=document.createElement('canvas');
      canvas.width=Math.max(1,Math.round(bitmap.width*ratio));
      canvas.height=Math.max(1,Math.round(bitmap.height*ratio));
      canvas.getContext('2d').drawImage(bitmap,0,0,canvas.width,canvas.height);
      const data=canvas.toDataURL('image/jpeg',0.78);
      if(data.length>1200000) throw new Error();
      setPhoto(data);
      let detected;
      if('BarcodeDetector' in window) {
        try {
          const codes=await new window.BarcodeDetector().detect(bitmap);
          if(codes.length===1 && /^[A-Za-z0-9._-]{1,64}$/.test(codes[0].rawValue)) detected=codes[0].rawValue;
        } catch { /* Manual barcode input stays available. */ }
      }
      setBarcode(detected || '');
      notify(detected?'Preverite prebrano kodo.':'Vnesite kodo ročno ali s čitalnikom.');
    } catch { notify('Izberite manjšo testno sliko PNG ali JPEG.'); }
    finally { bitmap?.close(); lock(false); }
  }
  async function run(read){
    if(busy) return;
    lock(true); notify('');
    try {
      if(read) {
        setAttached(null); setPhoto(null); setBarcode('');
        const result=await loadWork(company,code,phrase);
        set(Object.fromEntries(Object.entries(result.input).map(([k,v])=>[k,String(v)])));
        setBarcode(result.barcode); setPhoto(result.photo); setAttached(result.proof);
        notify('Nalog je obnovljen iz lokalne zbirke.');
      } else {
        const linked=proof || null;
        await saveWork(company,{code,barcode,input,photo,proof:linked},phrase);
        setAttached(linked);
        notify('Nalog je šifriran na napravi.');
      }
    } catch { notify(read?'Preverite oznako, geslo in izbrano podjetje.':'Preverite vnose in oznako. Obstoječega naloga ni mogoče prepisati.'); }
    finally { lock(false); setPhrase(''); }
  }
  return <section className="card" aria-label="Terenski nalog">
    <h2>Terenski nalog</h2>
    <p>Testni prevzem in prodaja celotne količine z obema plačiloma. Nalog ostane na napravi. Podpisano testno dobavnico lahko povežete pred shranjevanjem.</p>
    <fieldset disabled={busy} style={{minWidth:0,border:0,padding:0}}>
      <legend>Izmišljeni podatki</legend>
      <label>Oznaka naloga<input value={code} maxLength={52} placeholder="SYN-001" onChange={e=>{setCode(e.target.value); setAttached(null); notify('');}}/></label>
      <label>Slika testne listine<input type="file" accept="image/jpeg,image/png" capture="environment" onChange={e=>{capture(e.target.files[0]);e.target.value='';}}/></label>
      {photo && <img alt="Zajeta testna listina" src={photo} style={{maxWidth:'100%',maxHeight:180}}/>}
      <label>Črtna koda<input value={barcode} maxLength={64} onChange={e=>setBarcode(e.target.value)}/></label>
      {Object.entries(fields).map(([key,label])=><label key={key}>{label}<input inputMode="numeric" value={values[key]} maxLength={9}
        onChange={e=>set({...values,[key]:e.target.value})}/></label>)}
      <p>Primer stopnje za preizkus je 2200 bazičnih točk oziroma 22 %.</p>
      <p>{totals?'Izid '+euro(totals.result_cents)+' · denar '+euro(totals.net_cash_cents)+' · razlika DDV '+euro(totals.tax_due_cents):'Preverite količino, ceno in stopnjo.'}</p>
      <p>{attached?'Dokazilo na nalogu · '+attached.evidenceSha256.slice(0,12):proof?'Ob shranjevanju bo pripeto podpisano dokazilo.':'Brez dokazila o podpisu.'}</p>
      <label>Geslo naloga (12–128 znakov)<input type="password" autoComplete="off" maxLength={128} value={phrase} onChange={e=>setPhrase(e.target.value)}/></label>
      <button disabled={!totals || !code || !barcode || phrase.length<12} onClick={()=>run(false)}>Šifriraj nalog</button>
      <button disabled={!code || phrase.length<12} onClick={()=>run(true)}>Odpri lokalni nalog</button>
    </fieldset>
    <p role="status" aria-label="Stanje naloga">{notice}</p>
  </section>;
}
