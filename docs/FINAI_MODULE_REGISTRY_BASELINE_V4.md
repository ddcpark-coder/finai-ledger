# Faza 0 – dejanski register in ciljna preslikava
Referenca main 2a45c2b8d1b72b417534be660e7e5a8e593a55a4. Pregledani app/modules/moduleRegistry.js, backend/config/modules.php, backend/app/Application/Modules/ResolveEnabledModules.php. 18 UI ključev, 17 backend ključev. Vsi privzeto omogočeni; backend dodatno preverja dovoljenja. To ni dokaz celovite poslovne implementacije.

| Obstoječi ključ | Ciljna skupina | Opomba |
|---|---|---|
| dashboard | S12 / B12 | Shell ločen od poslovne analitike |
| incoming_invoices | B06 / B01 | Prejeti računi in kontiranje |
| issued_invoices | B05 / B01 | Izdani računi in kontiranje |
| accounting | B01 | GL |
| banking | B03 | Plačilni promet |
| vat | B02 | Davčni pregled |
| edavki | B02 | Online integracija |
| partners | S05 / B04 | Skupni partner šifrant ne sme izginiti z izklopom CRM |
| documents | S07 / B11 | Jedro hrambe ločeno od DMS delovnega prostora |
| catalog | S05 | Skupni artikli/ceniki |
| crm | B04 | CRM |
| quotes | B05 | Ponudbe |
| orders | B05 | Naročila |
| procurement | B06 | Nabava |
| inventory | B07 | Zaloge |
| projects | B08 | Projekti/proizvodnja |
| integrations | D06 | UI ključ brez backend module ključa; posamezne API pravice pregledati posebej |
| settings | S01/S02/S03/S12 | Nastavitve, pravice, aktivacije |

## Razkorak in migracija
B09/B10 in specializirani podmoduli nimajo samostojnih top-level ključev v tem registru, kar ne pomeni odsotnosti njihove kode. ResolveEnabledModules uporablja companyOverrides, permissions in 15-min cache; ne pozna ciljnega grafa odvisnosti, licence in platformne meje še niso v tem razreševalniku. Pred runtime migracijo pripravi stabilne alias pogodbe, migracijo aktivacij brez izgube podatkov, cikličen graf zavrni, manjkajoče odvisnosti zavrni, sistemski shell ohrani, API avtorizacijo preveri neodvisno. S05/S07 nista komercialna dodatka. Ne spreminjaj privzetih aktivacij ali licenc v tem dokumentacijskem koraku.

Faza 0: popis in načrt potrjena; R86.1 CI PASS in merge. Varovani deploy 49166982493 PASS. Katalog 30 enoličnih ID-jev in graf odvisnosti brez ciklov preverjen. Naslednji cilj je faza 1, ne ponoven popis.
