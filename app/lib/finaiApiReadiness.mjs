// This is an anonymous infrastructure check, not a login or business API.
// Restrict it to the actual FinAI application so previews never contact it.
export const FINAI_APP_ORIGIN="https://app.e-integrator.si";
export const FINAI_READINESS_URL="https://api.e-integrator.si/api/readiness";

export async function checkFinaiApiReadiness({origin,fetchImpl,signal}){
  if(origin!==FINAI_APP_ORIGIN)return "disabled";
  try{
    const response=await fetchImpl(FINAI_READINESS_URL,{
      method:"GET",mode:"cors",credentials:"omit",cache:"no-store",
      redirect:"error",referrerPolicy:"no-referrer",headers:{Accept:"application/json"},signal
    });
    if(!response.ok)return "unavailable";
    const body=await response.json();
    return body?.status==="database-reachable"?"online":"unavailable";
  }catch{
    return "unavailable";
  }
}
