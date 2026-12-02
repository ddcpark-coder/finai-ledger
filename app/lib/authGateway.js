const apiBase=process.env.NEXT_PUBLIC_FINAI_API_BASE_URL?.trim().replace(/\/$/,"")??"";

export function authApiConfigured(){
  return /^https?:\/\//.test(apiBase);
}

const origin=authApiConfigured()?new URL(apiBase).origin:"";

function xsrfToken(){
  if(typeof document==="undefined")return null;
  const entry=document.cookie.split("; ").find(value=>value.startsWith("XSRF-TOKEN="));
  if(!entry)return null;
  try{return decodeURIComponent(entry.substring("XSRF-TOKEN=".length));}catch{return null;}
}

export async function authRequest(method,path,payload=null){
  if(!authApiConfigured())throw new Error("API ni konfiguriran.");
  const invoiceReview=method==="GET"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/approved-invoices\/[1-9][0-9]*\/review$/.test(path);
  const invoiceList=method==="GET"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/approved-invoices\?after_id=(0|[1-9][0-9]*)$/.test(path);
  const pendingReview=(method==="GET"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/pending-invoices(?:\?after_id=(0|[1-9][0-9]*)|\/[1-9][0-9]*)$/.test(path))||
    (method==="POST"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/pending-invoices\/[1-9][0-9]*\/confirm$/.test(path));
  const approvalSettings=["GET","PUT"].includes(method)&&/^\/api\/companies\/[1-9][0-9]*\/settings\/document-approvals$/.test(path);
  const issuedPilot=(method==="GET"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/issued-invoices(?:\/[1-9][0-9]*)?\?view=(write|approve)$/.test(path))||
    (method==="POST"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/issued-invoices(?:\/from-delivery|\/[1-9][0-9]*\/action)?$/.test(path))||
    (method==="PUT"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/issued-invoices\/[1-9][0-9]*$/.test(path));
  const commercialPilot=(method==="GET"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/commercial-documents\/(quote|proforma_invoice|sales_order|purchase_order|delivery_note)(?:\/[1-9][0-9]*)?\?view=(write|approve)$/.test(path))||
    (method==="POST"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/commercial-documents\/(?:(?:quote|purchase_order)|(?:proforma_invoice|sales_order|delivery_note)\/derive|(?:quote|proforma_invoice|sales_order|purchase_order|delivery_note)\/[1-9][0-9]*\/action)$/.test(path))||
    (method==="PUT"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/commercial-documents\/(quote|purchase_order)\/[1-9][0-9]*$/.test(path));
  const partialDelivery=(method==="GET"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/commercial-documents\/sales_order\/[1-9][0-9]*\/(?:delivery-progress|invoice-progress)$/.test(path))||
    (method==="POST"&&/^\/api\/companies\/[1-9][0-9]*\/demo\/commercial-documents\/delivery_note\/(?:partial|[1-9][0-9]*\/(?:cancel-partial|revise-partial))$/.test(path));
  const screenEvidence=["GET","POST"].includes(method)&&/^\/api\/companies\/[1-9][0-9]*\/demo\/commercial-documents\/delivery_note\/[1-9][0-9]*\/screen-evidence$/.test(path);
  if(!screenEvidence&&!partialDelivery&&!commercialPilot&&!issuedPilot&&!approvalSettings&&!pendingReview&&!invoiceList&&!invoiceReview&&!(method==="GET"&&/^\/api\/companies\/[1-9][0-9]*\/admin\/members\?page=[1-9][0-9]*$/.test(path))&&!/^\/(api\/me(?:\/active-company)?|login|logout|two-factor-challenge|user\/[a-z-]+)$/.test(path)){
    throw new Error("Nepodprta prijavna pot.");
  }
  let token;
  if(method!=="GET"){
    const csrf=await fetch(origin+"/sanctum/csrf-cookie",{
      method:"GET",credentials:"include",cache:"no-store",
      headers:{"Accept":"application/json","X-Requested-With":"XMLHttpRequest"}
    });
    if(!csrf.ok)throw new Error("CSRF zaščita ni dosegljiva.");
    token=xsrfToken();
    if(!token)throw new Error("Piškotek XSRF-TOKEN ni dosegljiv. Preveri first-party domeni.");
  }
  const response=await fetch(origin+path,{
    method,credentials:"include",cache:"no-store",
    headers:{
      "Accept":"application/json","X-Requested-With":"XMLHttpRequest",
      ...(payload?{"Content-Type":"application/json"}:{}),
      ...(token?{"X-XSRF-TOKEN":token}:{})
    },
    ...(payload?{body:JSON.stringify(payload)}:{})
  });
  let body=null;
  if(response.status!==204){
    try{body=await response.json();}catch{}
  }
  if(!response.ok){
    const error=new Error(body?.message || "Zahteva ni uspela ("+response.status+").");
    error.status=response.status;
    throw error;
  }
  return body;
}

export function fetchAuthMe(){return authRequest("GET","/api/me");}

export function fetchActiveCompany(){return authRequest("GET","/api/me/active-company");}
export function selectActiveCompany(companyId){
  if(!Number.isSafeInteger(companyId)||companyId<1)throw new Error("Neveljavno podjetje.");
  return authRequest("PUT","/api/me/active-company",{company_id:companyId});
}

export function fetchCompanyMembers(companyId,page=1){
  if(!Number.isSafeInteger(companyId)||companyId<1||!Number.isSafeInteger(page)||page<1)throw new Error("Neveljavna izbira.");
  return authRequest("GET",`/api/companies/${companyId}/admin/members?page=${page}`);
}

export function fetchApprovedInvoiceReview(companyId,invoiceId){
  if(!Number.isSafeInteger(companyId)||companyId<1||!Number.isSafeInteger(invoiceId)||invoiceId<1)throw new Error("Neveljavna izbira.");
  return authRequest("GET",`/api/companies/${companyId}/demo/approved-invoices/${invoiceId}/review`);
}

export function fetchApprovedInvoiceCandidates(companyId,afterId=0){
  if(!Number.isSafeInteger(companyId)||companyId<1||!Number.isSafeInteger(afterId)||afterId<0)throw new Error("Neveljavna izbira.");
  return authRequest("GET",`/api/companies/${companyId}/demo/approved-invoices?after_id=${afterId}`);
}

function pendingPath(companyId,invoiceId=null){
  if(!Number.isSafeInteger(companyId)||companyId<1||(invoiceId!==null&&(!Number.isSafeInteger(invoiceId)||invoiceId<1)))throw new Error("Neveljavna izbira.");
  return `/api/companies/${companyId}/demo/pending-invoices`+(invoiceId===null?"":"/"+invoiceId);
}
export function fetchPendingInvoices(companyId,afterId=0){
  if(!Number.isSafeInteger(afterId)||afterId<0)throw new Error("Neveljaven kazalec.");
  return authRequest("GET",pendingPath(companyId)+"?after_id="+afterId);
}
export function fetchPendingInvoice(companyId,invoiceId){return authRequest("GET",pendingPath(companyId,invoiceId));}
export function confirmPendingInvoice(companyId,invoiceId,action,snapshot){
  if(!["approve","accept","direct"].includes(action)||typeof snapshot!=="string"||!/^[a-f0-9]{64}$/.test(snapshot))throw new Error("Neveljavna potrditev.");
  return authRequest("POST",pendingPath(companyId,invoiceId)+"/confirm",{action,snapshot,confirmed:true});
}

function approvalSettingsPath(companyId){
  if(!Number.isSafeInteger(companyId)||companyId<1)throw new Error("Neveljavna izbira podjetja.");
  return `/api/companies/${companyId}/settings/document-approvals`;
}
export function fetchDocumentApprovalSettings(companyId){return authRequest("GET",approvalSettingsPath(companyId));}
export function saveDocumentApprovalSettings(companyId,policy){return authRequest("PUT",approvalSettingsPath(companyId),policy);}

function issuedPath(companyId,invoiceId=null){
  if(!Number.isSafeInteger(companyId)||companyId<1||(invoiceId!==null&&(!Number.isSafeInteger(invoiceId)||invoiceId<1)))throw new Error("Neveljavna izbira.");
  return "/api/companies/"+companyId+"/demo/issued-invoices"+(invoiceId===null?"":"/"+invoiceId);
}
function issuedView(view){
  if(!["write","approve"].includes(view))throw new Error("Neveljaven pogled.");
  return "?view="+view;
}
export function fetchIssuedPilot(companyId,view){return authRequest("GET",issuedPath(companyId)+issuedView(view));}
export function fetchIssuedPilotDraft(companyId,invoiceId,view){return authRequest("GET",issuedPath(companyId,invoiceId)+issuedView(view));}
export function createIssuedPilotDraft(companyId,payload){return authRequest("POST",issuedPath(companyId),payload);}
export function editIssuedPilotDraft(companyId,invoiceId,payload){return authRequest("PUT",issuedPath(companyId,invoiceId),payload);}
export function confirmIssuedPilotAction(companyId,invoiceId,action,snapshot=null){
  if(!["approve","issue","simulate_delivery"].includes(action)||
    (action==="simulate_delivery"?snapshot!==null:typeof snapshot!=="string"||!/^[a-f0-9]{64}$/.test(snapshot)))throw new Error("Neveljavna potrditev.");
  return authRequest("POST",issuedPath(companyId,invoiceId)+"/action",{action,confirmed:true,...(snapshot===null?{}:{snapshot})});
}

export function createIssuedPilotFromDelivery(companyId,deliveryId,reference,issueDate,dueDate){
  if(!Number.isSafeInteger(deliveryId)||deliveryId<1||typeof reference!=="string"||!/^SYN-OUT-[0-9]{1,12}$/.test(reference)||
    ![issueDate,dueDate].every(d=>typeof d==="string"&&/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(d))||dueDate<issueDate)
    throw new Error("Neveljavna izbira dobavnice.");
  return authRequest("POST",issuedPath(companyId)+"/from-delivery",{deliveryId,reference,issueDate,dueDate,confirmed:true});
}

function commercialPath(companyId,kind,documentId=null){
  if(!Number.isSafeInteger(companyId)||companyId<1||!["quote","proforma_invoice","sales_order","purchase_order","delivery_note"].includes(kind)||
    (documentId!==null&&(!Number.isSafeInteger(documentId)||documentId<1)))throw new Error("Neveljavna izbira dokumenta.");
  return "/api/companies/"+companyId+"/demo/commercial-documents/"+kind+(documentId===null?"":"/"+documentId);
}
export function fetchCommercialPilot(companyId,kind,view){return authRequest("GET",commercialPath(companyId,kind)+issuedView(view));}
export function fetchCommercialDetail(companyId,kind,id,view){return authRequest("GET",commercialPath(companyId,kind,id)+issuedView(view));}
export function saveCommercialDraft(companyId,kind,id,payload){
  if(!["quote","purchase_order"].includes(kind))throw new Error("Dokument je vezan na vir.");
  return authRequest(id===null?"POST":"PUT",commercialPath(companyId,kind,id),payload);
}
export function deriveCommercialDraft(companyId,kind,sourceId,date){
  if(!["proforma_invoice","sales_order","delivery_note"].includes(kind)||!Number.isSafeInteger(sourceId)||sourceId<1||
    typeof date!=="string"||!/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(date))throw new Error("Neveljaven izvor dokumenta.");
  return authRequest("POST",commercialPath(companyId,kind)+"/derive",{sourceId,date,confirmed:true});
}
export function commercialAction(companyId,kind,id,action,snapshot=null){
  if(!["approve","release","simulate_acceptance"].includes(action)||
    (action==="simulate_acceptance"?kind!=="quote"||snapshot!==null:typeof snapshot!=="string"||!/^[a-f0-9]{64}$/.test(snapshot)))
    throw new Error("Neveljavna potrditev.");
  return authRequest("POST",commercialPath(companyId,kind,id)+"/action",{action,confirmed:true,...(snapshot===null?{}:{snapshot})});
}

export function fetchDeliveryProgress(companyId,orderId){
  return authRequest("GET",commercialPath(companyId,"sales_order",orderId)+"/delivery-progress");
}
export function createPartialDelivery(companyId,sourceId,reference,date,allocation){
  if(!Number.isSafeInteger(sourceId)||sourceId<1||typeof reference!=="string"||!/^[0-9]{1,12}$/.test(reference)||
    typeof date!=="string"||!/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(date)||
    !Array.isArray(allocation)||allocation.length<1||allocation.length>100||
    !allocation.every(q=>Number.isSafeInteger(q)&&q>=0&&q<=10000)||!allocation.some(q=>q>0))throw Error("Neveljavne količine.");
  return authRequest("POST",commercialPath(companyId,"delivery_note")+"/partial",{sourceId,reference,date,allocation,confirmed:true});
}

export function cancelPartialDraft(companyId,id,snapshot,reason){
  if(typeof snapshot!=="string"||!/^[a-f0-9]{64}$/.test(snapshot)||!["quantity_change","duplicate_draft","no_longer_needed"].includes(reason))throw Error("Neveljaven preklic.");
  return authRequest("POST",commercialPath(companyId,"delivery_note",id)+"/cancel-partial",{snapshot,reason,confirmed:true});
}
export function revisePartialDraft(companyId,id,snapshot,reference,date,allocation){
  if(typeof snapshot!=="string"||!/^[a-f0-9]{64}$/.test(snapshot)||typeof reference!=="string"||!/^[0-9]{1,12}$/.test(reference)||
    typeof date!=="string"||!/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(date)||
    !Array.isArray(allocation)||allocation.length<1||allocation.length>100||
    !allocation.every(q=>Number.isSafeInteger(q)&&q>=0&&q<=10000)||!allocation.some(q=>q>0))throw Error("Neveljavna revizija.");
  return authRequest("POST",commercialPath(companyId,"delivery_note",id)+"/revise-partial",{snapshot,reference,date,allocation,confirmed:true});
}

export function fetchOrderInvoiceProgress(companyId,orderId){
  return authRequest("GET",commercialPath(companyId,"sales_order",orderId)+"/invoice-progress");
}

export function fetchDeliveryScreenEvidence(companyId,id){
  return authRequest("GET",commercialPath(companyId,"delivery_note",id)+"/screen-evidence");
}
export function recordDeliveryScreenEvidence(companyId,id,sourceFingerprint,strokes){
  if(typeof sourceFingerprint!=="string"||!/^[a-f0-9]{64}$/.test(sourceFingerprint)||!Array.isArray(strokes)||
    strokes.length<1||strokes.length>16||strokes.reduce((n,s)=>n+(Array.isArray(s)?s.length:513),0)>512||
    !strokes.every(s=>Array.isArray(s)&&s.length>=2&&s.every(p=>Array.isArray(p)&&p.length===2&&p.every(n=>Number.isSafeInteger(n)&&n>=0&&n<=1000))))
    throw Error("Neveljaven testni znak.");
  return authRequest("POST",commercialPath(companyId,"delivery_note",id)+"/screen-evidence",{sourceFingerprint,strokes,confirmed:true});
}
