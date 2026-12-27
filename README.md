# Extraliga ICS

Kalendáre zápasov slovenskej hokejovej **Tipsport ligy** vo formáte ICS – pre každý klub zvlášť alebo celú ligu. Odber funguje v Google Calendar, Apple Calendar, Outlooku, Home Assistante (Remote Calendar) aj v [Živom obraze](https://zivyobraz.eu).

Živá verzia: https://extraliga.strakamatus.com

## Použitie

| URL | Obsah |
|---|---|
| `/` | zoznam klubov s tlačidlom „Pridať do kalendára“ |
| `/snv.ics` | zápasy jedného klubu (kód tímu zo SZĽH) |
| `/all.ics` | celá liga |
| `/snv.ics?short=1` | v názve udalosti len kódy tímov (`SNV – LMI`), vhodné pre e-ink |

Kódy tímov: `BBY` `KOS` `LMI` `MIC` `NIT` `POP` `PRE` `SBA` `SNV` `TRE` `ZIL` `ZVO`

## Ako to funguje

- Skript stiahne stránku [Program a výsledky](https://www.hockeyslovakia.sk/sk/stats/results/1197/tipsport-liga) z hockeyslovakia.sk najviac raz za 4 hodiny a uloží ju do `cache/`.
- Ak zdroj nie je dostupný, použije poslednú uloženú verziu.
- Každý zápas má stabilné UID podľa ID zápasu SZĽH, takže presunutý termín sa v kalendári aktualizuje a nevznikne duplikát.
- Pri odohratých zápasoch je v názve udalosti výsledok.

## Inštalácia

Požiadavky: PHP 8+ s rozšíreniami `curl` a `dom`, Apache s `mod_rewrite` (pre pekné URL).

1. Nahraj `index.php` a `.htaccess` na hosting.
2. Uprav konštanty na začiatku `index.php` (hlavne `UID_DOMAIN`).
3. Hotovo – priečinok `cache/` sa vytvorí sám.

Na nginx sa `.htaccess` ignoruje, použi tvar `index.php?team=snv`.

Lokálny test bez sťahovania:

```bash
SOURCE_FILE=stranka.html php index.php team=SNV
```

## Nová sezóna

SZĽH má pre každú sezónu iné ID súťaže. Na začiatku sezóny treba v `index.php` prepísať `SOURCE_URL` (číslo `1197`) a `SEASON_LABEL`.

## Upozornenie

Neoficiálny projekt, nie je spojený so SZĽH. Dáta pochádzajú z [hockeyslovakia.sk](https://www.hockeyslovakia.sk), termíny bez záruky.
