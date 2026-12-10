# FinAI — ciljni načini izdaje (potrjeno 8. 11. 2026)

> **Posodobitev 23. 11. 2026 / aktualno pravilo C:** Namenski cPanel/OS račun **`einteg86` (UID 1256)** za FinAI je že vzpostavljen. Spodnja časovnica opisuje stanje novembra 2026 in je **zgodovinska**, ne zahteva več ustvarjanja novega računa. Izvor trenutnih operativnih pravil je [`FINAI_CHATGPT_PROJECT_INSTRUCTIONS.md`](./FINAI_CHATGPT_PROJECT_INSTRUCTIONS.md). Namestitev posodobljene aplikacije/API in preverjena obnova sta ločena odprta koraka; starega računa ni dovoljeno čistiti iz FinAI postopkov.

**Hiper M je edina načrtovana spletna produkcija. Windows namizna različica mora biti samostojna in delovati tudi brez internetne povezave. Vercel ni produkcijsko gostovanje.**

## Časovnica gostovanja — potrjeno 9. 11. 2026

Ves **razvoj in testiranje** FinAI poteka ob obstoječem skupnem Hiper M računu `laskot48`, vendar **brez pisalnih posegov na ta račun**. GitHub Actions uporablja izolirane testne runnerje in začasne baze, Windows offline aplikacija pa lokalno šifrirano bazo in sintetične podatke. Ni treba urejati novega Hiper M računa, SSH ključev ali DNS med običajnimi razvojnimi nalogami.

**Ločen Hiper M cPanel/OS račun je obvezen neposredno pred javno produkcijo**, pred aktivacijo `app.e-integrator.si`, `api.e-integrator.si`, dejanskih baz, migracij ali CI-objav. Do takrat ostaja FinAI SSH dostop na `laskot48` strogo read-only. Prepoved spreminjanja Laškoteke in STNG velja brez izjem.

## Hiper M — spletna produkcija

- `e-integrator.si`: obstoječa statična predstavitvena stran, HTTPS 200.
- `app.e-integrator.si`: predvidena spletna uporabniška aplikacija z Next.js **statičnim izvozom** `out/` in brez potrebe po stalnem Node.js procesu na Hiper M.
- `api.e-integrator.si`: predvideni Laravel 13 / PHP 8.4 API in MariaDB 10.11, z javnim docroot samo `backend/public`.
- Pred pravo uporabo je potreben **ločeni Hiper M račun**, ločena baza, TLS, zaščiten Laravel identitetni sistem, verified backup/restore, migracije in varnostni QA. Trenutni `laskot48` račun gosti tudi Laškoteko; avtomatizirane pisalne objave niso dovoljene.
- Lokalni cPanel UAPI zaradi izhodne kode 2 ostaja blokiran (issue #41). DNS `app/api` **ne usmerjaj na Vercel**; najprej preveri obstoječe DNS in docroot v Hiper M.

## Namizna izdaja — Windows brez interneta

- Isti statični Next.js UI se zgradi v GitHub CI, vendar je **priložen in naložen lokalno** iz namestitvenega paketa.
- Windows .NET 10/WebView2 je nativni odjemalec z lokalnim SQLite storage slojem; za OFFLINE-01 omogoča zgolj preizkusne lokalno šifrirane osnutke.
- Namestitveni program vsebuje self-contained .NET in polni Microsoftov WebView2 offline runtime; ni obvezne povezave na Hiper M za zagon.
- Vse resnične poslovne operacije, offline davčne evidence, revizijska sled, podjetja, varnostne kopije in sinhronizacija so nadaljnji **OFFLINE-02/03** (issues #43/#44), ne del končanega OFFLINE-01.
- Namizni namestitveni program je za zdaj nepodpisan **interni QA artefakt**, ne komercialna izdaja (issue #45).

## Razvoj brez Vercela (10. 12. 2026)

- GitHub Actions izdela statični Next.js izvoz za Hiper M, preveri Laravel ter ločeno preveri Windows in mobilno PWA. Lokalni Windows zagon uporablja vgrajeni UI in ne potrebuje oddaljenega gostitelja.
- `vercel.json` izključi samodejne Vercel gradnje iz vseh vej. Predogledi Vercela niso del sprejemnih meril. Ta sprememba ne odstrani starih okolij ali nastavitev dostopa.
- Za zasebni prevzem uporabimo obstoječi izolirani FinAI postopek na Hiper M. Obvezne varnostne kontrole in varovala objave ostanejo. Za pregled uporabimo sintetične podatke: splet/API, Windows brez povezave in mobilna PWA brez povezave. Preverjanje na dejanskih napravah je ločeno od uspeha CI.

## Tok razvoja

`feature/* → ciljna CI preverjanja → pregled → main → varovana izdelava Hiper M / samostojna Windows izdaja`.

Ločene produktne poti delijo pogodbe in domenska pravila, ne produkcijskih skrivnosti. Za realne podatke ostajajo vse izdaje blokirane do izpolnitve testov in zahtev v `docs/OFFLINE_FIRST_ARCHITECTURE.md`.
