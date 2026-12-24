# Attachments

A post's slot rows — `diary_images`, `group_topic_images`, `group_message_images`,
`direct_message_files` and the rest — hold every file a member attached, picture or not. Pictures
and other files share the same slots, the same per-post count (`PostImages::MAX_IMAGES`) and the
same owner (the post), so [`FilePolicy`](../../app/Policies/FilePolicy.php) needs no arm of its own
for a file: whoever may read the post may download what hangs on it.

## Pictures and files

Which kind a slot row is comes from the stored type alone: [`ImageSpec::rasterMimes()`](../../app/Files/ImageSpec.php)
is a picture, anything else a file. A reader that means "photo" asks
[`PostAttachments`](../../app/Files/PostAttachments.php): `pictures()` (and its complement
`nonPictures()`) to count or test in SQL, `pictureFileIds()` for a slot query built outside the
relation, `partition()` to split loaded rows for display. `FileResponse::isRaster()` answers for one
row, for the Classic partials that walk a slot list. `images()` itself stays the whole set, read by
the editors, the delete actions and the "has files" checks; the timeline's single `image` field is
the same slot under another wire (`PostImageRules::singleUpload()`).

## Validation

There is no extension or type allow list for a file: the browser never interprets the stored bytes
(below), an allow list blocks the spreadsheets and archives people share, and a deny list is undone
by renaming. The picture cap stays smaller than the file cap
([`AttachmentLimit`](../../app/Files/AttachmentLimit.php), `OPENPNE_FILE_MAX_UPLOAD_KB`) because it
bounds a decode, not only storage.

## Delivery

A file goes out through [`FileResponse::attachment`](../../app/Files/FileResponse.php) as a download
of the stored bytes, whatever the name or sniffed type says ([security](security.md), "Inline
delivery is re-encoded").

## In the app on an iPhone

Added to the Home Screen, the site has no window of its own to show a file in: iOS draws one that is
followed over the whole app, with no way back but closing it (WebKit bug 290847). There
[`file-hand-over.ts`](../../resources/js/lib/file-hand-over.ts) takes every press on a link to a file on
Modern, a body's own links included, fetches the file and opens the share sheet, which saves it or opens it in another
app. iOS lets a page open that sheet only shortly after a press, so when the file takes longer the dialog
that names it waits with a button. A link counts by its first segment (`BYTES_SEGMENTS`); one elsewhere that
answers with a file is given `FILE_LINK`. Every other browser follows the link itself. Classic and the admin
panel do not have it.

## Limits

`OPENPNE_FILE_MAX_UPLOAD_KB` is read like the picture cap ([images](images.md), "Upload size"):
PHP's `upload_max_filesize` must be at least the cap and `post_max_size` must hold three of them
with the form, the shipped `docker/` stack is sized for the default (10M / 32M), and shared hosting
with a smaller `upload_max_filesize` refuses the file before validation can name the reason. The
DB-blob backend buffers one file in memory on read and on write, so the cap also bounds that
([file-storage](file-storage.md), "Memory shape").

## Upload box

A member can also upload a file on its own and paste its address into a post
([`UploadFileBox`](../../app/Features/UploadFile/UploadFileBox.php)). The member owns it, so the
member arm of `FilePolicy` decides who reads it: any signed-in member the owner has not blocked. The
audience of a post it is pasted into does not reach it.

An upload is marked by its `member_uploads` row. A file OpenPNE 3's upload plugin wrote is recognized
by its `/m{id}/` name when the box is read, so a site upgraded before the box existed needs no
backfill. An OpenPNE 3 profile photo that did not become the avatar is recognized the same way, by its
`m_{id}_` name, so its owner can see and delete it. An upload is reached by its unguessable name (`/f/{name}`), never by id: `/f/show/{id}` refuses it, so
a walk over ids cannot reach one.
