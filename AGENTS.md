# For AI agents

OpenPNE is a community site built with Laravel. Members' pages come in two looks: Modern (React,
`resources/js`) and Classic (Blade, `resources/views`). The admin panel is React as well
(`app/Admin`, `resources/js/admin`).

https://www.openpne.jp/agents.md leads to this file as it is in the newest release. The links are
relative to where it leads.

If you were asked to work on a site and do not run on its server, ask how to sign in to it over SSH.

- **Updating a site to a newer release**: follow
  [.agents/skills/updating-openpne/SKILL.md](.agents/skills/updating-openpne/SKILL.md).
- **Changing the source of a site**: read [docs/changing-the-source.md](docs/changing-the-source.md)
  first, and record the change as it says. The next update depends on that record.
- **On a server that holds members' data**, or other people's: what you read there goes to the
  company that runs your model, if one does. Ask the person before you start. For someone who does
  not want that, follow
  [docs/ai-help-without-members-data.md](docs/ai-help-without-members-data.md).
- **Installing**: follow [docs/installing-with-an-agent.md](docs/installing-with-an-agent.md).
- **Developing**: [docs/developing.md](docs/developing.md). How each part works is in
  `docs/internals/`; read the one for the part you change.
