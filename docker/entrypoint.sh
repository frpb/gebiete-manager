#!/bin/sh
# Entrypoint für alle App-Container (init, init-db, web, worker).
# Zugangsdaten werden beim allerersten Start automatisch erzeugt und im Volume /secrets abgelegt,
# damit der Stack ohne jede Konfiguration startet.
set -e

SECRETS_DIR=/secrets
DB_NAME=osl
DB_USER=osl
DB_HOST=database:3306
DB_SERVER_VERSION=10.4.34-MariaDB

rand() { php -r 'echo bin2hex(random_bytes('"${1:-24}"'));'; }

# ---------------------------------------------------------------------------------------------
# "init-secrets": läuft einmalig vor der Datenbank und erzeugt fehlende Secrets
# ---------------------------------------------------------------------------------------------
init_secrets() {
    mkdir -p "$SECRETS_DIR"
    cd "$SECRETS_DIR"

    [ -s mysql_password ]      || rand > mysql_password
    [ -s mysql_root_password ] || rand > mysql_root_password
    chmod 644 mysql_password mysql_root_password   # muss für den MariaDB-Container lesbar sein

    if [ ! -s app.env ]; then
        echo "APP_SECRET='$(rand 32)'" > app.env
        echo "Neuer APP_SECRET erzeugt."
    fi

    # Start-Passwort des ersten Admins (wird nur benutzt, solange noch kein Benutzer in der DB existiert)
    if [ ! -s admin_password ]; then
        if [ -n "$ADMIN_PASSWORD" ]; then
            printf '%s' "$ADMIN_PASSWORD" > admin_password
            shown="(aus ADMIN_PASSWORD)"
        else
            pw="$(rand 8)"
            printf '%s' "$pw" > admin_password
            shown="$pw"
        fi
        echo "==============================================================="
        echo " Erster Login für die Weboberfläche (nur bei leerer Datenbank):"
        echo "   E-Mail:   ${ADMIN_EMAIL:-admin@example.com}"
        echo "   Passwort: $shown"
        echo "==============================================================="
    fi

    # runtime.env: komplette Laufzeit-Konfiguration. Im Image ist .env.local ein Link auf diese Datei,
    # damit auch "docker exec osl-web php bin/console ..." die richtige Datenbank kennt.
    db_pass="$(cat mysql_password)"
    {
        echo "# Automatisch erzeugt vom init-Container - nicht von Hand bearbeiten."
        cat app.env
        echo "DATABASE_URL='mysql://${DB_USER}:${db_pass}@${DB_HOST}/${DB_NAME}?serverVersion=${DB_SERVER_VERSION}&charset=utf8mb4'"
    } > runtime.env

    chown root:www-data app.env admin_password runtime.env
    chmod 640 app.env admin_password runtime.env
    exit 0
}

[ "$1" = "init-secrets" ] && init_secrets

# ---------------------------------------------------------------------------------------------
# Secrets laden und Umgebung zusammenbauen
# ---------------------------------------------------------------------------------------------
if [ ! -s "$SECRETS_DIR/runtime.env" ]; then
    echo "FEHLER: $SECRETS_DIR/runtime.env fehlt - ist der init-Container gelaufen?" >&2
    exit 1
fi
set -a
. "$SECRETS_DIR/runtime.env"
set +a
unset ADMIN_PASSWORD

wait_for_db() {
    echo "Warte auf Datenbank ..."
    until php bin/console dbal:run-sql -q "SELECT 1" >/dev/null 2>&1; do sleep 2; done
}

# ---------------------------------------------------------------------------------------------
# "init-db": läuft nach dem Start der Datenbank, vor web. Beendet sich danach.
# ---------------------------------------------------------------------------------------------
init_db() {
    wait_for_db
    echo "Führe Datenbank-Migrationen aus ..."
    php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
    php bin/console messenger:setup-transports --no-interaction
    # Ersten Admin anlegen, solange die Benutzertabelle leer ist
    ADMIN_EMAIL="${ADMIN_EMAIL:-admin@example.com}" \
    ADMIN_PASSWORD="$(cat "$SECRETS_DIR/admin_password")" \
        php bin/console app:authentication:ensure-admin --no-interaction
    echo "Datenbank ist aktuell."
    exit 0
}

case "$1" in
    init-db)
        init_db
        ;;
    worker)
        # Hintergrunddienst (Symfony Messenger), z. B. Entfernungsabfrage der PLZ-Zuordnung. Beendet sich nach einer
        # Stunde bzw. 256 MB und wird von Docker neu gestartet (restart: unless-stopped) - so bleibt er frisch.
        wait_for_db
        mkdir -p var/cache var/log
        chown -R www-data:www-data var
        exec su -s /bin/sh www-data -c "php bin/console messenger:consume async --time-limit=3600 --memory-limit=256M --no-interaction -v"
        ;;
    apache2-foreground)
        wait_for_db
        mkdir -p var/cache var/log var/import var/share var/backup
        chown -R www-data:www-data var
        # Cache mit den echten Laufzeitwerten aufwärmen (als www-data, damit Apache schreiben darf)
        su -s /bin/sh www-data -c "php bin/console cache:warmup --no-interaction" >/dev/null
        ;;
esac

exec docker-php-entrypoint "$@"
