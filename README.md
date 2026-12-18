# OSL – Verwaltung von PLZ-Bereichen

Symfony-7.4-Anwendung zur Verwaltung von PLZ-Bereichen (Zonen), Ländern, Partnern, Hubs, Produkten,
Postleitzahlen, der PLZ-Zuordnung und CSV-Exporten. Doctrine ORM 3 / DBAL 4, Twig, Bootstrap 5.3,
Turbo, Stimulus und AssetMapper.

## Aufbau des Repos

```
Dockerfile, docker-compose.yml   <- Docker / Portainer
docker/                          <- Apache-, PHP- und Entrypoint-Konfiguration
html/                            <- das Symfony-Projekt
```

## Start mit Docker / Portainer

Der Stack läuft ohne jede Konfiguration:

```
docker compose up -d --build
```

**Portainer:** Stacks → Add stack → Repository. Trage die Repository-URL ein, bei privatem Repo mit
Benutzer und Personal Access Token (Leserecht „Contents“ genügt), und klicke auf „Deploy the stack“. Der Compose-Pfad
`docker-compose.yml` ist der Standard. Für Updates nach einem Push: Stack → „Pull and redeploy“.

| Service  | Aufgabe |
|----------|---------|
| init     | erzeugt beim ersten Start DB-Passwörter, `APP_SECRET` und das Admin-Passwort und beendet sich |
| init-db  | führt nach dem Start der Datenbank die Migrationen aus, legt den ersten Admin an und beendet sich |
| web      | Website (Apache/PHP 8.2), Port **8480** |
| database | MariaDB 10.4 (nicht von außen erreichbar) |

Startreihenfolge: init → database (healthy) → init-db → web. `init-db` läuft bei jedem Redeploy erneut
und spielt neue Migrationen ein. Schlägt eine Migration fehl, startet `web` nicht; die Ursache steht im Log
von `osl-init-db`.

### Umgebungsvariablen (optional, Portainer: „Environment variables“)

| Variable         | Standard                  | Bedeutung |
|------------------|---------------------------|-----------|
| `HTTP_PORT`      | `8480`                    | Port der Weboberfläche |
| `ADMIN_EMAIL`    | `admin@example.com`       | Login (E-Mail) des ersten Admins |
| `ADMIN_PASSWORD` | zufällig erzeugt          | Start-Passwort des ersten Admins, mind. 12 Zeichen |
| `DEFAULT_URI`    | `http://localhost:8480`   | Basis-URL für Links aus der Konsole |

`ADMIN_EMAIL` und `ADMIN_PASSWORD` wirken nur, solange die Benutzertabelle leer ist.

## Erster Login

Beim ersten Start schreibt der Container `init` das Admin-Passwort ins Log:

- Portainer: Containers → `osl-init` → Logs
- Konsole: `docker compose logs init`

Login ist die E-Mail aus `ADMIN_EMAIL` (Standard `admin@example.com`). Der erste Admin bekommt die Rollen
`ROLE_ADMIN` und `ROLE_ZONE_EDIT`. Weitere Benutzer legst du in der Oberfläche unter „Benutzer“ an.

Alle Zugangsdaten liegen im Docker-Volume `secrets` und bleiben bei Neustart und Redeploy erhalten.

## Daten

Das Repo enthält **keine Daten**. Die einzige Migration (`html/migrations/Version20261216194415.php`) legt nur das
Schema an. Ein neuer Stack startet mit leeren Tabellen und dem ersten Admin.

Daten kommen über die **Datensicherung im Dashboard** (nur Administratoren):

1. Im Quellsystem: Dashboard → Datensicherung → „Sicherung herunterladen“ (`.sql.gz`).
2. Im Container-System als Admin anmelden: Dashboard → Datensicherung → „Sicherung einspielen“.

Das Einspielen ersetzt den gesamten Datenbestand, Benutzer eingeschlossen. Danach gelten die Logins aus der Sicherung.
Vorher wird der aktuelle Stand automatisch unter `var/backup` gesichert; im Container liegt das im Volume `app_backup`.

Sicherungen aus der Zeit vor der Basis-Migration enthalten noch die alten Migrationsnummern. Das schadet nicht:
Beim nächsten Redeploy erkennt `init-db`, dass die Tabellen existieren, und vermerkt die Basis-Migration nur als ausgeführt.

Sicherungsdateien gehören nicht ins Repo (`*.sql`, `*.sql.gz` und `var/` stehen in `.gitignore`).

## HTTPS

Der Stack spricht nur HTTP. Für den Zugriff von außen einen Reverse Proxy mit TLS davorschalten
(z. B. Nginx Proxy Manager oder Traefik). Proxies in den Docker-Netzen (`172.16.0.0/12`) werden automatisch
erkannt. Läuft der Proxy woanders, seine IP in `TRUSTED_PROXIES` eintragen, sonst leitet Symfony
z. B. nach dem Login auf `http://` statt `https://` weiter.

## Nützliche Befehle

```
docker exec -it osl-web php bin/console app:authentication:create-user <email>
docker exec -it osl-web php bin/console app:authentication:grant-role <email> ROLE_ADMIN
docker compose logs -f web
```
