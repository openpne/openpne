# Worker mode

Under PHP-FPM a request starts the application and throws it away. In worker mode one process starts it once and answers
many requests with it. The container image (`docker/image`) serves the site this way, with FrankenPHP; every other
installation uses `public/index.php` and nothing of this.

A member's page takes about half the time. In exchange, whatever a request leaves in the process is there for the next
person's.

## What keeps people apart

[`docker/image/worker.php`](../../docker/image/worker.php) starts the application and hands each request to
[Laravel Octane](https://laravel.com/docs/octane), which clones the application for it. Before the request Octane takes the
signed-in member, the session, the locale, queued cookies and the settings of the last one out of what the clones share. Octane is
not discovered as a package: only the worker registers it, and refuses to start if its listeners are not there.

What the code of OpenPNE has to keep to, as it does for a queue worker:

- **What belongs to a request or a member goes into a `scoped` service**, made anew for each request. A `singleton` is
  too where no one asks for it while the application starts, but do not rest on it.
- **A static property holds only what is the same for everybody.** `StaticPropertiesTest` knows each of them: a new one is
  added there, with what it holds.
- **No listener is added while a request is answered.** The dispatcher stays, and would ask it at every later request.
  [`ToldOfCreated`](../../app/Support/ToldOfCreated.php) adds one for the process where a service needs it.
- **No `exit`.** It ends the process, and the next request waits for a new one.
- **What the process reads at its start stays as it was**: the files in `config/`, the themes on the disk. Start the
  container again after a change. Of `.env` alone a change is seen, and the application starts anew before the next request:
  keys that were replaced are not to hold any longer. What an administrator sets in the panel is in the database and shows at once.

A worker ends after 1,000 requests and a new one starts, so what a library gathers over time does not grow. With
`OPENPNE_WORKER_MODE=false` the image answers through `public/index.php`, which tells whether a fault comes from worker mode.

## What is different in the image's PHP

It is thread-safe, and all workers are threads of one process:

- A crash of PHP itself, which no error handler sees, ends the requests of everybody under way, and the server is back about a second
  later. Running out of memory is an ordinary error and ends one request.
- `umask()`, the working directory and the process's own environment belong to all threads. Nothing that answers a request
  changes them.
- `link()` and `fopen()` resolve a link in the path by themselves ([`PrivateFile`](../../app/Setup/PrivateFile.php)).

## Trying a change

The browser tests run against an image ([developing.md](../developing.md#browser-tests)):

```bash
docker build -f docker/image/Dockerfile -t openpne .
OPENPNE_E2E_IMAGE=openpne npm run e2e
```
