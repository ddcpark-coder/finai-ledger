# FinAI NEXT45 — posodobitev varnostnih odvisnosti

Preverjanje `composer audit --locked` je zaznalo pet objav za tri knjižnice Symfony: CVE-2026-133743, CVE-2026-133751, CVE-2026-133755, CVE-2026-133746 in CVE-2026-133754. Zadnja dotlej nameščena izdaja API `bc2777637e8a44bcf2cac51bb670127ac4df36e4` vsebuje prizadete različice. Dejanska izpostavljenost je odvisna od načina uporabe in konfiguracije; sama prisotnost paketa še ne dokazuje zlorabe.

Kandidat posodobi samo `symfony/http-foundation` in `symfony/http-kernel` na `8.1.13` ter `symfony/mailer` in `symfony/routing` na `8.1.12`. Vse ostane v isti manjši veji `8.1`; gesla, konfiguracija, baza in shema se ne spreminjajo. Ponovljeni Composer audit in ciljni Laravel testi so zahtevani pred združitvijo.

Združitev v GitHub sama ne posodobi nameščenega API-ja: po uspešnem CI je potreben nov preverjen artefakt, zasebna namestitev, obnovitvena točka, povrnljiv preklop in javni preizkus. Prijava ostane izključena do dokončanega varnostnega QA.

Izvor: uradne objave Symfony za [HTTP Kernel](https://symfony.com/cve-2026-133743), [Mailer](https://symfony.com/cve-2026-133751), [Mailer STARTTLS](https://symfony.com/cve-2026-133755), [Routing](https://symfony.com/cve-2026-133746) in [Routing host](https://symfony.com/cve-2026-133754).
