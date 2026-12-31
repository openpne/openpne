# File storage

The bytes of an uploaded file live behind [`FileStorage`](../../app/Files/FileStorage.php), OpenPNE's
own seam rather than a Laravel filesystem disk. The seam takes the `File` entity, not a path: the
backend keys bytes by `file_id` in the frozen `file_bin` table, which a path-string abstraction
cannot address without re-deriving the id from `files` on every call, while the entity already
carries both the id and the `name` token.

Delivery is not in the seam: every fetch goes through an app route whatever the backend is
(`File::url()`, `File::publicUrl()`, the `/cache/img` variants), so it stays policy-gated and no
caller holds a disk URL (a generated variant may be answered ahead of the framework, on a signature
issued under the policy: [images.md](images.md), "The fast path") — and a raster is answered from
its canonical ([security](security.md), "Inline delivery is re-encoded"), the stored bytes being
read only to produce it.

## The backend

[`DbBlobFileStorage`](../../app/Files/DbBlobFileStorage.php) keeps the bytes in the database, which
is the OpenPNE 3 heritage layout and what makes a whole site, images included, one DB dump. Another
backend, object storage for one, is a `FileStorage` implementation bound in its place by a service
provider; `openpne:copy-database` reads and writes `file_bin` directly, so such a site
moves those bytes itself.

## Memory shape

`readStream()` takes a BLOB out of its row in parts of 1 MB, or an eighth of it when that is more, into
`php://temp`, which keeps 2 MB in memory and the rest in a temporary file. The driver holds a part up to three
times over, so a 10 MB file costs about 5 MB of `memory_limit` instead of 30 on MySQL. The database reads the whole
BLOB for each part, hence the bound on their number. A write buffers the whole BLOB in PHP memory. A
single file is bounded by the upload validation layer (`UploadLimit` for a picture, `AttachmentLimit`
for any other file) and ultimately by `memory_limit` / `max_allowed_packet`; an oversized write
surfaces as a DB error rather than silently truncating. Readers that work to a budget bound the read
themselves ([mcp.md](mcp.md)). An inline raster answer buffers its whole canonical in memory too,
bounded by `ImageSourceLimit` ([images.md](images.md)).

## Writing an upload

[`FileUploader`](../../app/Files/FileUploader.php) produces a raster upload's canonical — the
full-size re-encode every variant is drawn from ([images.md](images.md)) — before anything is saved,
so a picture the processor refuses costs nothing to undo. A cache disk that refuses the canonical
does not fail the upload: the first view regenerates it, so a full or read-only cache disk degrades
delivery — every inline view decodes again until the disk takes writes — but never posting.

A write outside the database cannot join the upload's transaction, so `FileUploader` deletes it and
purges the cache when a step fails after the row was saved. It keeps the bytes while the row is still
there, as when the connection drops after the server committed and before it answered, and while the
database cannot say. The residual race is accepted: if the
commit fails after a successful write outside the database and that
delete does not run, the bytes are unreachable with no metadata row pointing at them and only waste
space. A write that spans several files inside a wider transaction needs
[`PostImages`](../../app/Files/PostImages.php), whose `compensating()` owns that transaction and
cleans up every file it stored when it rolls back, alone or with one around it ([group-talk.md](group-talk.md)).

## Deleting a file

A File must be deleted through the model: [`FileObserver`](../../app/Observers/FileObserver.php) is
what removes the stored bytes and purges the image cache, and a query-builder delete leaves both
behind.

A save that replaces or removes a picture deletes the File after its commit, as bytes outside the database
do not come back with a rollback. It calls `File::disown()` in its transaction, before it deletes the row
that names the file, so that the sweep below finds what a process stopped in between has left.

A request that passed the gate before the delete can still be drawing a variant, and would publish it
after that purge. Two steps close this in either order: the observer purges again once the delete has
committed, and [`ImageCache`](../../app/Files/ImageCache.php) re-reads the row after publishing a
variant and purges when it is gone. A purge never stops a delete.

What can remain on the cache disk after a delete:

- every derived file, when the disk itself refuses the purge (reported);
- a variant drawn inside a transaction whose snapshot predates the delete;
- a canonical or an app icon published after the delete — only a variant is re-read.

## Ownerless files

A file is readable by nobody (`FilePolicy` fails closed on it) when it is not marked `public` and
either no owner is recorded or the owner's row is gone.
`php artisan openpne:prune-ownerless-files` deletes both kinds; `--dry-run` counts them by the kind
of owner.

- No `related_entity_type`: rows from an upgrade, an upload-plugin file whose owner the upgrade does
  not carry and the remains of a deleted diary, activity or banner
  ([upgrade.md](upgrade.md#openpne-3-upload-files)). `FileUploader::store`'s callers pass an owner or
  `public`.
- No `related_entity_type`, as well: a picture a save took away, when the process stopped before it was
  deleted.
- The owner's row is gone. Deleting a member deletes every file the member owns once the delete
  commits, but a file outlives its member when that purge failed (reported), when the process
  stopped before it ran, or when the member left before this version. A post made while its author
  withdraws, and an upload-plugin file of a deleted group, leave files the same way.

The sweep keeps, whatever the owner columns say:

- a file marked `public` (an operator asset: branding, custom-HTML images) and one named `admin_*`,
  which the upgrade marks public;
- a file some row still points at (`PruneOwnerlessFilesCommand::REFERENCES`; a test holds the list to
  the schema's foreign keys, less the two tables that only describe a file: `file_bin` and
  `member_uploads`);
- a file whose owner type is not in the morph map, a link card's picture included:
  `openpne:prune-link-cards` sweeps those.

It refuses to run on a site whose upgrade from OpenPNE 3 is not recorded as finished
([upgrade.md](upgrade.md#the-state-table)), because the upgrade wrote `files` before the tables of their owners. It is not scheduled: it is a decision an operator takes, typically once after
a cutover.
