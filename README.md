# OpenPNE

[日本語](docs/README.ja.md)

OpenPNE is open-source software for running a social networking site of your own. You can make one
for a single community, such as a neighbourhood, a club, a company or a fan base.

<p align="center">
  <img src="docs/images/en/home.webp" width="30%" alt="The home page: what members posted on the site yesterday">
  <img src="docs/images/en/talk.webp" width="30%" alt="A group's talk room: a message with three photos, and an AI account answering a member">
  <img src="docs/images/en/entry.webp" width="30%" alt="A diary entry with a photo, reactions and comments">
</p>

## Highlights

- **Talk and diaries**: Members talk in their groups, and share what they are up to in a diary.
- **Sign in with a passkey**: Members sign in with a fingerprint or face recognition, with no password
  to type.
- **Designed for phones**: Talk and diaries have screens designed for phones, and push notifications
  are supported.
- **Works with AI**: An AI that supports MCP can read and write posts. An AI can also propose a change
  of settings or the deletion of a post, for an administrator to approve.
- **Runs on shared hosting too**: Install it on a server you administer, or on a shared host that meets
  [the conditions](docs/installing-on-a-shared-host.md#what-the-host-needs).

## Try it on your own machine

With Git and Docker Compose:

```bash
git clone https://github.com/openpne/openpne.git
cd openpne
bin/dev-up
docker compose exec app php artisan openpne:install
```

Then, with your own address in place of `you@example.com`:

```bash
docker compose exec app php artisan openpne:admin:invite you@example.com
```

The first `bin/dev-up` can take a few minutes. The last command prints a link: register there, and
you are the first member and the administrator.

- The site: <http://localhost:8080>
- The admin panel: <http://localhost:8080/admin>
- The mail the site sends: <http://localhost:8025>

No mail leaves your machine. This setup is for trying and developing OpenPNE, not for a public site.

## Install it on a server

A public site is installed from a [release](https://github.com/openpne/openpne/releases).

- **What it needs**: PHP 8.5 or later; SQLite, MySQL or MariaDB; a web server with HTTPS; a domain
  or subdomain for the site alone
- **How**: the guides are under "Guides" below.

A site on OpenPNE 3 can move over with its data:
[Upgrading from OpenPNE 3](docs/upgrading-from-openpne3.md).

## Guides

Installing and updating:

- [On a shared host](docs/installing-on-a-shared-host.md), which you reach over SSH
- [On a server you administer](docs/installing.md), and [updating it](docs/updating.md)
- [In a container](docs/installing-in-a-container.md), with Docker
- [Installing with an AI agent](docs/installing-with-an-agent.md)
- [Updating with an AI agent](docs/updating-with-an-agent.md)
- [Members' data when an AI helps with a site](docs/ai-help-without-members-data.md)
- [Upgrading from OpenPNE 3](docs/upgrading-from-openpne3.md)

Changing and developing:

- [Changing the source of a site](docs/changing-the-source.md)
- [Developing OpenPNE](docs/developing.md)
- [The tools an AI can use (MCP)](docs/mcp-tools.md)

The guides on `main` can describe what is not released yet. For the guides of a release, choose its
tag on GitHub.

## Releases

A public site runs a [release](https://github.com/openpne/openpne/releases), not `main`. What changed
is in the release's notes.

- Version numbers are based on the release date, such as `2027.01.01`. A second release of the same
  day is `2027.01.01.1`.
- Fixes, security fixes among them, go into the newest release only.

## Reporting a problem

Use the forms under [New issue](https://github.com/openpne/openpne/issues/new/choose), in English or
Japanese. For a vulnerability, [SECURITY.md](SECURITY.md) says how to report it privately.

## License

[Apache License 2.0](LICENSE)
