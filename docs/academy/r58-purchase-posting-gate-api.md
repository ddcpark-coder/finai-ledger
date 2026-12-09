# R58 – nabava: predhodna kontrola knjiženja in varovani API

R57 PR #331: oba exact-head CI uspešna, merge 6ca3ca09ae6c2c08008e47aceb36f21a2fc1c375. R58 kandidat.

PostJournal za namensko sintetično referenco SYN-INV-96..., dokument SYN-PUR-MATCH-... ali obstoječi revizijski dogodek priprave nabavne temeljnice pred pisanjem zahteva izolirani QA režim in ponovno izvorno kontrolo. Pripravljavec ne sme biti knjižitelj. Knjižitelj potrebuje ledger.post in obstoječe pravice branja nabave, zalog in računov, z MFA za privilegirane vloge. Preveri nespremenjen match, temeljnico, postavke, kontne zneske in dokaz priprave. Nespremenjene običajne temeljnice ne uporabljajo novega nabavnega toka. Preprečitev obvoza velja za to aplikacijsko storitev in rezervirane reference, ne neposredno privilegirano pisanje v bazo. Ni javne poti za knjiženje.

Varovani API v obstoječi prijavni skupini:
- GET/POST /api/companies/{companyId}/demo/purchase-orders/{orderId}/invoices/{invoiceId}/match (predogled, potrditev snapshot + confirmed).
- GET/POST .../payable (asOf; pri POST še action prepare/register, snapshot, confirmed).
- Zahteva aktivno podjetje v seji, Gate, lokalno/testno okolje, obstoječe opt-in zastavice, strogo izoliran SQLite QA, obstoječe servisne pravice. Prepove neznane parametre in akcijo post; private, no-store. Ni samodejnega plačila, spreminjanja zneskov ali nove migracije.
- Novi HTTP testi namesto podvajanja uspešnih servisnih akcij: potrditev ujemanja, priprava, registracija, branje poravnave; tuja aktivna seja, neveljavna akcija, dodaten znesek, zastarel posnetek, izklopljena zastavica. Poseben test pred knjiženjem: isti pripravljavec, premalo dovoljenj in spremenjen račun morajo pustiti status draft in nobenega posting audit dogodka. CI ni potrjen.

Omejitve: brskalniški uporabniški vmesnik, obstojni interaktivni demo, dejanski vhodni računi in bančna povezava še niso sprejeti. R57 obveznost in R58 kontrola sta omejena sintetična scenarija. Četrto merilo paketa 09 kandidat za sprejem po CI; tretje merilo (izvršilne povezave avansov in korekcij) še odprto. Naslednje: uporabniški prikaz in integrirani pregled manjkajočih povezav. Brez realnih podatkov in javne produkcije.
