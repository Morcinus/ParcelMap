# Poznámky k implementaci

## Výběr způsobu načítání dat z ČÚZK

Při volbě způsobu získávání dat z ČÚZK jsem zvažoval načítání dat v reálném čase a jejich stažení do vlastní databáze.

Načítání dat v reálném čase by zjednodušilo správu dat, protože by odpadla nutnost pravidelné aktualizace vlastní databáze. Značnou nevýhodou je závislost na rychlosti a dostupnosti serverů ČÚZK.

Z tohoto důvodu jsem se rozhodl pro druhou variantu, tedy pro ukládání dat do vlastních jednoduchých databází. Výhodou tohoto přístupu je větší kontrola nad uloženými daty, rychlostí odezvy a dostupností aplikace.

Při volbě bylo samozřejmě třeba zohlednit potenciální velikost databází a frekvenci aktualizace dat. Pro okres Jičín je objem dat malý. Pro celou Českou republiku by databáze v jednom snapshotu zabíraly odhadem 15 GB a při denní aktualizaci by se stahoval řádově 1 GB dat.

V praxi by rozhodnutí záviselo hlavně na způsobu využití aplikace a požadavcích na její rychlost a dostupnost. Při rozšíření mapy na celou Českou republiku by také bylo vhodné optimalizovat způsob uložení, načítání a aktualizace dat.

## Výběr způsobu uložení dat

Zvažoval jsem dva způsoby uložení mapových dat. První možností bylo předem vygenerovat vektorové dlaždice a uložit je do databáze SQLite ve formátu MBTiles. Druhou možností bylo uložit geometrii parcel do databáze PostgreSQL s rozšířením PostGIS a generovat dlaždice podle potřeby.

PostGIS poskytuje rozšířené možnosti práce s geografickými daty. Mezi jeho hlavní výhody patří například prostorové indexy a pokročilé geografické operace. Řešení využívající SQLite a MBTiles je jednodušší na implementaci i provoz.

Z důvodu jednoduchosti aplikace jsem se rozhodl využít SQLite a formát MBTiles. Při vykreslování mapy tak stačí vyhledávat předem vygenerované dlaždice podle jejich souřadnic a úrovně přiblížení. Pokud by se do aplikace v budoucnu přidávaly pokročilejší funkce vyžadující prostorové dotazy nebo by byla při rozšíření na celou Českou republiku potřeba efektivnější aktualizace jednotlivých parcel, klonil bych se spíše k využití PostGIS.

## Systém snapshotů

Při aktualizaci dat může nastat problém, pokud uživatel právě využívá aplikaci. Pokud by se data aktualizovala postupně, uživateli by se mohla zobrazovat mapa v nekonzistentním stavu. Proto jsem zavedl systém, ve kterém je každá publikovaná verze dat uložena jako samostatný snapshot.

Při aktualizaci dat aplikace nejprve ověří, zda se zdrojové ZIP archivy změnily, a podle potřeby je stáhne. Pokud se vstupní data změnila nebo chybí platný snapshot, aplikace zpracuje všechny archivy a vytvoří nový snapshot obsahující obě databáze. V průběhu celé aktualizace je uživateli dostupná původní verze dat. Pokud aktualizace proběhne bez problémů, aplikace atomicky přepne odkaz na aktuální snapshot v souboru `current.json`.

Uživatelé, kteří mají mapu již otevřenou, nadále pracují s původním snapshotem. Díky identifikátoru snapshotu v adresách API pocházejí mapové dlaždice i informace o parcelách ze stejné verze dat. Po opětovném načtení stránky se zobrazí aktuální snapshot. Pokud při aktualizaci nastane chyba, aplikace bude nadále poskytovat původní verzi dat.

## Volba datových sad CP a CPX

ČÚZK poskytuje datové sady INSPIRE CP a CPX ve formátu GML. Zpočátku jsem při implementaci využíval datovou sadu CP, která poskytovala základní geometrické a popisné údaje o parcelách. V průběhu implementace jsem se rozhodl přejít na rozšířenou datovou sadu CPX, která mi umožnila doplnit k parcelám další informace, například druh pozemku a způsob využití pozemku.

## Zhodnocení implementace

Časově nejnáročnější byla implementace importu a aktualizace dat. Pro daný rozsah aplikace považuji zvolené řešení za vhodné. S větším časovým prostorem bych se zaměřil na zátěžové testování a optimalizaci aktualizace dat, aby aplikace plynule fungovala i při rozšíření na celou Českou republiku.
