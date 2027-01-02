#!/usr/bin/env bash
# Starts the servers of tests/Integration/Server/TlsServerTest.php (ADR-018): PostgreSQL and
# MariaDB, in the images the workflow pins, each with a certificate for 127.0.0.1 that an
# authority made here signs. They listen on 127.0.0.2 too, an address the certificate lacks.
#
#   tools/ci/tls-servers.sh start [postgres|mariadb]   # both without a name
#   tools/ci/tls-servers.sh stop
#
# "start" writes the variables of the tests to $GITHUB_ENV, or prints them:
#
#   eval "$(tools/ci/tls-servers.sh start)" && composer test
set -euo pipefail
umask 077

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
name="${KARIRICODE_DATABASE_TLS_NAME:-kariricode-database-tls}"
directory="${RUNNER_TEMP:-${TMPDIR:-/tmp}}/$name"
declare -A ports=([postgres]=15432:5432 [mariadb]=13306:3306) # here:in the container

# The image of a service, with its digest: the workflow stays the only place that pins it. The first
# one with the name is that of the job "check"; the matrix of the job "servers" comes after it.
image() {
    sed -n "s/^ *image: \($1:.*\)$/\1/p" "$root/.github/workflows/ci.yml" | sed -n 1p
}

authority() {
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 \
        -subj "/CN=$1" -keyout "$directory/$1.key" -out "$directory/$1.pem"
}

certificates() {
    authority authority
    authority other-authority
    openssl req -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -subj '/CN=database.test' \
        -keyout "$directory/server.key" -out "$directory/server.csr"
    openssl x509 -req -in "$directory/server.csr" -CA "$directory/authority.pem" -CAkey "$directory/authority.key" \
        -set_serial 1 -days 2 -extfile <(echo 'subjectAltName = IP:127.0.0.1') -out "$directory/server.pem"
}

# run <service> <user of the server> <docker options> -- <command of the image>
run() {
    local service="$1" owner="$2" options=()
    shift 2
    while [[ "$1" != -- ]]; do
        options+=("$1")
        shift
    done
    shift
    # The server reads a key of its own user only, and the mounted one belongs to who runs this.
    docker run --detach --name "$name-$service" --memory 512m \
        --publish "127.0.0.1:${ports[$service]}" --publish "127.0.0.2:${ports[$service]}" \
        --volume "$directory/server.pem:/tls/server.pem:ro" --volume "$directory/server.key:/tls/server.key:ro" \
        "${options[@]}" --entrypoint sh "$(image "$service")" -c '
            owner="$1"; shift
            for file in server.pem server.key; do
                cp "/tls/$file" "/etc/$file" && chown "$owner" "/etc/$file" && chmod 600 "/etc/$file"
            done
            exec docker-entrypoint.sh "$@"' sh "$owner" "$@" >/dev/null
}

start_postgres() {
    run postgres postgres --env POSTGRES_USER=kc --env POSTGRES_PASSWORD="$password" --env POSTGRES_DB=kc_test -- \
        postgres -c ssl=on -c ssl_cert_file=/etc/server.pem -c ssl_key_file=/etc/server.key
    # The temporary server of the first start listens on a Unix socket only.
    ready postgres pg_isready -h 127.0.0.1 -U kc -d kc_test
    export_variable KARIRICODE_DATABASE_PGSQL_TLS_URL "pgsql://$login@127.0.0.1:${ports[postgres]%:*}/kc_test"
}

start_mariadb() {
    run mariadb mysql --env MARIADB_USER=kc --env MARIADB_PASSWORD="$password" --env MARIADB_DATABASE=kc_test \
        --env MARIADB_RANDOM_ROOT_PASSWORD=1 -- \
        mariadbd --ssl-cert=/etc/server.pem --ssl-key=/etc/server.key
    ready mariadb healthcheck.sh --connect --innodb_initialized
    export_variable KARIRICODE_DATABASE_MYSQL_TLS_URL "mysql://$login@127.0.0.1:${ports[mariadb]%:*}/kc_test"
}

ready() {
    local service="$1" attempt
    shift
    for attempt in {1..60}; do
        if docker exec "$name-$service" "$@" >/dev/null 2>&1; then
            return
        fi
        sleep 1
    done
    echo "$service did not answer after $attempt seconds:" >&2
    docker logs --tail 40 "$name-$service" >&2 || true
    exit 1
}

export_variable() {
    if [[ -n "${GITHUB_ENV:-}" ]]; then
        echo "$1=$2" >>"$GITHUB_ENV"
    else
        echo "export $1='$2'"
    fi
}

stop() {
    docker rm --force --volumes "$name-postgres" "$name-mariadb" >/dev/null 2>&1 || true
    rm -rf "$directory"
}

case "${1:-}" in
    start)
        stop
        mkdir -p "$directory"
        certificates
        password="$(openssl rand -hex 16)" # disposable: these servers live as long as the tests
        login="kc:$password"
        for service in ${2:-postgres mariadb}; do
            "start_$service"
        done
        export_variable KARIRICODE_DATABASE_TLS_CA_FILE "$directory/authority.pem"
        export_variable KARIRICODE_DATABASE_TLS_OTHER_CA_FILE "$directory/other-authority.pem"
        ;;
    stop) stop ;;
    *)
        echo "usage: ${0##*/} start [postgres|mariadb] | stop" >&2
        exit 2
        ;;
esac
