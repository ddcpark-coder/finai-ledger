# STORAGE-03 / SP01.10 — first implementation slice
2026-12-15. No server deployment, migration, deletion, or external submissions.
Storage-01 removed 115 releases (6245 MiB estimated); Storage-02 removed 230 duplicate files (837 MiB estimated); API /up 200 after both. Remaining exceptional release and two unique incoming pairs are protected.
The retention planner is report-only. It requires two explicitly approved rollback candidates and supports extra pins. It does not infer successful deployments from mtime. Quota requires actual account usage and limit, not filesystem df. Unknown quota blocks. Before automatic execution: verified promotion history, rollback test, account identity and isolation, lock shared by every writer, manifest verification, recovery-reference protection, dry run and explicit activation. WEB rotation and server integration remain open.
SP01.10 adds a pure integer-cent posting batch control and synthetic lifecycle unit case. It does not yet bridge SP01 and the business journals; tax, year-end, platform adapters, persistence, authorization and concurrent replay remain open. No statutory claims. P09–P12 remain open; formal 8/20.

## SP02-E • Izbira rezerv in preskus povrnitve

Razvojni pregled na dan 15. 12. 2026. Zadnja sporočena poraba zasebne mape znaša približno 1,2 GiB. Meritev kvote celotnega računa na gostovanju v tem ciklu ni bila izvedena.

[Pregledovalnik](../ops/finai_storage_guard.py) podpira samo `--dry-run --manifest-sha256 <SHA256>`. Prebere največ 2 MB manifesta iz standardnega vhoda. Skrbnik izdaj mora pričakovani povzetek pridobiti iz neodvisno potrjene evidence. Enaka datoteka in njen lastni povzetek sama ne dokazujeta pristnosti. Izvedba zahteva preverjeno identiteto računa, fizično domačo mapo, obstoječo izključno ključavnico namestitve in nedvoumen odgovor OS o kvoti uporabnika. Podatki o zasedenosti datotečnega sistema ne zadoščajo. Razlaga temelji na [navodilih cPanel](https://support.cpanel.net/hc/en-us/articles/360056050934-How-are-quotas-for-cPanel-calculated) in [quota(1)](https://man7.org/linux/man-pages/man1/quota.1.html).

| Vhod | Zahtevani podatki |
|---|---|
| Račun in ocena | `account`, pozitivni `required_bytes` za največjo sočasno porabo med namestitvijo |
| Predvidena arhiva | `laravel_incoming_sha256` in `web_incoming_sha256` |
| Zgodovina | Seznama `laravel` in `web`. Vsaka vrstica vsebuje `name`, enolični `sequence`, `promoted`, `protected`, `archive_sha256`, `restore_archive_sha256`, `tree_sha256` in za WEB še `mirror_sha256`. |
| Rezultat JSON | `used_bytes`, `limit_bytes`, `required_bytes`, `quota`, `deployment_blocked`, aktivna izdaja, dve preverjeni rezervi, zaščitene izdaje, kandidati za rotacijo in odločitev `reuse` ali `stage_once`. |

Uporabljena je nižja veljavna meja med mehko in trdo kvoto. Pri predvideni porabi od 70 % sledi WARN, od 85 % CRITICAL in od 90 % BLOCK. Neznana kvota, neveljavne poti, spremenjena aktivna izdaja ali premalo preverjenih rezerv povzročijo zavrnitev s kodo 2. Poročilo velja za čas pregleda. Kandidati ne vključujejo preskočenih, dodatno zaščitenih ali neprepoznanih izdaj. Preverita se arhiv in razpakirana vsebina. Ohranijo se vsi arhivi, podatki in obnovitvene točke.

[Preizkusi](../tests/test_finai_storage_guard.py) pripravijo odstranljivo začasno okolje. Samodejno premaknejo kandidate obeh vrst v karanteno, preverijo preostale izdaje in vedno povrnejo premike. Uporabljeni so sintetični bajti. To ne potrjuje obnovljivosti stvarne aplikacije in podatkovne baze iz dejanskega arhiva.

Odprto ostaja preverjanje formata kvote v izoliranem računu, uskladitev overjenega manifesta, preskus obnovitve na drugi izolirani instanci in priklop pregleda v vse namestitvene postopke. Zaščita na gostovanju še ni aktivna. Pisalna rotacija in brisanje na gostovanju sta izključena.
