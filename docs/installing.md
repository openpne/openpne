# Installing on a server

Sets up a site for people to use, from a release. To look at OpenPNE on your own machine first, the
README's [Docker Compose setup](../README.md#try-it-on-your-own-machine) is shorter. Moving a site to a later release is
[updating.md](updating.md); bringing one over from OpenPNE 3 is
[upgrading-from-openpne3.md](upgrading-from-openpne3.md), which starts from an earlier release and that release's own guides.

The commands are the ones for Ubuntu 26.04 LTS, and a site at `https://sns.example.com`. That
system is the example, not a requirement: whatever meets
[What the server needs](#what-the-server-needs) runs a site. On another system, adapt the package
names, service commands and configuration paths to that system. Where a path or a service name
below carries `8.5`, it is the version of PHP the system packages. Ubuntu 24.04 LTS packages PHP
8.3, which the site does not run on.

**Not every command below is for you.** Where a step can be done in more than one way, the ways
are headed **Either** and **Or**: do one of them and skip the others. The **Either** is the way
this guide takes when nothing asks for another: a user made for the site, the release's archive,
and nginx with PHP-FPM.

In the examples for PHP-FPM, the web server and the worker, a comment separates **what the site
needs** from **what is yours** to set for your server. The names `openpne` and `/srv/openpne` are
this guide's own: others do as well, used throughout.

An AI agent doing the install starts from [installing-with-an-agent.md](installing-with-an-agent.md).

A server you administer is what the steps assume. A host where you cannot is covered by
[installing-on-a-shared-host.md](installing-on-a-shared-host.md), and one container that holds all of it by
[installing-in-a-container.md](installing-in-a-container.md).

## What the server needs

- **PHP 8.5 or later**, for the web server and on the command line, with the extensions `ctype`,
  `curl`, `dom`, `exif`, `fileinfo`, `filter`, `gd`, `hash`, `iconv`, `intl`, `libxml`, `mbstring`,
  `openssl`, `pcre`, `session`, `tokenizer`, `xml`, `zlib`, and
  `pdo_sqlite` or `pdo_mysql` for the database. The tests run on PHP 8.5 and 8.6, and on x86-64
  and ARM64. Have `gmp` or `bcmath` as well, `gmp` the faster: without either, reading the passkey data anyone can
  post to sign in can take seconds of CPU a request, and
  [push notifications](#8-push-notifications-optional) are slower. The queue worker's job timeouts
  need `pcntl` on the command line.
- **A database**: SQLite 3.26.0 or later, as the library `pdo_sqlite` runs on, or MySQL 8.4. Any
  MySQL from 8.0.17 works too: that is the first with the `utf8mb4_0900_bin` collation the tables
  use. MariaDB 10.11 or later works as well, through a connection of its own
  ([Or: MySQL or MariaDB](#or-mysql-or-mariadb)); its search and name order differ from MySQL's
  ([MariaDB](internals/text-comparison.md#mariadb)). A SQLite site also needs the `sqlite3`
  extension on the command line, which takes the backup [updating.md](updating.md) asks for.
- **A web server** that hands requests to PHP, such as nginx with PHP-FPM or Apache.
- **A host name for the site alone**, such as `sns.example.com`, with the site at its root. A
  subdomain of a domain that serves something else does. Under a path, such as
  `https://example.com/sns/`, the Modern pages do not work, and `php artisan openpne:check` refuses
  such an `APP_URL`. A site that was at an address under a path redirects it, as
  [Moving from an address under a path](#moving-from-an-address-under-a-path) says.
- **A shell** on the server. Cron is not required: step 6 uses it for the scheduler, which a site
  runs without, and offers it as one way to run the queue.
- Nothing to build with, when the release is installed from its archive. A release taken from git
  is built on the server and needs Composer 2 and Node.js 26 as well, and the `sodium` extension on
  the command line, without which Composer refuses one of the libraries.

```bash
sudo apt install php-cli php-curl php-mbstring php-xml php-intl php-zip php-gd php-gmp php-bcmath unzip
```

The database's packages come in [step 2](#2-write-the-settings) and the web server's in
[step 4](#4-serve-it), each with the way you choose there.

GD decodes a picture in the PHP process, at about 8 bytes for each pixel
`OPENPNE_IMAGE_MAX_SOURCE_PIXELS` counts (each row at its width rounded up to 1024). Its default,
12,600,000, a 12 MP phone photo, fits PHP's default `memory_limit` of 128M with OPcache on, as PHP's
packages ship it; with 256M or more and OPcache on, `25600000` takes every picture up to the 5000 px
side limit, and `php artisan openpne:check` states the most a web `memory_limit` holds. Set a larger
value before the site first meets such a picture: one refused under a lower value comes back only
with `php artisan openpne:image-cache warm --retry-failed`, the site's icons with `rebuild`. The
packages above build PHP against the system's libgd, which takes that memory outside `memory_limit`,
so the limit does not stop it: the web lines of `openpne:check` state how large a PHP process grows
instead, and the server needs room for it. With PHP's bundled GD, a command that draws pictures,
such as `openpne:image-cache`, can need a larger `memory_limit` than the command line's, and
`openpne:check` states the `php -d memory_limit=` to run it with.

The site keeps its derived copies of the pictures in `storage`, which take about as much disk as the pictures
again. Where disk is short, `php artisan openpne:image-cache prune --days=90` deletes the full-size copies made
more than 90 days ago, and the site makes one again when someone opens that picture. One refused
under a pixel limit lowered since is not made again until the limit is raised and `warm --retry-failed` is run.
Try it with `--dry-run` first, which only counts them. Without `--days` it deletes only what a changed image setting left behind.

## The site user and its directory

**One user runs everything**: PHP for the web server, every `php artisan` command, cron and the
queue worker. A command run as someone else, `root` included, leaves files in `storage/` that the
site cannot write to afterwards, and the next request that needs one answers with a 500
(`sudo chown -R <site user>:<its group> /srv/openpne` puts that right).

That user owns one directory, with the release in a directory of its own inside:

```
/srv/openpne/                    owned by the site user
/srv/openpne/site/               the release; the web server serves site/public
/srv/openpne/database.sqlite     the database, when it is SQLite
```

The release's directory is replaced as a whole by every update from an archive, which is why the
database is kept beside it and why its parent belongs to the site user.

Who the site user is follows from the web server you will use in step 4. **Do one of the two
below.**

### Either: a user made for the site (PHP-FPM, under nginx or Apache)

```bash
sudo useradd --system --create-home --home-dir /srv/openpne --shell /bin/bash openpne
sudo chmod 755 /srv/openpne               # the web server reads site/public through it
sudo -iu openpne
```

From here on, the commands without `sudo` are run in that shell, as `openpne`, and the ones with
`sudo` in your own.

### Or: Apache's own user (Apache with mod_php)

Instead of the section above: skip this if you made a user there. With `mod_php`, PHP runs as
Apache's user, `www-data`, so that user is the site user and owns the directory:

```bash
sudo mkdir /srv/openpne
sudo chown www-data:www-data /srv/openpne
sudo -u www-data bash
```

From here on, the commands without `sudo` are run in that shell, as `www-data`, and the ones with
`sudo` in your own. Where the guide names `openpne` as the site's user or its group, read
`www-data`; the MySQL user of step 2 is another matter and keeps its name.

## 1. Put the release in place

**Do one of the two below.**

### Either: from the release's archive

As the site user, download the [release](https://github.com/openpne/openpne/releases), check it and
unpack it (`YYYY.MM.DD` stands for its version in every line, with the `.1` of one such as `2027.01.01.1`; the `.zip` does as well).
Take the one at the top of the list:

```bash
cd /srv/openpne
curl -LO https://github.com/openpne/openpne/releases/download/vYYYY.MM.DD/openpne-YYYY.MM.DD.tar.gz
curl -LO https://github.com/openpne/openpne/releases/download/vYYYY.MM.DD/SHA256SUMS
sha256sum --check --ignore-missing SHA256SUMS
tar -xzf openpne-YYYY.MM.DD.tar.gz     # or unzip; makes /srv/openpne/openpne-YYYY.MM.DD
mv openpne-YYYY.MM.DD site
cd site
```

### Or: from git

Instead of the section above: skip this if you unpacked an archive. A release without an archive,
or a site that will carry changes of its own, is the release's tag taken from git and built in
place, which needs Composer 2 and Node.js 26 on the server (Ubuntu packages Composer as `composer`,
but an older Node.js):

```bash
git clone --branch vYYYY.MM.DD https://github.com/openpne/openpne.git /srv/openpne/site
cd /srv/openpne/site
composer install --no-dev --optimize-autoloader
npm ci
npm run build
```

## 2. Write the settings

```bash
cp .env.example .env
chmod 600 .env
chmod o-rwx storage bootstrap/cache       # logs, keys, cached settings: the site user's alone
```

Set these in `.env` before anything else runs. What a site that serves people needs:

```ini
APP_ENV=production
APP_DEBUG=false
```

`APP_DEBUG=true` shows settings and source to whoever causes an error.

What is yours, with this guide's values as the example:

```ini
APP_NAME="Example SNS"
APP_URL=https://sns.example.com
APP_TIMEZONE=Asia/Tokyo
LOG_LEVEL=warning
```

- `APP_URL` is the address members use. Links in mail start with it, and a request for any other
  host name is refused.
- `APP_TIMEZONE` is the clock the whole site shows, for every member. Changed later, posts show the same
  moments on the new clock, and the dates and start times of events stay as they were written
  ([runtime.md](internals/runtime.md#site-timezone)).
- `LOG_LEVEL` is how much the site logs; `warning` leaves out the routine lines.

Then the database. **Do one of the two below.**

### Either: SQLite

```bash
sudo apt install php-sqlite3
```

The database is a file, at a path outside the release's directory. In `.env`:

```ini
DB_CONNECTION=sqlite
DB_DATABASE=/srv/openpne/database.sqlite
DB_JOURNAL_MODE=WAL
DB_SYNCHRONOUS=NORMAL
```

```bash
touch /srv/openpne/database.sqlite
chmod 600 /srv/openpne/database.sqlite
```

Of the four `.env` lines, the site needs the first two. The other two are how a site that serves
people runs on SQLite ([changing-database-engine.md](changing-database-engine.md)): set them
before it does.

### Or: MySQL or MariaDB

Instead of the section above: skip this if you chose SQLite.

```bash
sudo apt install php-mysql
```

In a MySQL server of yours, a database made for the site (`utf8mb4`), with a user that owns it:

```sql
CREATE DATABASE openpne CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin;
CREATE USER 'openpne'@'localhost' IDENTIFIED BY '...';
GRANT ALL PRIVILEGES ON openpne.* TO 'openpne'@'localhost';
```

In `.env`:

```ini
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=openpne
DB_USERNAME=openpne
DB_PASSWORD=...
```

On MariaDB 10.11 or later, make the database with `COLLATE utf8mb4_nopad_bin` and write
`DB_CONNECTION=mariadb`: the `mariadb` connection names MariaDB's own collations, which every MariaDB
from 10.11 has, while 10.11 has no `utf8mb4_0900_bin`.
The connection also turns `innodb_snapshot_isolation` off in its own sessions, whatever the server's
global value: OpenPNE takes its locks as MySQL, which has no such check, needs them.

A MySQL server shared by many sites needs its table definition cache sized as
[runtime.md](internals/runtime.md#table-definition-cache) says.

## 3. Create the site

```bash
php artisan key:generate
php artisan openpne:install               # the schema, the initial data and the keys AI apps sign in with
```

For more than about 100 people, run `php artisan openpne:install --large` instead: talks then start by
notifying members of mentions and replies only, not of every message. The administrator can change it
later, under "Talk notification default" in the community settings.

`key:generate` writes `APP_KEY` into `.env`. Sessions and everything the site encrypts depend on
it: keep it with your backups, and do not generate it again.

## 4. Serve it

**Do one of the three below**: one that goes with the site user you chose. The first two are
spelled out; the third is made of their parts.

### Either: nginx with PHP-FPM

```bash
sudo apt install nginx php-fpm
```

PHP runs as the site user, in a PHP-FPM pool of its own:

```ini
; /etc/php/8.5/fpm/pool.d/openpne.conf
[openpne]
; What the site needs: PHP as the site user, on a socket nginx can open, taking uploads this large,
; with PHP's default memory_limit.
user = openpne
group = openpne
listen = /run/php/openpne.sock
listen.owner = www-data
listen.group = www-data
php_admin_value[upload_max_filesize] = 16M
php_admin_value[post_max_size] = 32M
php_admin_value[memory_limit] = 128M
; Yours: how many PHP processes the server keeps. These are a small server's numbers.
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
```

The two sizes follow the upload caps in `.env` (`OPENPNE_IMAGE_MAX_UPLOAD_KB`,
`OPENPNE_FILE_MAX_UPLOAD_KB`): PHP's default of 2M refuses most photos.

`memory_limit` is the most one PHP process takes for a request. 128M holds the default picture limit
([What the server needs](#what-the-server-needs)), and a page takes a few MB of it. Any process can
reach it, with a picture to draw or a large request body, from someone signed in or not, so choose
`pm.max_children` to fit that many times `memory_limit` in the memory you leave PHP: 10 at 128M is
1.3 GB. With the system's libgd, a picture's memory is held outside `memory_limit`: count each
process at `memory_limit` or the size `openpne:check` states, whichever is larger.

A request body is bounded in four places, in this order. The web server refuses one over
`client_max_body_size` (Apache: `LimitRequestBody`) before PHP reads it. PHP leaves a form over
`post_max_size` unread. The site then refuses a body that is not a form, such as JSON, with 413 once
it passes 1 MiB, or a JSON body once it names more than 10,000 keys, before the framework reads it. Last, the site answers 413 to any body whose declared length is
over `post_max_size`. A request past `memory_limit` fails alone. Keep the web server's limit at
`post_max_size`, and lower both only as far as the upload caps allow.

```nginx
# /etc/nginx/sites-available/openpne
server {
    # Yours: the name and the port the site answers on, and its certificate.
    listen 80;
    listen [::]:80;
    server_name sns.example.com;

    # What the site needs: the release's public/ as the root, every other path handed to
    # index.php, PHP reached through the pool's socket, and a request body as large as PHP takes.
    # A path ending in .php runs only as a file that exists (`openpne:check` places one to ask the
    # web's PHP). Every path under /f/ goes to index.php, as the file links there, OpenPNE 3's
    # /f/show/{id}.php among them, may end in .php.
    root /srv/openpne/site/public;
    index index.php;
    client_max_body_size 32m;

    location / {
        add_header X-Content-Type-Options nosniff;
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        try_files $uri =404;
        fastcgi_pass unix:/run/php/openpne.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
        # Only for a port other than 80 and 443: the name and port of APP_URL. Debian's fastcgi_params leaves the port out.
        # fastcgi_param HTTP_HOST sns.example.com:8080;
        gzip off;
    }

    location ^~ /f/ {
        rewrite ^ /index.php last;
    }

    location ^~ /index.php/f/ {
        rewrite ^ /index.php last;
    }

    # What a site should have, though it runs without: static text compressed, the hashed assets
    # cached for good, and files whose names start with a dot refused.
    gzip on;
    gzip_types text/css application/javascript text/javascript image/svg+xml;
    gzip_comp_level 6;
    gzip_vary on;

    location /build/assets/ {
        try_files $uri =404;
        # Optional: send the smaller brotli copies the release has. First: sudo apt install libnginx-mod-http-brotli-static
        # brotli_static on;
        add_header Cache-Control "public, max-age=31536000, immutable";
        add_header X-Content-Type-Options nosniff;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/openpne /etc/nginx/sites-enabled/openpne
sudo systemctl restart php8.5-fpm
sudo systemctl reload nginx
```

What the static rules are for, and why the pages PHP answers with are left uncompressed
(`gzip off`), is in [runtime.md](internals/runtime.md#static-asset-delivery).

### Or: Apache with mod_php

Instead of the section above: skip this if you set up nginx.

```bash
sudo apt install apache2 libapache2-mod-php
sudo a2enmod rewrite headers deflate setenvif
```

The release's `public/.htaccess` carries the rewrite, the compression and the cache header, so the
virtual host has to allow it, and to keep Apache's own configuration from compressing the pages
PHP answers with:

```apache
# /etc/apache2/sites-available/openpne.conf
<VirtualHost *:80>
    # Yours: the name and the port the site answers on, and its certificate.
    ServerName sns.example.com

    # What the site needs: the release's public/ as the root with its .htaccess in force, and a
    # request body and uploads this large, with PHP's default memory_limit.
    DocumentRoot /srv/openpne/site/public
    <Directory /srv/openpne/site/public>
        AllowOverride All
        Require all granted
    </Directory>
    LimitRequestBody 33554432
    php_admin_value upload_max_filesize 16M
    php_admin_value post_max_size 32M
    php_admin_value memory_limit 128M

    # What a site should have, though it runs without: the pages PHP answers with left
    # uncompressed.
    <FilesMatch "\.php$">
        SetEnv no-gzip 1
    </FilesMatch>
</VirtualHost>
```

```bash
sudo a2ensite openpne
sudo systemctl restart apache2
```

### Or: Apache with PHP-FPM

Instead of both sections above. Apache can hand PHP to a PHP-FPM pool, as nginx does, in place of
running it itself with `mod_php`. PHP then runs as a user made for the site and not as Apache's,
which makes this the Apache setup to prefer. This guide does not spell it out; it is made of what
the two sections above show:

- the site user is the one made for the site, the first **Either** of
  [The site user and its directory](#the-site-user-and-its-directory);
- the packages are `apache2` and `php-fpm` (not `libapache2-mod-php`), and the pool is the one of
  the nginx section;
- the `a2enmod`, `a2ensite` and restart lines are those of the `mod_php` section, with `proxy_fcgi`
  added to the modules `a2enmod` enables;
- the virtual host is the one of the `mod_php` section, without its `php_admin_value` lines
  (the pool has them) and with `.php` handed to the pool's socket: inside the `FilesMatch` block,
  `SetHandler "proxy:unix:/run/php/openpne.sock|fcgi://localhost"`.

## 5. HTTPS, and a proxy in front

Serve the site over HTTPS. With `APP_ENV=production` every link the site writes is `https://` and
its cookies are sent over HTTPS only, wherever TLS ends: over plain `http://` the pages load and
nobody can sign in.

Where TLS ends decides one line of `.env`, `TRUSTED_PROXIES`: the addresses the site believes
when they say which client a request came from. Something in front of the web server (a load
balancer, a CDN, another nginx) is that client as far as the site can see, so without the line
every member has the proxy's address and the limits on sign-in attempts count everyone together.
**Do one of the three below.**

### Either: nothing in front

TLS ends in the web server of step 4: add the certificate to its configuration. Once the host name
points at the server and port 80 is open to the internet, Certbot gets a certificate from Let's
Encrypt, writes it into the site's configuration, redirects `http://` to `https://` and renews it:

```bash
sudo apt install certbot python3-certbot-nginx     # for Apache, python3-certbot-apache
sudo certbot --nginx -d sns.example.com            # for Apache, --apache
```

The setting stays empty, as `.env.example` has it:

```ini
TRUSTED_PROXIES=
```

### Or: one proxy in front

Instead of the section above. A load balancer or another web server ends TLS and passes requests
on; name its address, as the web server of step 4 sees it:

```ini
TRUSTED_PROXIES=10.0.0.5
```

### Or: several proxies, or a range of them

Instead of both sections above. A CDN reaches the server from many addresses; name the ranges it
publishes and each proxy between it and the web server as well, separated by commas with no space
after them (a space in an unquoted value makes `.env` unreadable, and every page fails):

```ini
TRUSTED_PROXIES=203.0.113.0/24,198.51.100.0/24,10.0.0.5
```

With a proxy in front, it has to send `X-Forwarded-For` and to pass the `Host` header through
unchanged. Name no address that anyone other than a proxy can send requests from: whoever can is
believed about the address they come from. See
[runtime.md](internals/runtime.md#reverse-proxy--https).

A proxy in front can hand the web server each visitor's own address as well; the setting then stays
empty, though `php artisan openpne:check` warns of the proxy's headers, seen on a request the server
makes to itself. To tell, sign in from a browser off the server once step 9 has made the first
account, and read the address the site recorded:

```bash
grep -rh --include='security-*.log' login.success storage/logs | sort | tail -n 1
```

If its `ip` is the address you connect from (from the same network, the first field of
`echo $SSH_CLIENT` in your own SSH session), leave the setting empty. If it is the proxy's, every
member has it: name the proxies, as whoever runs them lists them.

### Sign in through an access proxy (optional)

Where a service in front of the site already asks everyone to sign in, such as Cloudflare Access, the site
can take its word for who they are, and nobody types a password a second time. In the application's
settings at Cloudflare, copy the team domain and the **Application Audience (AUD) Tag** into `.env`:

```ini
OPENPNE_PROXY_SIGN_IN_ISSUER=https://example.cloudflareaccess.com
OPENPNE_PROXY_SIGN_IN_AUDIENCE=<the AUD tag>
```

`php artisan openpne:check` then says whether the proxy's keys can be read.

- **The email address decides.** Whoever the proxy lets through is signed in as the member with that
  address. Where there is none, the login page says so. A member with another address signs in there
  with the password and changes the address in the settings. A new person can register without a mail
  where anyone may register, and otherwise needs an invitation.
- **The password stays.** It is asked for before a sensitive change and at the admin panel's entry, with a
  link for whoever forgot it, and signs in where the proxy signs nobody in. A second factor is not asked for at a sign-in through the
  proxy: require it there.
- **Whom to let in is decided at the proxy.** Signing a member's other devices out does not hold for long,
  as the proxy signs them in again. To keep a member out, stop their sign-in in the admin panel or remove
  them at the proxy.
- **Close the ways around the proxy** all the same (a tunnel, or a firewall that takes only the proxy's
  addresses). A request that comes past it signs nobody in by itself, but meets the ordinary login page.
- **AI apps do not get through the proxy's own login page.** To use them, let `/mcp`,
  `/oauth/token`, `/oauth/register` and `/.well-known/*` past it (at Cloudflare, an application of their
  own with a Bypass policy). Each checks its own key.

Another proxy works when it sends a signed JWT with an `email` in a header and publishes its keys as a
JWK set at an `https://` address: name them with `OPENPNE_PROXY_SIGN_IN_HEADER`, `OPENPNE_PROXY_SIGN_IN_KEYS_URL`
and `OPENPNE_PROXY_SIGN_IN_LOGOUT_URL`. How it works: [security.md](internals/security.md#signing-in-through-an-access-proxy).

### Sign in with Google or another account (optional)

Members can sign in with an account they have elsewhere, beside a password or in its place: Google, LINE, or any
service that speaks OpenID Connect, such as Microsoft Entra ID, Okta, Auth0 or a Keycloak of your own. At the
service, register the site as a web application (a confidential client) with this redirect URI, the name
being the one you give the service below:

```
https://sns.example.com/login/with/google/callback
```

Then name each service in `.env`, with the client ID and secret it gave you:

```ini
OPENPNE_SIGN_IN_PROVIDERS=google,company
OPENPNE_SIGN_IN_GOOGLE_CLIENT_ID=
OPENPNE_SIGN_IN_GOOGLE_CLIENT_SECRET=
OPENPNE_SIGN_IN_COMPANY_NAME="Example Inc."
OPENPNE_SIGN_IN_COMPANY_ISSUER=https://login.microsoftonline.com/<tenant ID>/v2.0
OPENPNE_SIGN_IN_COMPANY_CLIENT_ID=
OPENPNE_SIGN_IN_COMPANY_CLIENT_SECRET=
```

`google` and `line` need no more than that. Any other name is yours to choose (letters, digits and `_`) and
needs the issuer, the address under which the service publishes `/.well-known/openid-configuration`; it has to
begin with `https://` and may be inside your own network. `php artisan openpne:check` says for each whether it
could be read, and which redirect URI to register, which goes by `APP_URL`.

- **A member connects the account first**, under "External accounts" in the settings, after an identity check.
  Until then the login page says that the account is not connected. The address on the account decides nothing.
- **Your own organization's service** can do without that step: with
  `OPENPNE_SIGN_IN_COMPANY_OWNS_ADDRESSES=true`, whoever signs in there is the member with the same email
  address, and is connected at the first sign-in. Set it only for a service whose addresses are handed out by
  you or by someone you trust as much: whoever can put a member's address on an account there can sign in as
  them, and neither disconnecting the account nor a new password keeps them out. For Google it then covers Gmail addresses and those of organizations on Google Workspace.
- **Newcomers can register with it**, without choosing a password. Who may register is still the registration
  mode's to say: where registration is open, anyone with such an account; otherwise whoever was invited. An
  address the service has confirmed needs no mail of its own; without one the person is asked for theirs first.
- **A member without a password** proves who they are, before a change to their account or at the admin panel's
  entry, by signing in at the service again. That needs a service that says when they signed in (the claim
  `auth_time`); where it does not, they can change nothing until they set a password by "Forgot
  your password?" on the login page. In Entra ID you add `auth_time` to the app
  registration as an optional claim of the ID token. All of this was tried with Keycloak, not yet with the real
  Google, LINE or Entra ID: try it with an account of your own before you invite people.
- **Their last way to sign in cannot be removed**, and they can set a password at any time.
- **Members with a password** go on using it for identity checks. A new password disconnects their accounts, and
  they connect them again. Two-factor authentication is asked for either way.
- **An account stopped at the service** cannot sign in any more, but devices signed in already stay so until
  they are logged out, unless you [have the site ask](#log-out-who-is-stopped-there). To put a member out at once,
  stop their sign-in in the admin panel.
- **Before you take a service out of `.env`**, have the members without a password set one: it is their way in.

How it works: [security.md](internals/security.md#signing-in-through-an-identity-provider).

#### For an organization

Three more settings make the site one that people enter with your organization's account and nothing else,
and leave with it. Each works without the others.

**Members by signing in.** Whoever signs in at the service for the first time becomes a member, without an
invitation:

```ini
OPENPNE_SIGN_IN_COMPANY_OWNS_ADDRESSES=true
OPENPNE_SIGN_IN_COMPANY_REGISTERS=example.com,example.co.jp
```

- **Name the domains** of the addresses that may join, each in full (`example.com` does not cover
  `sales.example.com`). `*` takes everyone the service signs in: only for a service where nobody but your
  own people has an account.
- **For Google** the domain is the one of your organization on Google Workspace, and `*` and `gmail.com` are
  refused, since anyone can have a Google account.
- **They are a member at once**, under the name the service gives. Where it gives none, or the site
  requires a profile item at registration, they fill in the form first.
- **The registration mode** does not matter, except that nobody joins while registration is closed.
- **On a site that has members already**, one who registered with another address and has not connected their account
  is a newcomer to it, and gets a second membership. Have such members connect the account, or change their address,
  before you set it: `php artisan openpne:check` counts them.
- **To keep someone out**, stop their account at the service. Stopping their sign-in in the admin panel is enough
  only for a member with the address they have there, or with the account connected; a member you delete can sign
  in again as a new one.

**External sign-in only.** The login page has the services alone, and no password is asked for or taken:

```ini
OPENPNE_SIGN_IN_EXTERNAL_ONLY=true
```

- **Before you set it**, sign in with the service yourself, and run `php artisan openpne:check` after it: it counts
  the members who cannot sign in any more, having neither connected an account nor an address by which
  `OWNS_ADDRESSES` would know them.
- **When the service is down**, nobody can sign in. Take the line out of `.env` (and run `php artisan optimize`
  again if the site uses it), and the passwords members had work as before,
  except for whoever cancelled the registration of a passkey or an app meanwhile, who sets a new one.
- **A passkey or an authenticator app** is still asked for as the second step of whoever has set one up. A passkey alone
  signs nobody in.
- **When someone's account at the service was made anew**, it is another account to the site. With
  `OWNS_ADDRESSES` set, an administrator disconnects the old one from the member's row in the admin panel, and the
  new one is connected by its address at the next sign-in.
- **Identity checks** go by signing in at the service again, so it has to send `auth_time` (above). Where it does not,
  nobody without a passkey can open the admin panel or change their account: open the panel once by the account, as a
  member without a password, before you rely on it.
- **Mail templates you have edited** may still tell members to change their password: look through those of the
  sign-in notices.
- **Do not set it on a site behind an access proxy** that signs members in: that needs no login page.

##### Log out who is stopped there

Once someone's account at the service is stopped or deleted, their devices are logged out here as well:

```ini
OPENPNE_SIGN_IN_COMPANY_SIGNS_OUT_STOPPED=true
```

- **How soon:** a member using the site is asked after every 10 minutes. One who is away is asked after about once an hour, as long
  as anyone uses the site, and gets no push notifications from then on. No cron job is needed.
- **What the service has to allow:** the scope `offline_access`, with which it gives the site a refresh token. In
  Keycloak whoever signs in needs the role `offline_access`, which accounts made there have but imported ones may not; in Entra ID you add it to the app registration's delegated permissions. Google needs nothing, but has each person agree once.
  Some services refuse the sign-in of anyone they do not allow it for: sign in yourself before you rely on it.
- **Everyone who has connected an account there is logged out once** when you set it, since the site can ask only
  after those who signed in since. After that `php artisan openpne:check` counts those it cannot ask after.
- **Their AI connections stop too**, and those of their AI accounts, until they sign in again; some AI apps then have to be connected anew.
- **Someone who can sign in another way** can come back by it: with a password, or a passkey. Set `EXTERNAL_ONLY` as well to leave them none.
- **Their membership and posts stay.** When the account is let in again there, they sign in as before.
- **When the service does not answer**, nobody is logged out, and the site asks again later. The exception is a service that takes
  each refresh token once ("Revoke Refresh Token" in Keycloak): a member whose answer was lost on the way signs in once more.
- **A copy of the site**, such as a backup restored to try it, asks with the same tokens. Take the line out of the copy's `.env`
  before it is opened, or at a service that takes each token once the members of the real site are logged out.
- **Behind an access proxy** that signs members in, the proxy brings a stopped member straight back. Stop them there.
- **Where the service lets people in by place or device** (Conditional Access in Entra ID, for example), the site asks from its own
  server, not from the person's device. Exempt it, or everyone is logged out every 10 minutes.
- **LINE** has no accounts that an organization stops, so the setting does nothing there.
- This was tried with Keycloak, not yet with the real Google or Entra ID: try it by stopping a test account.

## 6. Background work

Both parts run as the site user.

### The queue

The site needs this one: mail, notifications and the sizes of a posted picture are queued, and
nothing is sent until something works the queue. **Do one of the three below.**

#### Either: a worker kept running by systemd

With Apache's user, `User=www-data` and `Group=www-data`:

```ini
# /etc/systemd/system/openpne-worker.service
[Unit]
Description=OpenPNE queue worker
After=network.target

[Service]
# What the site needs: the worker as the site user, in the release's directory, started again
# whenever it exits.
User=openpne
Group=openpne
WorkingDirectory=/srv/openpne/site
ExecStart=/usr/bin/php artisan queue:work --sleep=3 --tries=3 --max-time=3600
Restart=always
# Yours: how long systemd waits before starting it again.
RestartSec=5

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl enable --now openpne-worker
```

The three options of `queue:work` are yours as well: seconds to wait when the queue is empty,
attempts before a job counts as failed, and seconds after which the worker exits so that a fresh
one takes over.

#### Or: the queue from cron

Instead of the section above, where no process can be kept running. A line in the site user's
cron (`crontab -e` in its shell, or `sudo crontab -u www-data -e` for Apache's user) works the
queue once a minute:

```
* * * * * cd /srv/openpne/site && php artisan queue:work --stop-when-empty >> /dev/null 2>&1
```

#### Or: no worker

Instead of both sections above, where there is no cron either. In `.env`:

```ini
QUEUE_CONNECTION=deferred
```

Each job then runs at the end of the request that queued it. The mails and push notifications of a post
announced to many members go out one after the other, from one PHP process: about five minutes for 2,000 mails
at 0.15 s each. On a host that stops long processes the rest go out after later visits. Where thousands
are mailed about each post, one of the two ways above is better.
[runtime.md](internals/runtime.md#queue) and [images.md](internals/images.md#drawn-when-posted) say
what this way and the one before it give up.

### The scheduler

Recommended, not required. A line in the site user's cron (as above):

```
* * * * * cd /srv/openpne/site && php artisan schedule:run >> /dev/null 2>&1
```

A site without it runs, with three differences. The front page's issue of the day is published when
the page is first opened after 06:00, not by the schedule. Old notifications are deleted a few seconds
an hour as members visit, so a large site takes days to catch up. And link cards that nothing refers to
any more are never removed: their rows and images pile up
([runtime.md](internals/runtime.md#scheduled-tasks)).

### Redis (optional)

The cache and the queue are kept in the database, and need nothing else. A server that has Redis can
keep them there, with PHP's `redis` extension. In `.env`:

```ini
CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
# A name of this site's own. Two sites with the same one mix up their settings and their mails.
REDIS_PREFIX=sns-example-com-
```

- `QUEUE_CONNECTION=redis` needs a worker, as `database` does.
- Leave `SESSION_DRIVER=database`. With the sessions in Redis, members are signed out after two hours without a
  visit instead of 30 days, and cannot see the list of the devices they are signed in on.
- Set Redis's `maxmemory-policy` to `noeviction`. Another policy lets it throw away waiting mails when it is full.
- `php artisan cache:clear` empties the whole Redis database the cache is in, whatever the prefix. For several sites on one
  Redis, give each a `REDIS_CACHE_DB` number of its own (1 as shipped).
- The site cannot answer while the Redis it uses is down. A request gives up on one that does not answer after
  about 15 seconds: `REDIS_TIMEOUT` (3 seconds) for a connection and `REDIS_READ_TIMEOUT` (5 seconds) for an
  answer, each tried again.

### Live updates (optional)

A talk or a message conversation that is open on Modern asks the site every 8 seconds whether something new was written. Where
a process can be kept running, it is told at once instead, and asks once a minute besides. In `.env`, with a secret of the
site's own (`openssl rand -hex 32`):

```ini
OPENPNE_LIVE_URL=http://127.0.0.1:7070
OPENPNE_LIVE_SECRET=...
```

The process reads the same file, and holds the connections of the open pages, up to 950:

```ini
# /etc/systemd/system/openpne-live.service
[Unit]
Description=OpenPNE live updates
After=network.target

[Service]
# What the site needs: the hub as the site user, started again whenever it exits. It answers on
# this server alone; members reach it through the web server.
User=openpne
Group=openpne
ExecStart=/usr/bin/php -n /srv/openpne/site/bin/live-hub.php --listen=127.0.0.1:7070
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

`-n` leaves out PHP's extensions, none of which it needs, and with them half its memory. For nginx, inside `server`:

```nginx
    location = /.well-known/mercure {
        proxy_pass http://127.0.0.1:7070;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        # What was told goes out at once, and a connection stays open for as long as the page.
        proxy_buffering off;
        proxy_read_timeout 1h;
        # Yours: nginx keeps this much for each open page, and the messages are a few bytes.
        proxy_buffer_size 1k;
        gzip off;
    }
```

```bash
sudo systemctl enable --now openpne-live
sudo systemctl reload nginx
php artisan openpne:check --only=web     # as the site user: says whether both ways to it work
```

- **HTTP/2** (`http2 on;` beside `listen 443 ssl`) keeps the connections of one browser from using up the six it allows a site.
- nginx needs a connection to the browser and one to the hub for each open page: raise `worker_connections` for many.
- **Apache** gives each open page a thread or a process of its own for as long as it is open. Leave this off there, or put
  nginx in front.
- **Behind a CDN or a proxy**, that one has to pass the answer on as it comes, and leave the connection open for a minute without
  a word.
- While the process is stopped, pages go back to asking every 8 seconds. Restart it after an update.
- **More than 950 open pages**: `--workers=4` holds four times as many, and 16 is the most. It needs PHP's `pcntl`, which `php -n` has on Debian
  and Ubuntu.

**Several sites on one server** can share one process. Give each a secret of its own and the same `OPENPNE_LIVE_URL`, and
start the process, as a user of its own, with a file that has a line for each site, its `APP_URL` and its secret:

```
https://sns.example.com 5f0c...
https://club.example.org 9b71...
```

```
ExecStart=/usr/bin/php -n /srv/openpne/live-hub.php --listen=127.0.0.1:7070 --sites=/etc/openpne-live-sites
```

The file is read again when it changes, so a site is added or taken out without a restart. Let only that user read it. No site hears of
another's messages, as each proves itself with its own secret. The script needs nothing beside it, so a copy outside the sites will do.

## 7. Mail

Until mail is set up, `MAIL_MAILER=log` sends nothing, and the site still says a message was sent
(it is written to `storage/logs/` only at `LOG_LEVEL=debug`). The site depends on mail for
registration and invitation links, for getting back into an account (password resets), for notices of changes to an account, and for the notifications a
member has switched on. For an SMTP server, in `.env`:

```ini
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=sns@example.com
MAIL_FROM_NAME="${APP_NAME}"
```

Mail leaves through the queue, so nothing is sent until the queue of step 6 is in place.

Once the site has its administrator (step 9), *Settings → Mail template settings → Send a test mail*
in the admin panel sends one to your own address, and says why when the mail server does not take it.

### A site that sends no mail

A site can run without sending a single mail, with no mail server and no sender address. It is decided in `.env`, not in
the admin panel (`php artisan openpne:setup` offers it as "Never"):

```ini
OPENPNE_MAIL_ENABLED=false
```

Nothing then leaves the site by mail, whatever the `MAIL_` settings say, and the screens stop offering what needs it.
Any value other than `true`, `on`, `yes` and `1` counts as off.

**For every site on a server at once**, set the variable in the environment of PHP instead, where it wins over each site's
`.env`. Every PHP that runs the sites needs it:

| PHP | Where |
| --- | --- |
| PHP-FPM | `env[OPENPNE_MAIL_ENABLED] = "false"` in the pool's file, with the quotes (without them PHP-FPM does not start) |
| Apache with mod_php | `SetEnv OPENPNE_MAIL_ENABLED false` |
| A worker of systemd (step 6) | `Environment=OPENPNE_MAIL_ENABLED=false` under `[Service]` |
| cron | `OPENPNE_MAIL_ENABLED=false` on a line of its own above the jobs |
| The command line | `export OPENPNE_MAIL_ENABLED=false` in `~/.profile` and `~/.bashrc` of the site user, as each kind of shell reads one of them |

`php artisan openpne:check`, run in the shell you use for the site, fails when the web and the command line disagree. It does not see
cron or a worker.

**On a site already in use**, let the queue run empty first, since a worker sends what was queued until it is started again.
Then change the setting, restart PHP-FPM and the workers, and where the site uses `php artisan optimize`, run it again.
Members go on signing in with their address, which is then no more than a name. Each is asked on the home page to make a
password reset code or choose someone who helps, and `php artisan openpne:check` counts those who have not. Links already mailed work until they expire.

What is different on such a site:

- **Registering**: a member makes an invite link, and the person who opens it chooses a login ID and a password. "Anyone
  can register" works as "Invite only", since it rests on a mailed link. Under "Admin invite only", administrators make
  the links.
- **A forgotten password**: the member sets a new one with the password reset code, which the site shows once, at
  registration, and shows anew whenever they make another in the settings. Changing the password ends the code, and the site asks
  for a new one. A member can also choose a friend who helps: the member reads a number on their screen to them, and the friend
  enters it. A member with neither needs you: once you
  are sure who is asking, `php artisan openpne:member:password-page <ID, login ID or address>` prints a page where they set
  a new one, within 24 hours. This goes for administrators too, so whoever runs the server is the last resort.
- **The first administrator** (step 9) can be invited by a login ID: `php artisan openpne:admin:invite hanako`. The first
  page after registering shows their password reset code: write it down before going on.
- **Notices** of a new sign-in or a changed password, and to the administrators of a withdrawal or a request for more
  member seats, appear on the notifications page. Push notifications (step 8) are the only ones that reach someone who does
  not have the site open.
- **An address** cannot be added or changed by the member, since only a mailed link can confirm it.

A site that sends mail can take people without an address as well: *Settings → Registration settings → Let people register
without an email address*. What is said above of the invite link and the code then goes for them.

## 8. Push notifications (optional)

With push notifications, members can have their notifications delivered to a phone or a desktop
browser as well. They are switched on by two keys in the `.env` of step 2, by whoever runs the
server: the admin panel has no setting for them, and members make their own choices once they are on
(below). Without the keys, members are offered no push settings, and nothing is sent.

`php artisan openpne:setup` makes the keys when it writes a new `.env`; then there is nothing to do
here. A site set up by hand, or before setup did so, has them only if someone put them there. If no
line of `.env` starts with `OPENPNE_VAPID_PUBLIC_KEY=`, generate the site's keys:

```bash
php artisan webpush:vapid --show
```

Where it answers `Unable to create the key`, PHP cannot read the host's `openssl.cnf`. The keys do
not need it: run `OPENSSL_CONF=/dev/null php artisan webpush:vapid --show` instead.

Copy the two values it prints into `.env`, under these names:

```ini
OPENPNE_VAPID_PUBLIC_KEY=...
OPENPNE_VAPID_PRIVATE_KEY=...
```

The command without `--show` does not set these names. With both lines set, do what
[After the install](#after-the-install) says to do after editing `.env`.

The keys are the site's identity to the push services that browsers use. They are kept in `.env`,
which the backups of [After the install](#after-the-install) include; do not generate them again. A
device subscribed under the old keys receives nothing sent with new ones until its member next
opens the site on it, which subscribes it again. `OPENPNE_VAPID_SUBJECT`, the contact a push service is
given for the site, is `APP_URL` unless you set it; a `mailto:` address does as well.

A push is sent for each notification that reaches a member's notifications page, and goes out with
it through the queue of step 6, whichever of its three ways the site uses. With no worker, it is
sent in the process of the request that caused it, after the response, and counts toward that
request's `max_execution_time` ([runtime.md](internals/runtime.md#queue)). The server sends it
straight to the push service of the member's browser, over HTTPS on port 443: the proxy variables of
the environment (`HTTPS_PROXY` and the like) are not used, so the server has to reach the push
services without one. Where it cannot, nothing arrives, and each push is waited for until it times
out: empty both lines to switch push notifications off.

Members then turn push notifications on themselves, one device at a time: from the notifications
page, or with "Subscribe this device" under "Push notifications" in their notification settings.
"Send push notifications to my devices", in the same section, pauses pushes to all of a member's
devices, and which kinds of notification are pushed follows the member's "In-app notifications"
settings. On an iPhone or an iPad, the site has to be added to the Home Screen first and opened from
there. These screens are Modern's: on a site set to Classic only
(*Settings → Basic SNS settings*, or `php artisan openpne:surface-mode`) the notification settings no
longer offer subscribing or removing a device, and devices already subscribed keep receiving pushes. Where members choose their look,
one who uses Classic subscribes from Modern, and the device receives pushes whichever look they use
afterwards.

## 9. The first administrator

A member registers through a link, and an administrator is a member holding the role. A new site
takes members by invitation, so the first one comes from the command line, which prints the link
instead of mailing it:

```bash
php artisan openpne:admin:invite you@example.com
```

Open the link and choose a name and a password: you are the site's first member and its
administrator, and the registration lands on the admin panel at `https://sns.example.com/admin`. On a site that sends no
mail, the password reset code comes first, shown only this once: write it down, then open the admin panel.
Its dashboard lists what is still to be done, such as the site's name, the administrator's address
and mail, until each is; `php artisan openpne:check` says the same on the command line and checks
the server as well.
From then on members invite others from the site, administrators invite from the admin panel, and
who may register is a setting there. All of those send mail, except on
[a site that sends none](#a-site-that-sends-no-mail), where people are invited by a link. Another administrator is a member given
the role, in the admin panel's member list or with `php artisan openpne:admin:grant <email or login ID>`.

## After the install

Go through [Keep the site safe](#keep-the-site-safe) before the first members come. If an AI helped on the server,
we recommend [taking its access away](ai-help-steps.md#installing) first: from then on it could read what members write.

- **When something does not work**, see [When something goes wrong](#when-something-goes-wrong).

- **A member who can use neither their password nor their mailbox** cannot reset the password by mail.
  Once you are sure who is asking, `php artisan openpne:member:change-email <id or current address> <new address>`
  gives them an address they read, and they set a new password from the login page. If they lost their
  second factor as well, an administrator removes it in the admin panel's member list. The admin panel
  cannot change an address, so that an administrator cannot take over a member's account.
- **A member no mail reaches**, on a site that sends none or registered without an address, and who lost their password reset code
  as well and has nobody who helps: once you are sure who is asking, `php artisan openpne:member:password-page <ID, login ID or address>` prints a page where
  they set a new password. Whoever opens it can take the account, so give it to nobody else.
- **When inserted HTML or CSS breaks every page**, the login screen included, `php artisan openpne:clear-html` lists the
  texts that administrators insert and the login screen message, and `php artisan openpne:clear-html <name>` empties one. It prints what the text held, to be
  corrected and saved again.
- **Back up** the database, `.env` (it holds `APP_KEY`), `storage/oauth-private.key` and
  `storage/oauth-public.key`, which step 3 made. The stored files are in the database. For SQLite,
  `php artisan openpne:backup-sqlite /path/to/copy.sqlite` in the app root writes a consistent copy
  while the site runs, in place of an earlier copy at that path once it is whole, and leaves
  `copy.sqlite.lock` beside it for the next run; without
  `DB_JOURNAL_MODE=WAL` from step 2, the site waits for it as soon as anything writes, and fails
  where that wait passes a minute. Copying the file alone can lose the latest rows.
  For MySQL, with the password of step 2 (`mariadb-dump` for MariaDB):

  ```bash
  (umask 077 && mysqldump --single-transaction --no-tablespaces -h 127.0.0.1 -u openpne -p openpne > /path/to/copy.sql)
  ```

  A copy holds everything the database does: keep it where only the site user reads it.
- **Update** by [updating.md](updating.md).
- **After editing `.env`**, restart the queue worker if you run one
  (`sudo systemctl restart openpne-worker`): it read the settings when it started. Where you have run
  `php artisan optimize`, run it again; the file it writes under `bootstrap/cache` holds the
  settings, secrets included, which is why step 2 closes that directory to other users. An update
  from an archive brings a new one, and [updating.md](updating.md) closes it again.
- `storage/` and `.env` can live outside the release's directory as well
  ([runtime.md](internals/runtime.md)); an update then carries neither.

## When something goes wrong

Start with `php artisan openpne:check`, as the site user. It tries the disk, the database, the mail server and the pages, and says what to
do about each thing it finds. The error behind a page that fails is in `storage/logs/laravel-<date>.log`; where nothing is written there, in the
log of the web server or of PHP-FPM. To ask an AI, or anyone else, give them the output of `php artisan openpne:report`, which leaves out what
members wrote; a log does not. `.env` holds keys and passwords, so do not print the whole of it where others read along.

- **Every page fails after `.env` was edited**: a value with a space in it needs quotes (`APP_NAME="Our site"`), and the site user has to be
  able to read the file. Do not make a new `APP_KEY`: the second factors of members cannot be read with another one.
- **Every page answers 400**: the address in the browser is not the one in `APP_URL`. When the site moves to another address, change `APP_URL`,
  run `php artisan optimize` again if the site uses it, and restart the queue worker. Passkeys belong to the old address, so members
  sign in with a password and add a new one.
- **Modern pages stay blank at an address with a port**, such as `http://sns.example.com:8080`: the page asks for its scripts at
  the address without the port. With nginx, set `HTTP_HOST` as the server block of [step 4](#either-nginx-with-php-fpm) shows.
- **Only the front page opens, and the others answer 404**: the web server does not hand addresses to `index.php`. With Apache, that takes
  `public/.htaccess` and `AllowOverride All`; with nginx, the `try_files` line of [step 4](#4-serve-it).
- **502**: PHP-FPM does not run, or listens on another socket than the web server asks (`systemctl status php8.5-fpm`).
- **Nobody can sign in, and the login page comes back**: `SESSION_DOMAIN` in `.env` is another site's. Leave it out.
- **The site can be read but takes nothing, or fails since work on the server**: files belong to another user, or the disk is full.
  [One user runs everything](#the-site-user-and-its-directory) says how to give them back; `df -h` and `df -i` show the disk.
- **Large pictures are refused**: one of the limits of [step 4](#4-serve-it), of which the web server's is separate from PHP's, or
  `max_allowed_packet` of MySQL or MariaDB, which has to be larger than the largest file.
- **Pictures show as broken**: `php artisan openpne:image-cache rebuild` draws the smaller copies again.
- **Mail does not arrive**: the check signs in to the mail server and says what it answers. What failed on the way is listed by
  `php artisan queue:failed`. Once the cause is gone, `php artisan queue:flush --hours=168` drops what is older than a
  week, and then `php artisan queue:retry all` sends the rest again. A link for a new password in it may have ended by then, and the member asks
  for another. After a change to the `MAIL_` lines, restart the queue worker.
- **Nothing is sent at all, notifications included**: the queue worker does not run (`systemctl status openpne-worker`, and
  `journalctl -u openpne-worker` for the reason).
- **The database refuses the site**: a password that was changed on the server is changed in `.env` too, and in the file a backup reads it from.
- **SQLite says that the database is locked, or malformed**: `fuser -v <the database file>` names the program that keeps it locked. For a damaged file,
  keep a copy of it as it is, then [put back a backup](#restoring-a-backup).

## Restoring a backup

For a server or a site that is gone, and for seeing that a backup works before you need it. Going back
from a failed update is shorter: [updating.md](updating.md#if-a-step-fails).

It takes the copy of the database and the site's own `.env`; without the `APP_KEY` in it, what the site
encrypted cannot be read again. The release is the one the site ran, or a later one, not an earlier one.

1. Follow this guide to the end of [step 1](#1-put-the-release-in-place).
2. Put the files where the site user can read them; it cannot look into your own home directory. Then, in
   place of step 2, put the settings back. The third line is for a site that had these keys:

   ```bash
   cp /path/to/.env .env
   chmod 600 .env
   cp /path/to/oauth-private.key /path/to/oauth-public.key storage/ && chmod 600 storage/oauth-*.key
   chmod o-rwx storage bootstrap/cache
   ```

   Change what is different on this server, such as the `DB_` lines, and `APP_URL` if the site gets another
   address. While the old site still runs, take out lines ending in `_SIGNS_OUT_STOPPED`
   ([why](#log-out-who-is-stopped-there)). Then install the database's packages and put the copy in place. For SQLite, at the path
   `DB_DATABASE` names, with no worker running; the first line removes what belongs to a database that was
   there before, which would damage this one:

   ```bash
   rm -f /srv/openpne/database.sqlite-wal /srv/openpne/database.sqlite-shm
   cp /path/to/copy.sqlite /srv/openpne/database.sqlite
   chmod 600 /srv/openpne/database.sqlite
   ```

   For MySQL (`mariadb` for MariaDB), into an empty database and for a user made as
   [step 2](#or-mysql-or-mariadb) says:

   ```bash
   mysql -h 127.0.0.1 -u openpne -p openpne < /path/to/copy.sql
   ```

   A copy goes back into the kind of database it came from; to change it as well, see
   [changing-database-engine.md](changing-database-engine.md) afterwards.
3. In place of step 3, which would make a new key and a new site:

   ```bash
   php artisan migrate --force
   ```

   It changes nothing when the release is the one the site ran. Where it says `Creating migration table`, the
   site does not read the copy but an empty database: look at the `DB_` lines.
4. Go on from [step 4](#4-serve-it), leaving out the keys of step 8 and the administrator of step 9: the
   site has its own. The smaller copies of the pictures are made again as people open them.

**To try a backup while the site runs**, do this on another machine, and set these in its `.env` before step 3.
The copy holds mails that were waiting and the members' addresses and devices, and would send to them:

```ini
MAIL_MAILER=log
OPENPNE_VAPID_PUBLIC_KEY=
OPENPNE_VAPID_PRIVATE_KEY=
```

A site that uses [Redis](#redis-optional) also takes `CACHE_STORE=database` and `QUEUE_CONNECTION=database` here:
on the same Redis, the trial would take the running site's mails and lose them.

## Let AI apps sign in

This is about members' own AI. Nothing needs switching on: a member can connect the AI they use to the site, from "Connect your AI" in their settings. The AI signs in with
their consent, which takes a pair of keys in `storage/`. `openpne:install` and `openpne:setup` make them. A site
installed before they did, or one where they could not be made, has them made by hand, and `openpne:check` says so while
they are missing. Run it as the account the site runs as, since only their owner can read them:

```bash
php artisan passport:keys
php artisan optimize        # only where the site uses it
```

Until then members are not offered the setting. Members of a site without the keys can still give an AI account an access
token. What an AI reads is sent to the service it runs on, other members' posts included, as the page of the consent says. AI accounts, which take part
under a name of their own, are off on a new site (*Settings → AI account settings*). To offer no AI connection at all, switch off "MCP server" in the admin panel (*Settings → Feature settings*). An AI that
runs on a service of its maker's reaches only a site that is open to the internet.

To have an AI help with the site itself without it reading what members write, see
[ai-help-without-members-data.md](ai-help-without-members-data.md).

## When many people use the site at once

What runs out first is the CPU, then the PHP processes. Measured on 2 CPU cores with 5 PHP processes, 2,000 members and
MySQL, where each person opened a page about every 12 seconds and had talk or the timeline open: half the pages came
within 0.2 s for 40 people at once, 0.4 s for 60 and 0.7 s for 80. MariaDB and SQLite did about the same.

- **Run `php artisan optimize`**, as the site user. It keeps the settings and the routes in one file each, and took a
  quarter off the CPU time of the small requests an open page makes by itself and a sixth off a page. 100 people then
  had half their pages within 0.3 s. Run it again after each edit of `.env`, each update and each change to the source.
  The site notices most such changes and removes the files, so that it goes on correctly but slower until then
  ([what it notices](internals/runtime.md#cached-settings-and-routes)).
- **PHP processes**: about two to three for each CPU core. More do not answer sooner, and each takes memory
  ([step 4](#4-serve-it)).
- **Database connections**: at least one for each PHP process and the worker. With fewer (`max_user_connections` on a
  rented database), requests wait for one another up to 3 seconds, and then fail.
- **A worker** ([The queue](#the-queue)), where the server can run one: the pictures, mails and notifications of a post are
  then made beside the PHP processes that answer pages. Without one, one PHP process at a time sends mail and one fetches
  link previews, so that a mail server that does not answer cannot stop the site.

## Keep the site safe

What a site that serves people should have, in one place, on a server of its own and on a shared host.
`php artisan openpne:check` looks at the lines marked *(checked)*: run it after the install, after an
update and after a change to the server.

**On the server**

- **`APP_ENV=production` and `APP_DEBUG=false`** *(checked)*. Debug pages show settings and source to
  whoever causes an error.
- **Only `public/` is served** *(checked)*. On a shared host, `--parent-url` checks the folder around the
  site as well ([After setup](installing-on-a-shared-host.md#4-after-setup)).
- **HTTPS, with `http://` sent on to it** ([step 5](#5-https-and-a-proxy-in-front)), and a certificate
  that renews itself.
- **`TRUSTED_PROXIES` names the proxies in front, and nothing else.** Left out *(checked)*, the limits on
  sign-in attempts count all members as one; too wide *(not checked)*, a visitor can give any address as their own.
- **The settings, the database and `storage/` are the site user's alone.** `.env` is `600` *(checked)*,
  and [step 2](#2-write-the-settings) closes the others. `.env` and the database hold the site's keys and
  the members' data: do not send them to anyone, put them in a public repository or paste them into a
  report.
- **The database takes no connection from the internet.** On a server of its own, only the web (80 and
  443) and SSH need to be reachable from outside.
- **The system, PHP and the web server get their security updates**, on a server you administer. On Ubuntu
  the package `unattended-upgrades` installs them by itself. On a shared host this is the host's part, and
  choosing a PHP that is still maintained is yours.

**In the site**

- **Require two-factor authentication of administrators**: `OPENPNE_ADMIN_REQUIRE_TWO_FACTOR=true` in
  `.env` opens the admin panel only to administrators who have set up an authenticator app or a
  passkey. One who has not is led to the setting when they open the panel;
  `php artisan openpne:admin:list` shows who that is. An administrator who lost their device uses a
  recovery code, or has another administrator remove their second factor in the member list. When
  neither is possible, `php artisan openpne:member:disable-mfa <ID, login ID or address>` removes it on the server, and
  they sign in with the password and set up a new one.
- **Keep the administrators few.** Every administrator can do everything in the panel.
  `php artisan openpne:admin:revoke <address>` takes the role from one who no longer needs it.
- **Choose who may register**, in *Settings → Registration settings*. A new site takes members by
  invitation; under *Anyone can register*, whoever finds the site can read what is shown to all members.
- **Leave `OPENPNE_OPERATOR_RAW_HTML` off** unless the site needs it: it lets an administrator, or
  whoever gets into an administrator's account, run script on every member's page.

**From then on**

- **Update when a release comes out.** A fix for a vulnerability is published as a new release, and
  earlier ones are not patched ([SECURITY.md](../SECURITY.md)). To hear of one, watch the repository on
  GitHub (*Watch → Custom → Releases*), or follow <https://github.com/openpne/openpne/releases.atom> in a
  feed reader.
- **Keep backups somewhere else too**, and see once that one can be
  [restored](#restoring-a-backup). A copy on the server goes with the server. It holds what the database
  does, so keep it as closely ([After the install](#after-the-install)).
- **Know where to look.** `storage/logs/security-<date>.log` holds sign-ins, failed ones included, and
  changes to accounts, for 90 days (`LOG_SECURITY_DAYS`). *Site administration → Operation history* in the admin panel
  holds what administrators did.
- **When an administrator's account may be in someone else's hands**, take the role from it with
  `php artisan openpne:admin:revoke <address>` first. That works whoever holds the password, but not on
  the last administrator: give the role to another member before (`openpne:admin:grant`). See with
  `openpne:admin:list` that nobody else was made one. Then put the account right: its address
  (`openpne:member:change-email`; on a site that sends no mail, `openpne:member:password-page` for the new password), any second factor its owner did not set up
  (`openpne:member:disable-mfa` removes them all and signs the account out), and a new password. Look
  through the operation history before giving the role back.
- **When an administrator leaves, or cannot be reached any more**, give yourself the role (`openpne:admin:grant`, or
  `openpne:admin:invite` if you are not a member), then run `php artisan openpne:member:cut-off <ID or address>` for them. It ends
  every way they have into the site, keeps their posts, and lists what only you can judge.
- **When `.env`, a backup or the server may be in someone else's hands**, or whoever left had access to them, run
  `php artisan openpne:replace-keys` as the user the site runs as. It makes the keys anew, signs everyone out, and lists what to change elsewhere and what
  to ask of the members. Do not use `key:generate` for this: members with two-factor authentication could no longer sign in.

## Moving from an address under a path

A site that was served under a path, such as an OpenPNE 3 site at `https://example.com/sns/`, moves
to a host name of its own (`https://sns.example.com` here). Links to the old address, in bookmarks,
search results and the posts themselves (the upgrade leaves them as written), keep working where
whatever answers for `example.com` redirects them, keeping the rest of the path and the query.

On nginx, in the `server` block of `example.com`:

```nginx
rewrite ^/sns(/.*)?$ https://sns.example.com$1 permanent;
```

On Apache, and on a shared host, in an `.htaccess` in the folder that served the old site (`sns` in
the document root of `example.com`), once the old site's files are out of it:

```apache
RewriteEngine On
RewriteRule ^(.*)$ https://sns.example.com/$1 [R=301,L]
```

Both answer `301 Moved Permanently`, which browsers keep: `curl -sI https://example.com/sns/` shows
the `Location` it sends.

## On a shared host

A host where you cannot make users, install packages or configure the web server, and where you
sign in over SSH, has a guide of its own: [installing-on-a-shared-host.md](installing-on-a-shared-host.md).
It says what such a host needs, installs through `php artisan openpne:setup`, which asks for the
settings instead of having `.env` edited, and updates in the directories that command sets up.
