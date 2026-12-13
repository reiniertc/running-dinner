# Running Dinner

Inschrijfsite en automatische tafelverdeling voor een buurt-running dinner. Deelnemers schrijven zich in als kookduo via een afgeschermde link; de organisatoren maken met één klik een verdeling over voor-, hoofd- en nagerecht en krijgen de WhatsApp-berichten voor de avond kant-en-klaar.

PHP 8.4 + SQLite in één Docker-container. Geen externe diensten, geen JavaScript-frameworks, geen tracking.

## Functies

- Landingspagina met hero (eigen foto als achtergrond), instelbare uitlegblokken (kop, inleiding, blokken met icoon, titel en tekst; placeholders {straten}, {max}, {rondes}), straten, aftelklok tot de deadline, programma en onderaan het inschrijfformulier
- Inschrijven met straat (keuzelijst), huisnummer, dieetwensen en mobiel per persoon, voorkeursgang, opmerkingen
- Wijzigen of afmelden via de organisatie (geen persoonlijke links in omloop)
- Instelbaar programma: onderdelen toevoegen met naam en tijd, elk "aan tafels" (verdeeld over kookduo's) of "gezamenlijk" (één adres: verzorgd door een kookduo of op een vaste locatie)
- Verdeling: elk kookduo verzorgt één onderdeel, partners als gast aan verschillende tafels, zo min mogelijk herhaalde ontmoetingen (simulated annealing, toont het theoretische minimum)
- Optioneel: programma tonen, voorkeur opgeven voor het te verzorgen onderdeel
- App-berichten per ronde met verzendtijd, kokbriefjes met anonieme dieetwensen, CSV-export
- Installatiewizard en instellingenpagina: organisatoren, programma, straten, introductietekst, achtergrondafbeelding

## Installatie

```
git clone https://github.com/reiniertc/running-dinner.git
cd running-dinner
docker compose up -d --build
docker logs running-dinner        # toont de installatiecode
```

Open `http://<host>:8087/admin.php`, vul de installatiecode en de instellingen in. Daarna toont **Instellingen** de link voor deelnemers (`/?e=…&t=…`).

**Portainer:** Stacks → Add stack → Repository:

| Veld | Waarde |
|---|---|
| Repository URL | `https://github.com/reiniertc/running-dinner` |
| Repository reference | `refs/heads/main` |
| Compose path | `docker-compose.yml` |
| Environment variables | `RD_DATA_PATH` = vaste map voor de data (bijv. `/volume1/docker-data/running-dinner`), optioneel `RD_PORT` (standaard 8087) |

De installatiecode staat daarna in Containers → running-dinner → Logs. Updates: stack → *Pull and redeploy*. Door `pull_policy: build` bouwt Portainer het image steeds opnieuw uit de laatste code, ook als *Re-pull image* aan staat.

**Achter een reverse proxy** (Synology, nginx, Traefik): zet HTTPS op de proxy en stuur door naar poort 8087. `X-Forwarded-For` wordt standaard vertrouwd vanaf privé-netwerken; beperk dat met `RD_TRUSTED_PROXIES` (komma-gescheiden IP's/CIDR's).

### Structuur

| Pad (container) | Inhoud |
|---|---|
| `/var/www/html` | `public/`: `index.php` (deelnemers), `admin.php` (beheer), `bg.php` (achtergrond) |
| `/var/www/lib` | Code: instellingen, planner, berichten, CLI |
| `/var/www/data` | Volume: SQLite-database, achtergrond, rate-limit-bestanden |

### Commandline

```
docker logs running-dinner                                                    # installatiecode, PHP-fouten
docker exec -u www-data running-dinner php /var/www/lib/cli.php token         # installatiecode opnieuw tonen
docker exec -u www-data running-dinner php /var/www/lib/cli.php reset-password <naam>
```

Gebruik `-u www-data`, anders ontstaan bestanden in het datavolume die Apache niet kan schrijven.

## Beveiligingsopzet

### Dreigingen

| Dreiging | Kans | Impact |
|---|---|---|
| Buitenstaander vindt de pagina (zoekmachine, scanner) | middel | spam-inschrijvingen, inzage eigen formulier |
| Link wordt doorgestuurd buiten de straat | middel | onbekenden schrijven zich in |
| Brute force op codes of beheerwachtwoord | laag | toegang |
| Lekken persoonsgegevens (namen, adressen, telefoon, dieet) | laag | AVG; dieet kan gezondheidsinformatie zijn (allergie) |
| CSRF, XSS, SQL-injectie, CSV-injectie | laag | manipulatie of datalek |

### Maatregelen

**1. Toegang deelnemers: twee codes in de URL**
- `e` = code per editie, `t` = code van het bericht in de straatapp. Elk 10 tekens uit 31 symbolen (≈ 50 bit), samen ≈ 99 bit: niet te raden.
- De codes staan in de database (die bevat sowieso alle inschrijvingen), zodat organisatoren de deellink in het beheer kunnen zien; vergelijking met `hash_equals` (timing-veilig).
- Twee codes geven geen extra sterkte ten opzichte van één lange code. Het voordeel zit in **los roteren**: lekt de link, dan in Beheer → Instellingen een nieuwe t-code maken en een nieuw bericht in de straatapp plaatsen. Bestaande inschrijvingen blijven intact.
- Geldige codes → sessiecookie (HttpOnly, Secure, SameSite=Lax, nieuwe sessie-ID) en direct een redirect naar de URL zonder codes. Daarmee verdwijnen de codes uit adresbalk, schermafbeeldingen en doorgekopieerde links.
- Ongeldig of geen code → kale **404**: de pagina verraadt niet dat ze bestaat.
- Sessies zijn gekoppeld aan de huidige codes: na rotatie vervallen alle open sessies.

**2. Geen persoonlijke links**
- Na inschrijving kan een duo binnen dezelfde browsersessie nog wijzigen; daarna via de organisatie. Er gaan geen extra toegangslinks rond.

**3. Brute force en spam**
- Rate limit per IP: 10 foute codes per uur (daarna 429), 5 foute beheerlogins per 15 min; 0,4 s vertraging per fout.
- Honeypot-veld in het formulier; bots krijgen een nep-bevestiging.
- Eén inschrijving per adres.

**4. Installatie en beheer**
- De installatiewizard vraagt een eenmalige installatiecode die alleen in de containerlog staat. Wie als eerste de URL opent, kan de installatie dus niet overnemen.
- Wachtwoord kwijt: `docker exec -u www-data running-dinner php /var/www/lib/cli.php reset-password <naam>`.
- Eigen sessie los van de deelnemerssessie.
- Persoonlijke accounts per organisator (wachtwoord ≥ 12 tekens) met bcrypt (`password_hash`), timing-gelijke afhandeling van onbekende namen.
- Sessie verloopt na 2 uur inactiviteit.

**5. Applicatie**
- Alle formulieren met CSRF-token; alle queries met prepared statements; alle output via `htmlspecialchars`.
- Headers: Content-Security-Policy met nonce (geen externe bronnen, geen inline scripts zonder nonce), `frame-ancestors 'none'`, `Referrer-Policy: no-referrer` (codes lekken niet naar andere sites), `nosniff`, HSTS, `no-store`, `noindex`.
- Alleen `public/` is webroot; `lib/` (code) en `data/` (database) staan buiten de webroot en zijn read-only resp. alleen voor de container schrijfbaar. Geen `.htaccess` nodig.
- Achter de Synology-reverse-proxy: X-Forwarded-For wordt alleen gevolgd vanaf `trusted_proxies`, zodat rate limiting per echte bezoeker werkt.
- CSV-export neutraliseert waarden die met `= + - @` beginnen (formule-injectie in Excel).
- Invoervalidatie: straat uit vaste lijst, huisnummer via patroon, lengtelimieten.

**6. Privacy (AVG)**
- Alleen noodzakelijke gegevens; dieetwensen en telefoon optioneel; expliciete toestemming bij inschrijving.
- Dieetwensen zijn mogelijk gezondheidsgegevens (allergieën). Kokbriefjes tonen ze daarom **zonder naam**.
- Achtergrondafbeelding: alleen JPEG/PNG, max. 5 MB; EXIF (GPS, camera), XMP, IPTC en PNG-tekstblokken worden verwijderd, alleen de oriëntatie blijft. De afbeelding is alleen zichtbaar met toegang tot de pagina.
- Na afloop: in beheer "Gegevens wissen" (inschrijvingen, verdeling, rate-limit-bestanden; optioneel ook alle instellingen).

### Restrisico's
- De codes staan in de toegangslogs van de reverse proxy en de container (GET-parameters). Na het event de stack verwijderen.
- Iedereen met de straatlink kan zich inschrijven; controle op echte buren gebeurt in het beheerscherm.
- Rate limiting per IP helpt niet tegen een gedistribueerde aanval; met ≈ 99 bit entropie is dat geen praktisch risico.

## Verdeling

- Elk kookduo verzorgt één programmaonderdeel thuis; bij de overige tafelrondes zijn beide personen los gast, **aan verschillende tafels** (instelling "partners splitsen").
- **Gezamenlijke onderdelen** (bijv. aperitief, borrel): verzorgd door de vast ingedeelde duo's, anders door één duo met die voorkeur, anders op de locatie uit de instellingen. Er blijven altijd genoeg duo's over voor de tafelrondes.
- **Tafelrondes**: per ronde is "max. aan tafel" instelbaar (standaard 6, inclusief het kokende duo, dus 4 gasten). Elke ronde krijgt minimaal ⌈deelnemers ÷ max⌉ kookduo's; extra duo's gaan naar de ronde met de minste tafels. Toewijzing: vast > voorkeur > willekeurig. Past het niet, dan meldt het beheer hoeveel kookduo's ontbreken.
- Vuistregel bij max. 6 en drie tafelrondes: het aantal kookduo's moet deelbaar zijn door 3 en iedereen kookt. Bij 18 duo's ontmoet niemand elkaar twee keer.
- Duo's met rol "alleen gast" verzorgen niets.
- Simulated annealing minimaliseert herhaalde ontmoetingen aan tafel; meerdere herstarts, beste wint. Een seed maakt de uitkomst reproduceerbaar.
- Het beheerscherm toont het aantal paren dat elkaar vaker dan één keer treft en het theoretische minimum voor de tafelindeling. Grote tafels geven onvermijdelijk herhalingen.
- Na wijzigingen in inschrijvingen of programma waarschuwt het beheer dat de verdeling verouderd is.
- Gebruik unieke roepnamen: dubbele namen worden gesignaleerd, omdat ze in de app-berichten niet te onderscheiden zijn.

## Werkwijze rond het event

1. Installeren, instellingen invullen, link in de straatapp delen.
2. Beheer: duo's die niets verzorgen op "alleen gast"; eventueel vaste onderdelen (bijv. wie het aperitief verzorgt).
3. Na de deadline: verdeling maken, controleren, zo nodig opnieuw met een andere seed.
4. Kokbriefjes (gang, aantal gasten, anonieme dieetwensen) een paar dagen vooraf sturen.
5. Appgroep aanmaken met de telefoonnummers uit beheer/CSV.
6. Op de avond de berichten kopiëren op de aangegeven verzendtijden.
7. Na afloop: gegevens wissen.

## Licentie

MIT
