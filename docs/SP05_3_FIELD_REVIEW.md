# Terenska dokazila v izoliranem QA

## Preizkus brez povezave

Na strani /field/ izberi sintetično podjetje in odpri Preveri količine. Izberi vgrajeni vzorec ali z mobilno kamero zajemi tesno obrezano testno sliko treh številk v razmerju 2 proti 1. Bralnik sprejema samo projektno testno pisavo, brez splošne prepoznave listin. Slike se obdelajo lokalno. Pri nejasni sliki ponovi zajem ali izrecno obnovi testni vzorec. Pred potrditvijo preveri vse količine.

Uporabi izključno sintetični podpis. Shrani šifrirano dokazilo, uvrsti ga v vrsto in po ponovni povezavi izrecno potrdi pošiljanje. Prva potrditev velja za hrambo šifrirane ovojnice. Po zaklepu ali menjavi podjetja je treba znova pregledati količine.

## Lokalni preizkus povezave

Samo v okolju local ali testing. Uporabi obstoječi testni seji WEB in Laravel na istem loopback izvoru, vključi lokalne nastavitve za synthetic_receipt_sync_enabled, synthetic_commercial_chain_enabled in FINAI_SYNTHETIC_FIELD_PILOT ter nastavi NEXT_PUBLIC_FINAI_SYNTHETIC_SYNC_API_BASE na isti izvor s potjo /api. Brez vklopa na gostovanju.

V aktivnem podjetju upravljavec z nastavljeno drugo stopnjo prijave in settings.manage prebere GET /api/companies/{companyId}/demo/field-modules. POST na isti naslov z JSON {"enabled":["B04","B11","B05","D03"],"version":0} uporabi samo ob začetni različici 0. Za spremembo uporabi trenutno različico. Prazen seznam izključi povezavo. Odvisnosti preverja strežnik. Omejeno na ta pilot, brez sprememb osrednje konfiguracije modulov.

V obstoječem prodajnem toku pripravi sintetično ponudbo za testnega partnerja. Za vzorec 1 v ponudbi izberi Merska enota. Uporabi referenco 20261001 in vrstici z vrednostma quantity 2 in unit kos ter quantity 5 in unit m². Uporabi cele količine. Potrdi obe enoti v navedenem vrstnem redu. Prenos m² v kosovno zalogo in izstavitev računa po tej poti ostajata blokirana. Uporabi referenco 20262001 in 1 za podjetje 2 ali 20263001 in 2 za podjetje 3. Upoštevaj pravila odobravanja, sprosti ponudbo, simuliraj sprejem ter izpelji naročilo in eno celo izdano dobavnico.

Po potrjeni hrambi vnesi lokalno frazo in izberi Preglej povezavo z izdano dobavnico. Preveri številko, količine in revizijo. Potrdi samo ujemanje. Potrebna so dovoljenja documents.write, orders.read in orders.write. Enaka ponovitev vrne prvotno povezavo. Zamenjan dokument, druga revizija ali drug uporabnik ne morejo prepisati obstoječe povezave. Ob konfliktu preveri zgodovino. Popravljanje že povezane dobavnice ostaja odprto.

Povezava v revizijski evidenci ne potrjuje podpisa, identitete ali prejema blaga. Strežnik ne prejme lokalne fraze. Samodejnega knjiženja, izdaje računa ali spremembe zaloge ni. Fizični Android, drugi brskalnik, širši OCR in poslovno knjiženje ostajajo ločene naloge.

## Pomoč in nastavitve za terensko delo

Na strani /field/ odpri FinAI Academy. Izberi Osnovno za naslednji korak, Običajno za prenos na drugo napravo ali Napredno za preverjanje potrdil. Pomoč je na voljo tudi po prvem uspešnem predpomnjenju brez povezave. Ob zavrnjenem izrezu vnesi ustrezno sliko ali obnovi testni vzorec. Količine ponovno preglej in potrdi.

Samo v zgoraj opisanem lokalnem okolju odpri Terenski moduli in preberi nastavitve. Za povezovanje dobavnice vključi partnerje in dokumente, nato prodajo in terensko delo. Preveri številko podjetja ter potrdi shranjevanje. Za izklop uporabi obraten vrstni red. Ob sočasni spremembi ponovno naloži izbor in preveri razlike. Vsaka dejanska sprememba se zabeleži. Skrbnik z izborom ne more razširiti licence.
