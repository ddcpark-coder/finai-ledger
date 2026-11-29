# FinAI NEXT45 — povrnljiv preklop zasebne izdaje API

`ops/finai-next45-api-switch.py` je namenjen namenski identiteti `einteg86` po prvem NEXT44 preklopu. Uporablja pregledan CI artefakt z vnaprej določenimi oznakami commit, SHA256 arhiva in SHA256 manifesta. Artefakt mora pred zagonom že biti v zasebni mapi `finai-laravel-private/incoming` z imenom `finai-api-<prvih 12 znakov commita>-package.tar.gz` in ustreznim imenom `-manifest.json`.

Skript preveri namenski OS račun, obstoječo konfiguracijo in javni vhod, prejšnjo izdajo in obnovitveno točko baze, DNS ter trenutno delovanje API. Pred preklopom preveri vsak del novega arhiva in razpakirane izdaje, ustvari zasebni runtime in shrani prejšnji kazalec. Kazalec zamenja atomarno; ob neuspešnem spletnem preverjanju ga vrne na prejšnjo izdajo, če ga ni medtem spremenil drug postopek.

Migracij, sprememb `.env`, gesel, baze, pravic, SSH ključev, DNS ali obstoječega javnega korena ne izvaja. Obstoječi statični SSH prehod ni spremenjen. Ta operaterski skript sam po sebi ne vzpostavi novega avtomatiziranega SSH dostopa; za tak dostop je še vedno potreben ločen omejen in pregledan prehod.
