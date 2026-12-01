# R3.1 — prejeti račun in računovodski pregled (sintetični pilot)

Status: testna pogodba, ne javno uporabniško navodilo za produkcijo.

Primer R31-SYN-001: 550,00 EUR neto + 121,00 EUR ilustrativnega davka = 671,00 EUR bruto. Konte 4100, 2601 in 2200 uporabljamo samo kot testne identifikatorje; to ni potrjen slovenski kontni ali davčni model. Skupni vir: tests/fixtures/r31-incoming-invoice.json.

WEB: browser review requires manual synthetic invoice approval and manual choice of account. It only previews; no saved or posted journal. Laravel: isolated SQLite test uses existing human approval, proposal review, preview, then separately invokes guarded PostJournal; checks locked period, foreign user, duplicate and audit. Windows: native encrypted QA fixture checks equivalent preview, explicit synthetic Post, journal detail, trial balance, cards, duplicate and local audit. No cross-platform synchronization or common document identity persistence is claimed. Native posting uses creation timestamp only; accounting date/period parity is not implemented. Mobile capture is not part of this test yet.

Acceptance: identical ordered account/side/cents entries and 67100 cents on both sides; no public posting endpoint, no real data, no production permission.

Next: authenticated, isolated UI-to-service workflow using durable source identity and human confirmation; Windows fiscal date/period contract and document link; Mobile capture; separate negative and recovery checks. Reuse shared fixture rather than inventing unrelated demo data.
