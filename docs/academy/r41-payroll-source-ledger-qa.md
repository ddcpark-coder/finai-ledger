# Paket 07/20 – neodvisni vir urnika in kontrola temeljnice

Za oddajo je obvezen predhodni nespremenljiv sintetični vir razporeda (minute za vsak dan meseca), urne tarife in faktorja nadur. Vir vnese drugi aktivni član podjetja z dovoljenjem hr.qa.source. Zaposleni, skrbnik vira in odobritelj so različne osebe. Izračun ob oddaji in ponovnem branju preveri vezavo na vir in revizijski zapis; spremembe deklarirane tarife ali razporeda niso dovoljene. To ni dejanski vir prisotnosti ali pogodbenih podatkov.

Kontrola odobrenega obdobja preveri izključno eno že knjiženo sintetično temeljnico istega meseca in podjetja z referenco SYN-PAYROLL-{id}, točen bruto znesek v centih na strošku in obveznosti, brez dodatnih analitičnih oznak, brez storna in z ločenim knjižiteljem. Brez temeljnice vrne awaiting_journal. Napačno ali podvojeno dokazilo zavrne. Kontrola ničesar ne knjiži ali plača. Pozitivni bruto primer je ilustrativen; ničelni bruto ni podprt v kontroli temeljnice.

Dve tabeli sta izključno v izolirani SQLite :memory: testni migraciji; brez sprememb gostovane sheme. Ni dejanske evidence prisotnosti, pogodbenega registra, neto izračuna, prispevkov, REK-O ali produkcijskega API. Nadaljevanje: lokalni kadrovski prikaz in ločen zakonski QA. Ciljni integracijski test razširjen; pred merge obvezno preverjanje CI na točnem SHA.
