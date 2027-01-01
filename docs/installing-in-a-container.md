# Running a site in a container

One container holds a whole site: the web server, PHP, image conversion, the queue, the scheduled tasks and live updates.
All that belongs to the site is in one volume, `/data`. It needs Docker with Compose, on x86-64 or ARM64.

There is no published image yet: it is built from the source, which takes a few minutes.

## To try it

```bash
git clone https://github.com/openpne/openpne.git
cd openpne
docker build -f docker/image/Dockerfile -t openpne .
docker run -p 8080:8080 -v openpne:/data -e APP_TIMEZONE=Asia/Tokyo openpne
```

The last lines it prints hold a link to register as the administrator. The site is at <http://localhost:8080> and sends no mail.
Where that port is taken, another one goes into the address too: `-p 3000:8080 -e APP_URL=http://localhost:3000`.

To show it to a phone in the same network, `APP_URL` is the address of this machine there, such as `http://192.168.1.10:8080`. Without
https, browsers leave out what the CAPTCHA, passkeys and push notifications need: turn the CAPTCHA off in the admin panel before you
invite anyone.

## For people to use

The site has a folder of its own, with the source in it and a copy of
[`docker/image/compose.yaml`](../docker/image/compose.yaml) beside that:

```bash
mkdir sns && cd sns
git clone https://github.com/openpne/openpne.git
cp openpne/docker/image/compose.yaml .
```

Put the address of the site in `APP_URL` in the copy, and its time zone in `APP_TIMEZONE`, then:

```bash
docker compose up -d
docker compose logs openpne      # the link to register as the administrator
```

- **The address** has to lead to the machine, with ports 80 and 443 free: the container gets the certificate for https itself. Behind
  a proxy that already has one, the file shows the two lines to change. The proxy has to let bodies of 32 MB through (nginx:
  `client_max_body_size 32m`).
- **A folder in place of the volume**, as on a NAS: `./data:/data`, with the folder owned by user 1000, or with its owner as
  `user: "1026:100"` under `openpne:`.
- **Mail** is off until it is set up in the file. Without it, members sign in with a login ID and join by invitation links.
- **The database** is SQLite in the volume, or a MySQL container of its own, which the file has as lines to uncomment.
  A site does not move from one to the other by this; that is [changing-database-engine.md](changing-database-engine.md).
- **Other settings** of [`.env.example`](../.env.example) go under `environment`. The keys of the site are made at the first start, in
  `/data/.env`.
- **Commands** of the other guides run as `docker compose exec openpne php artisan …`. After one that changes the keys, such as
  `openpne:replace-keys`, `docker compose restart` gives them to all parts of the container.

## Updating

```bash
git -C openpne pull
docker compose build --no-cache
docker compose up -d
```

`--no-cache` also brings in the security updates of the system inside, so it is worth doing now and then without a new release. The
site goes on while the image is built. The new container brings the database up to date as it starts; the site is down for that time.
It first takes a backup into `/data/backups`, and keeps the last three; `OPENPNE_BACKUP_BEFORE_UPDATE: "false"` leaves that to you, for
a large database that is copied in another way. If the update fails, the log says so and prints the command that puts the backup back.
The earlier image it asks for is the one built from the source as it was: `git -C openpne checkout` the earlier commit, then
`docker compose build`.

## Backups

The first writes the whole site, its database and keys included, to one file while the site runs. The others put it back, here or on
another machine, where MySQL has to run first if the site uses it (`docker compose up -d mysql`):

```bash
docker compose exec -T openpne openpne backup > site.tar.gz

docker compose stop openpne
docker compose run --rm -T openpne restore < site.tar.gz
docker compose up -d
```

What was there before is kept in `/data/backups`. A copy from MySQL does not go into MariaDB, or the other way. A database without
the `.env` of `/data` has lost its keys, and the container does not start on one.

## With changes of your own

The image is built from the source in `openpne` as it is, changed or not ([changing-the-source.md](changing-the-source.md)). Given a
version with `-site.` at each build, the site is not started by mistake with a plain release, which lacks the changes:

```bash
docker compose build --build-arg VERSION=2027.01.01-site.1
docker compose up -d
```

## Speed, and what can go wrong

The application starts once and answers many requests ([worker-mode.md](internals/worker-mode.md)). If a change of your own does not go
with that, `OPENPNE_WORKER_MODE: "false"` starts it anew for each request. `OPENPNE_PHP_PROCESSES`, 5 by default, is how
many requests are worked on at once.
