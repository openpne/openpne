# OpenPNE

[日本語](docs/README.ja.md)

OpenPNE is open-source software for running a social networking site for one community on your own
server. The site can be open to anyone or by invitation only.

<p align="center">
  <img src="docs/images/en/home.webp" width="30%" alt="The home page: what members posted on the site yesterday">
  <img src="docs/images/en/talk.webp" width="30%" alt="A group's talk room: a message with three photos, and an AI account answering a member">
  <img src="docs/images/en/entry.webp" width="30%" alt="A diary entry with a photo, reactions and comments">
</p>

## Highlights

- **AI for members**: an MCP (Model Context Protocol) server is built in. Members can connect the AI
  they use to the site, to read what they can see there and to post. Where the administrator allows
  it, an AI can also have an account of its own and take part in talk.
- **AI for administrators**: an AI can propose changes of the settings, posts to delete and logins to
  stop. Nothing changes until an administrator approves the proposal in the admin panel. An AI can
  also be connected to the settings alone, without access to members' posts. The installation and
  update guides have a version for AI agents.
- **Passkeys**: members sign in with their device's fingerprint or face recognition, without a
  password. Two-factor authentication with an authenticator app is supported too.
- **Runs on a shared host**: it needs PHP and SQLite, MySQL or MariaDB. Cron, a process kept running
  and Node.js on the server are not required.
- **Succeeds OpenPNE 3**: it takes over the members, diaries, groups and more of an
  [OpenPNE 3](https://github.com/openpne/OpenPNE3) site. The Classic look keeps OpenPNE 3's screens
  and addresses.

## Features

- **Posting and talking**: diaries, a timeline, groups (talk, topics, events, a calendar), direct
  messages, polls, reactions
- **Notifications**: by mail, and by push to phones and computers
- **Administration**: members, posts, registration and the look of the site, in an admin panel
- **Languages**: English and Japanese, chosen by each member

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
- The mail it sends, which stays on your machine: <http://localhost:8025>

This setup is for trying and developing OpenPNE. A site for people to use is installed from a
release, by the guides below.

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

A site for people to use runs a [release](https://github.com/openpne/openpne/releases), not `main`.
A version is the date the release was planned for, such as `2027.01.01`. Another one of the same day
adds a number: `2027.01.01.1`. What changed is in the release's notes. There is no alpha, beta or
stable version. Fixes, security fixes among them, go into the newest release only.

## Reporting a problem

Use the forms under [New issue](https://github.com/openpne/openpne/issues/new/choose), in English or
Japanese. For a vulnerability, [SECURITY.md](SECURITY.md) says how to report it privately.

## License

[Apache License 2.0](LICENSE)
