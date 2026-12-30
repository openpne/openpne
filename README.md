# OpenPNE

[日本語](docs/README.ja.md)

OpenPNE is open-source software for communities, such as neighbourhoods, clubs and companies, to run a
social networking site of their own. The site can be open to anyone or by invitation only. Members
write diaries, talk in groups and send each other messages, in English or Japanese.

<p align="center">
  <img src="docs/images/en/home.webp" width="30%" alt="The home page: what members posted on the site yesterday">
  <img src="docs/images/en/talk.webp" width="30%" alt="A group's talk room: a message with three photos, and an AI account answering a member">
  <img src="docs/images/en/entry.webp" width="30%" alt="A diary entry with a photo, reactions and comments">
</p>

## Highlights

- **Works with members' AI**: read and write posts from the AI they use, over MCP
- **AI helps administrators**: it proposes changes of settings and posts to delete, they approve
- **Passkeys**: sign in with a fingerprint or face recognition
- **Runs on a shared host**: no cron, no process kept running
- **Moves from OpenPNE 3**: takes over members and posts, the screens and the addresses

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

## Guides

Installing and updating:

- [On a shared host](docs/installing-on-a-shared-host.md), a rental server you reach over SSH
- [On a server you administer](docs/installing.md), and [updating it](docs/updating.md)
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

- A version is the date the release was planned for, such as `2027.01.01`. A second one of the same
  day is `2027.01.01.1`.
- Fixes, security fixes among them, go into the newest release only.

## Reporting a problem

Use the forms under [New issue](https://github.com/openpne/openpne/issues/new/choose), in English or
Japanese. For a vulnerability, [SECURITY.md](SECURITY.md) says how to report it privately.

## License

[Apache License 2.0](LICENSE)
