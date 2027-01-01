#!/usr/bin/env bash
# What docker/image promises whoever runs it, tried on a built image:  tests/image/start.sh <image>
# About a minute. It makes containers and volumes of its own, and removes them.
set -euo pipefail
image=$1
id=openpne-start-$$
hard=(--init --read-only --tmpfs /tmp:mode=1777 --cap-drop ALL --security-opt no-new-privileges:true)

clean() {
    docker ps -aq --filter "label=$id" | xargs -r docker rm -f > /dev/null
    docker volume ls -q --filter "label=$id" | xargs -r docker volume rm > /dev/null
    docker network ls -q --filter "label=$id" | xargs -r docker network rm > /dev/null
    docker image ls -q --filter "label=$id" | xargs -r docker image rm -f > /dev/null
}
trap clean EXIT
step() { echo "- $*"; }
fail() { echo "FAILED: $*" >&2; for c in $(docker ps -aq --filter "label=$id"); do docker logs --tail 15 "$c" >&2; done; exit 1; }
volume() { docker volume create --label "$id" "$id-$1" > /dev/null; }
start() { local name=$1 data=$2; shift 2; docker run -d --label "$id" --name "$id-$name" "${hard[@]}" -v "$id-$data:/data" "$@" > /dev/null; }
once() { local data=$1; shift; docker run --rm -i --label "$id" "${hard[@]}" -v "$id-$data:/data" "$@"; }
healthy() {
    local state
    for _ in $(seq 90); do
        state=$(docker inspect -f '{{.State.Status}} {{.State.Health.Status}}' "$id-$1")
        case $state in "running healthy") return ;; exited*) break ;; esac
        sleep 1
    done
    fail "$1 is $state"
}
# The link is printed once the site answers, which the health check may have seen first.
link() {
    local found
    for _ in $(seq 20); do
        found=$(docker logs "$id-$1" 2>&1 | grep -o '/register/[A-Za-z0-9]*' | tail -n 1) && { echo "$found"; return; }
        sleep 0.5
    done
    fail "$1 gave no link for the first administrator"
}
opens() { docker exec "$id-$1" php -n -r 'exit(@file_get_contents("http://127.0.0.1:8080$argv[1]", false, stream_context_create(["http" => ["header" => "Host: localhost:8080"]])) === false ? 1 : 0);' "$2" || fail "$1 does not open $2"; }

docker network create --label "$id" "$id" > /dev/null
# Both start at once, as with compose.yaml: MySQL answers only some seconds later.
mysql=(--network "$id" -e DB_CONNECTION=mysql -e "DB_HOST=$id-mysql" -e DB_DATABASE=openpne -e DB_USERNAME=openpne -e DB_PASSWORD=openpne)
volume my; start my my "${mysql[@]}" "$image"
docker run -d --label "$id" --name "$id-mysql" --network "$id" --tmpfs /var/lib/mysql \
    -e MYSQL_DATABASE=openpne -e MYSQL_USER=openpne -e MYSQL_PASSWORD=openpne -e MYSQL_RANDOM_ROOT_PASSWORD=yes mysql:8.4 > /dev/null

step "a new site, with the link for its first administrator"
volume data; start first data "$image"; healthy first; first=$(link first); opens first "$first"; opens first /login
docker stop "$id-first" > /dev/null
[ "$(docker inspect -f '{{.State.ExitCode}}' "$id-first")" = 0 ] || fail "it did not stop by itself"

step "an install that was cut off is made again"
docker build -q --label "$id" -t "$id-slow" - > /dev/null <<DOCKERFILE
FROM $image
USER root
RUN echo '<?php sleep(60); throw new RuntimeException("not killed in time");' > /app/database/migrations/2026_07_01_999999_wait.php
USER 1000:1000
DOCKERFILE
volume cut; start killed cut "$id-slow"
for _ in $(seq 60); do [[ $(docker logs "$id-killed" 2>&1) != *_999999_wait* ]] || break; sleep 0.5; done
docker kill "$id-killed" > /dev/null
start cut cut "$image"; healthy cut; found=$(link cut); opens cut "$found"
[[ $(docker logs "$id-cut" 2>&1) == *"starting over"* ]] || fail "it was not cut off"

step "a backup of a stopped site, put into an empty place"
volume copy; once data "$image" backup < /dev/null | once copy "$image" restore
start copy copy "$image"; healthy copy; opens copy "$first"

step "an update that fails, and the way back"
version=$(docker run --rm "$image" sed -n s/^version=//p /app/RELEASE)
docker build -q --label "$id" -t "$id-later" - > /dev/null <<DOCKERFILE
FROM $image
USER root
RUN sed -i 's/^version=.*/version=2999.01.01/' /app/RELEASE && echo '<?php return new class extends Illuminate\Database\Migrations\Migration { public function up(): void { Schema::create("half_way", fn (\$t) => \$t->id()); throw new RuntimeException("planned"); } };' > /app/database/migrations/2999_01_01_000000_planned.php
USER 1000:1000
DOCKERFILE
there_and_back() { # there_and_back <data> <docker argument...>
    local data=$1 backup; shift
    ! once "$data" "$@" "$id-later" < /dev/null > /dev/null 2>&1 || fail "the update did not fail"
    backup=$(once "$data" "$image" sh -c 'echo /data/backups/before-2999.01.01-*.tar' < /dev/null)
    once "$data" "$@" "$image" restore "$backup" < /dev/null
    start "back-$data" "$data" "$@" "$image"; healthy "back-$data"
    [ "$(docker exec "$id-back-$data" cat /data/version)" = "$version" ] || fail "it is not $version again"
}
there_and_back data; opens back-data "$first"

step "the same on MySQL, started together with the site"
healthy my; found=$(link my)
docker stop "$id-my" > /dev/null
there_and_back my "${mysql[@]}"; opens back-my "$found"
[ -z "$(docker exec "$id-mysql" mysql -uopenpne -popenpne openpne -Ne 'show tables like "half_way"' 2> /dev/null)" ] || fail "what the failed update made is still there"
docker stop "$id-back-my" > /dev/null

step "MySQL, on a place where SQLite was used before"
docker exec "$id-mysql" mysql -uopenpne -popenpne -e 'drop database openpne; create database openpne' 2> /dev/null
docker stop "$id-copy" > /dev/null
start mysql-site copy "${mysql[@]}" "$image"; healthy mysql-site; found=$(link mysql-site); opens mysql-site "$found"

echo "all kept"
