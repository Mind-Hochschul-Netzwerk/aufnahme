# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Projekt

"AK-Tool" – Aufnahmetool der Aufnahmekommission des Mind-Hochschul-Netzwerks (MHN). PHP-8.3-Webanwendung ohne Framework, eigener schlanker Router/DB-Layer (`hengeb/*`-Pakete), Latte-Templates, läuft per Docker Compose.

## Entwicklung

Erstinbetriebnahme:

    $ composer install -d app
    $ make rebuild
    $ make dev

Danach erreichbar unter `https://aufnahme.docker.localhost/` (Zertifikatswarnung ignorieren), Login `webteam` / `webteam1`.

Alle weiteren Make-Targets (Produktion starten, Shell im Container, DB-Zugriff, Logs, Upgrade, …) sind über `make help` selbstdokumentiert.

Es gibt **keine Tests, kein PHPStan/Psalm, keinen Linter und keine CI-Lint/Test-Stufe** (CI baut nur das Image und pusht nach GHCR). Änderungen müssen manuell im Dev-Container verifiziert werden.

Die App erwartet Authelia (SSO) als externen, bereits laufenden Docker-Service (`OIDC_PROVIDER_URL=http://authelia:9091`) – der liegt nicht in diesem Repo.

## Architektur

**Einstiegspunkt:** `app/html/index.php` → `Bootstrap::dispatchRequest()`. `Bootstrap.php` (`App\`-Namespace, PSR-4 auf `app/Classes/`) ist zugleich DI-Container (erweitert `Hengeb\Router\ServiceContainer`) und registriert Modellbindungen für Routen-Platzhalter (z. B. `{id=>antrag}` lädt automatisch ein `Antrag`-Objekt per Repository).

**Routing** erfolgt deklarativ über PHP-Attribute direkt an Controller-Methoden (Paket `hengeb/router`, Quelle liegt im Repo unter `app/vendor/hengeb/router/src/`):
- `#[Route('METHODE /pfad?query')]`, Platzhalter `{name}`, Regex `{[0-9]+:id}`, Modellbindung `{id=>antrag}`
- Zugriffskontrolle: `#[PublicAccess]`, `#[RequireLogin]`, `#[AllowIf(...)]`
- `#[CheckCsrfToken(false)]` deaktiviert CSRF-Prüfung (für Token-authentifizierte Formular-Routen statt Session-Login)
- `#[RequestValue]` bindet einzelne Request-Parameter als Methodenargumente, `#[Inject]` für Properties

**Zentrale Fehlerbehandlung:** `Controller::handleException()` (statisch, registriert in `Bootstrap`) mappt Exception-Typen auf HTTP-Status + Nutzertext, rendert `errorpage.latte` (HTML) oder JSON, je nach Response-Typ der aufgerufenen Methode. Nicht eingeloggte Nutzer werden bei Zugriffsfehlern automatisch zu `AuthController::login` umgeleitet.

**Datenzugriff:** Repository-Pattern über `Hengeb\Db\Db` (eigener schlanker PDO-Wrapper, kein ORM). Repositories schreiben parametrisierte SQL-Queries direkt; Models sind reine Domänenobjekte ohne eigenen DB-Zugriff, erzeugt über `Model::fromDatabase(...)`.

**Verzeichnisse unter `app/Classes/`:**
- `Controller/` – ein Controller je Formular-/Ressourcenbereich, erben von `Controller.php` (Basis mit `render()`, `redirect()`, `handleException()` u. a.). Wichtige Controller: `AuthController` (OIDC/SSO-Login), `NeuController` (neuen Antrag stellen), `AntragController` (Bewertung/Abstimmung durch die Kommission, Gruppe `aufnahme`), `EditController` (nachträgliche Datenänderung durch Antragstellende per Token), `EmailController` (Entscheidungs-Mails versenden, Gruppe `aufnahme`), `TemplateController` (E-Mail-Vorlagen pflegen, Gruppe `aufnahme`), `AktivierungController` (reiner Lesezugriff auf positiv beschiedene Anträge für Gruppe `aktivierung`, siehe Gotchas), `OnboardingController` (interne JSON-API für den externen "mitglieder"-Dienst, nur aus internem IP-Bereich erreichbar).
- `Model/` – `Antrag` (Status-Workflow, siehe unten), `FormData` (Bewerbungsdaten, versioniertes Schema, siehe "Formularversionen"), `Vote`, `Email` (Mail-Audit-Log), `Template`, `User` (Kommissionsmitglied, nur `username`+`realName`).
- `Repository/` – je Model ein Repository; `UserRepository` ist nur ein Klarnamen-Cache (Tabelle `users`), siehe Gotchas.
- `Service/` – `CurrentUser` (Session-Wrapper um `User`, delegiert per `__call`), `EmailService` (SMTP via PHPMailer; `SMTP_HOST=log` schreibt Mails nur ins Error-Log statt sie zu versenden – praktisch für Dev), `OpenIdConnect` (OIDC-Client-Wrapper), `MaintenanceRunner` (läuft bei jedem Request, gedrosselt auf alle 2h via Lockfile `/tmp/letztewartung`: löscht alte Anträge nach Fristen, verschickt Erinnerungsmails).

**Templates:** Latte (`app/templates/`), Ordner je Controller benannt. `layout.latte` ist das zentrale Seitenlayout und bindet CSS/Branding vom externen Mitgliederportal ein (`https://mitglieder.{DOMAINNAME}/css/style.css`). `partials/components.latte` enthält wiederverwendbare Komponenten (Formularfelder, Dialoge, Info-Boxen), `errorpage.latte`/`message.latte` sind generische Fehler-/Meldungsseiten.

**Integration mit dem externen "mitglieder"-Dienst** (separates Repo, intern `http://mitglieder:8080`, öffentlich `https://mitglieder.{DOMAINNAME}`) – das Haupt-Mitgliederportal des Vereins:
- Einwilligungs-/Kenntnisnahme-Texte werden von dort per HTTP-GET geladen (`NeuController::loadAgreements()`).
- Bei Aufnahme wird ein Aktivierungslink dorthin verschickt (`Antrag::getActivationUrl()` → `/aufnahme?token=...`).
- Der Dienst selbst ruft umgekehrt `OnboardingController` auf, um Antragsdaten per Token abzurufen und den Antrag nach Kontoerstellung auf `STATUS_AKTIVIERT` zu setzen.
- Logout leitet ebenfalls dorthin zurück.

## Domänen-Workflow

1. **Antrag stellen** (`NeuController`): E-Mail-Adresse angeben → signierter Token-Link per Mail (`Hengeb\Token\Token`, HMAC mit `TOKEN_KEY`) → Formular ausfüllen (inkl. versionsgebundener Einwilligungs-/Kenntnisnahme-Consent-Tokens) → `Antrag` mit `STATUS_BEWERTEN` wird angelegt, Kommission wird benachrichtigt.
2. **Bewertung/Abstimmung** (`AntragController`, `Vote`): Kommissionsmitglieder (SSO-Login via Authelia/OIDC) geben je Antrag ein Votum ab (`Vote::JA`/`NEIN`/`NACHFRAGEN`/`ENTHALTUNG`). Nur das jeweils neueste Votum pro Mitglied zählt. Ein Antrag gilt als "grün" (`Antrag::getGruen()`), wenn ≥3 Ja-Stimmen vorliegen und kein Nein/Nachfragen-Votum existiert. Statuswechsel erfolgt manuell durch die Kommission.
3. **Status-Konstanten** (`Antrag::STATUS_*`): `NEU_BEWERTEN` (-1, nach Änderung erneut zu bewerten) → `BEWERTEN` (0, offen) → `NACHFRAGEN` (1) / `AUFNEHMEN` (2) / `ABLEHNEN` (3) als Entscheidung → `AUF_ANTWORT_WARTEN` (4, nach Nachfrage-Mail, Bearbeitung via `EditController`-Token) bzw. `AUFGENOMMEN` (5, Aktivierungsmail verschickt) / `ABGELEHNT` (6) → `AKTIVIERT` (7, Endzustand, gesetzt durch `OnboardingController`).
4. Entscheidungs-Mails laufen über editierbare Vorlagen (`TemplateController`), jede versandte Mail wird protokolliert (`EmailRepository`).
5. `MaintenanceRunner` räumt automatisiert auf (Fristen: aktiviert 8 Wochen, unaktivierte Aufnahme-Mail 12 Wochen, abgelehnt 60 Wochen) und verschickt Erinnerungen bei überfälligen Bewertungen/Aktivierungen.

## Formularversionen

Jeder Antrag hat eine `formVersion` (Spalte in `antraege`, für Altbestand 1). `FormData::CURRENT_VERSION` ist die Version neuer Anträge (derzeit 2; Je Version gibt es ein eigenes Schema (`formData.vN.yml`) und Formular-Template (`daten.vN.latte`); Templates binden es per `{include "…/daten.v{$formVersion}.latte"}` ein, `formVersion` muss also vom Controller übergeben werden.

- Formularfelder sind nur bei Anträgen der aktuellen Version änderbar (`FormData::isEditable()`); Status, Voten, Kommentare usw. immer. Antragstellende bekommen beim Edit-Link alter Versionen eine Fehlermeldung mit Verweis auf die Aufnahmekommission.
- Das Schema muss zur Version passen: Felder, die nicht darin stehen, gehen beim nächsten Speichern verloren (auch bei bloßer Statusänderung). Bereits produktiv verwendete Versionen also nicht mehr ändern. **v2 nur zusammen mit dem Mitgliederportal ausrollen** (siehe Schnittstelle unten).
- Neue Version: Schema und Template der letzten Version kopieren, anpassen, `CURRENT_VERSION` erhöhen. Außerhalb von Schema und Template vorausgesetzt werden `vorname`, `nachname` (v1: `mhn_vorname`, `mhn_nachname`), `user_email`, `geburtstag` (nur aktuelle Version) sowie die `kenntnisnahme_*`-/`einwilligung_*`-Felder. Ab v2 haben die Feldnamen kein Präfix `mhn_` mehr.
- `OnboardingController` liefert `formVersion` mit; die Auswertung der Felder ist Sache des Mitgliederportals.
- Schnittstelle zum Portal ab v2 (`AufnahmeController` und `User::AUFGABEN` im Repo "mitglieder"): `formVersion` ist die Zahl 2. Die Feldnamen sind die Spaltennamen der Mitgliederdatenbank (`AufnahmeController::FIELDS`, Schlüssel von `User::AUFGABEN`), dazu `geburtstag`, `user_email` und die Kenntnisnahme-/Einwilligungsfelder. Jedes muss geliefert werden und darf nicht null sein; Checkboxen sind bool, der Rest Text. Die Spaltenlängen stehen im Schema hinter dem Typ (`strasse: text(511)`, gelesen per `FormData::getMaxLengths()`; per `maxlength` im Formular und serverseitig geprüft). Die Checkbox-Beschriftungen in `daten.v2.latte` sind eine wortgleiche Kopie aus `User::AUFGABEN`. Die Reihenfolge der Felder folgt `UserController/form.latte` im Portal. **Portal und Aufnahmetool gemeinsam ausrollen.**
- Die Angaben für die Aufnahmekommission dürfen auch das Begrüßungsteam (Gruppe `aktivierung`) sehen. Der Formulartext nennt als Löschfrist bei Aufnahme acht Wochen (passend zu `deleteOld()`), abweichend vom einen Monat in der Vorlage "AK-MV-Umstellung".
- Die Migration für die Spalte `antraege.formVersion` ist auf allen Systemen ausgeführt (Stand 27.12.2026).

## Gotchas

- `OnboardingController` erlaubt nur direkte Aufrufe aus privaten Netzen ohne `X-Forwarded-For` (`CurrentUser::isBackendConnection()`). Die IP allein reicht nicht, weil auch Traefik eine private Adresse hat. Ein abgewiesener Aufruf wird zum Login (Authelia) umgeleitet.
- Konfiguration läuft durchgängig über `getenv()`, kein zentrales Config-Objekt. Neue Env-Variablen müssen sowohl in `env.sample` als auch in `docker-compose.yml` (`app.environment`) ergänzt werden, sonst kommen sie im Container nicht an.
- Dev/Prod-Modus (Tracy) wird nicht über eine eigene `APP_ENV` bestimmt, sondern daran, ob `DOMAINNAME` auf `localhost` endet.
- `bdump(...)`-Aufrufe in Controllern sind Tracy-Debug-Panel-Ausgaben, u. a. um Token-/Mail-Links lokal ohne echten Mailversand zu testen – beim Arbeiten an Token-Flows nicht versehentlich entfernen.

## Bekannte Erweiterungen (knapper Changelog für nicht aus dem Code ersichtliche Entscheidungen)

- **OIDC `access_denied`:** `AuthController::login()` fängt `Jumbojett\OpenIDConnectClientException` gezielt ab und zeigt bei `access_denied` eine verständliche deutsche Fehlermeldung statt der rohen Exception-Message.
- **Bot-Schutz in `NeuController::initEmailAuth()`:** Honeypot-Feld (`website`) plus signiertes Zeitstempel-Token (`formToken`, mind. 3 Sekunden alt) gegen automatisiertes Mailbombing über das Antragsformular. Bei Verdacht auf Bot wird dieselbe "Prüfe dein Postfach"-Antwort wie bei echten Anfragen gezeigt, nur ohne tatsächlichen Mailversand, damit Bots kein unterscheidbares Feedback erhalten. IP-/E-Mail-basiertes Rate-Limiting ist bewusst (noch) nicht umgesetzt.
- **Totes Code-Fragment entfernt:** `Bootstrap::getLdap()` (referenzierte die nie existierende Klasse `App\Service\Ldap`) wurde ersatzlos gestrichen.
- **LDAP komplett entfernt.** Zugriffsrechte kommen seitdem ausschließlich von Authelia/OIDC (ein `access_denied` bricht den Login ab, siehe oben). `UserRepository` ist jetzt kein LDAP-Client mehr, sondern verwaltet eine eigene DB-Tabelle `users` (`username` PK, `realName`) als reinen Klarnamen-Cache für die Anzeige historischer Voten/Mails/Statusänderungen (es gab nie eine Stelle, die eine vollständige Nutzerliste aus LDAP brauchte – immer nur Einzel-Lookups zu bereits bekannten Usernamen). `AuthController::login()` schreibt bei jedem Login Username+Klarname aus den OIDC-Claims per `UserRepository::upsert()` in diese Tabelle (write-through), die "kein Mitgliedskonto gefunden"-Fehlerseite ist entfallen. `AntragRepository::deleteOld()` ruft zusätzlich `UserRepository::deleteOrphans()` auf, das Cache-Einträge löscht, auf die kein verbliebenes Voten/Mail/`antraege.statusaenderung_username` mehr verweist – die Tabelle wächst also nicht unbegrenzt. Die nie genutzte E-Mail-Adresse wurde aus `Model/User` entfernt. `symfony/ldap` ist aus `composer.json` draußen, `LDAP_*`-Env-Variablen und das externe `ldap`-Docker-Netzwerk sind aus `docker-compose.yml`/`env.sample` entfernt, `php84-ldap` nicht mehr im `Dockerfile`.
  **Migration nötig:** Die neue Tabelle `users` steht nur in `docker/sql/db.sql` (frische Installationen). Für bestehende Datenbanken muss einmalig manuell ausgeführt werden:
  ```sql
  CREATE TABLE `users` (
    `username` varchar(255) NOT NULL,
    `realName` varchar(255) NOT NULL,
    PRIMARY KEY (`username`)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  ```
- **`make help`:** selbstdokumentierendes Target im `Makefile` ergänzt (parst `## `-Kommentare hinter den Target-Zeilen).
- **OIDC-Gruppen als Autorisierungsmodell.** Neben der Gruppe `aufnahme` (volle Kommissionsrechte) gibt es jetzt `aktivierung` (nur Lesezugriff auf positiv beschiedene Anträge). Authelia liefert die Gruppenzugehörigkeit als `groups`-Claim (Scope `groups` wird in `OpenIdConnect` mit angefordert, Property `OpenIdConnect::$groups`); `AuthController::login()` schreibt sie bei jedem Login in die Session (nicht in die `users`-Tabelle, da sicherheitsrelevant und potenziell volatil). `CurrentUser::hasGroup(string $name): bool` ist der Check, den `#[AllowIf(group: '...')]` automatisch aufruft (Konvention des Routers: `hasGroup`/`isGroup`/`group`-Methode zum Attribut-Property-Namen). Alle bisherigen `#[RequireLogin]`-Routen in `AntragController`/`EmailController`/`TemplateController` wurden durch `#[AllowIf(group: 'aufnahme')]` ersetzt – das war notwendig, damit `aktivierung`-Mitglieder (die über denselben OIDC-Client jetzt ebenfalls einloggen können) nicht versehentlich auch Zugriff auf Voten/Kommentare/Mailverlauf der Kommission bekommen. `AktivierungController` (`GET /aktivierung`, `GET /aktivierung/{id}`) prüft zusätzlich explizit den Antragsstatus (nur `STATUS_AUFGENOMMEN`/`STATUS_AKTIVIERT`, sonst `NotFoundException`) und hat bewusst keine POST-Route – die Detailansicht bindet `AntragController/daten.latte` read-only ein (kein `<form>`, kein Speichern-Button). `Controller::home()` und `partials/navigation.latte` leiten/filtern jetzt nach Gruppe statt nur nach Login-Status.
- **Fix in `Controller::handleException()`:** Die Exception-Message wurde bisher für *jede* Exception mit nicht-leerer Message angezeigt, auch im default-Zweig (500, unbehandelte Exceptions) – dadurch konnten technische Interna (z. B. SQL-/Dateipfad-Details aus `Controller::render()` oder `NeuController::handleActionAntrag()`) beim Nutzer landen. Jetzt wird die Exception-Message nur noch für die explizit im `match` behandelten Typen (`InvalidRouteException`, `NotFoundException`, `AccessDeniedException`, `InvalidCsrfTokenException`, `InvalidUserDataException`) durchgereicht; der default-Zweig zeigt immer die generische Meldung, Details landen nur noch im Error-Log. Geprüft: im gesamten `app/Classes/`-Code wird für absichtlich nutzerlesbare Meldungen bereits ausschließlich `InvalidUserDataException`/`AccessDeniedException` verwendet, keine Stelle verließ sich auf das alte Verhalten.
- **Navigation bei Antragsseiten:** Welche Anträge als entschieden gelten, steht in `Antrag::STATUS_ENTSCHIEDEN` (Archivliste und `isEntschieden()`); Detail-, Kommentar- und Mailseiten markieren danach "Offene" oder "Entschiedene Anträge".
- **Eingangsbestätigung:** Nach dem Absenden eines Antrags geht die Vorlage `eingangsbestaetigung` an die antragstellende Person. Sie muss in der Tabelle `templates` vorhanden sein, sonst gibt es nach dem Speichern eine Fehlerseite. `db.sql` enthält sie nur für frische Installationen; in bestehenden Datenbanken muss die Zeile einmalig manuell angelegt werden.
