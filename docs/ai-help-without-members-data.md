# Members' data when an AI helps with a site

[日本語](ai-help-without-members-data.ja.md)

An AI can help install, set up, update and change an OpenPNE site. Whether it may see what members write, and who they are,
is for each site to decide. This helps with the decision:

- What a cloud AI reads goes to its provider. How long it is kept, and whether it is used for training, depends on the
  provider and the contract. What a model on your own machine reads does not go to one.
- An AI that can run commands on the server can read the database too. Asking it not to look does not stop it.
  It can also change and delete files and settings.
- Letting it work on the server is less work for you. Without showing it members' data, you run the commands yourself.

Once a site has members, we recommend the way that does not show their data.

## A text to give the AI

To go on without showing members' data, you can give the AI this:

```text
Help me with my OpenPNE site without seeing its members' data.
First read https://github.com/openpne/openpne/blob/main/docs/ai-help-steps.md
and work in the ways it describes. Give me the commands one at a time,
say what each does and whether its output can hold members' data,
and wait for my answer.
```

## How each kind of work goes

- **Installing**: a site nobody has joined holds no members' data. If an AI worked on the server, we recommend taking its
  access away and making the site's keys again before you invite members.
- **An error, or a server setting**: `php artisan openpne:report` prints a report for the AI that leaves out posts and
  members' data. We recommend that you look through it before you hand it over.
- **The settings of the admin panel**: a connection can be limited to the settings. The AI proposes changes, and you approve
  each one in the admin panel.
- **Updating, or changing the source**: the source holds no members' data. The AI can work on a copy of it, and you put the
  result on the server.

## What holds members' data or the site's keys

- The database and its backups
- `.env` (keys and passwords)
- `storage/` (posted pictures, keys, logs)
- A login to the server, the database or the admin panel
- A picture of a screen that shows members or posts

The steps in full are in [ai-help-steps.md](ai-help-steps.md).
