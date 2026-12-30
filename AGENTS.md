# For AI agents

OpenPNE is a community site built with Laravel. Members' pages come in two looks: Modern (React,
`resources/js`) and Classic (Blade, `resources/views`). The admin panel is React as well
(`app/Admin`, `resources/js/admin`).

## Changing OpenPNE

- **Before**: read the one file in `docs/internals/` for the part you change. If the change makes it wrong, correct it in
  the same pull request, and likewise `docs/developing.md` and the texts of the AI tools (`app/Mcp`).
- **Leave the guides alone**: for a change of code, do not read or correct the README and the guides for sites (the other
  files right under `docs/`), nor look whether they need it. They are brought up to date together before each release.
  Only when a test that reads one fails, correct what it names. `docs/mcp-tools.md` is generated:
  `php artisan openpne:mcp:tool-reference`.
- **Before handing over**, about half a minute, besides the tests of what you changed. They need an `.env` with a key
  ([Without Docker](docs/developing.md#without-docker)):

  ```bash
  vendor/bin/phpunit tests/Unit tests/Feature/Architecture tests/Feature/I18nCoverageTest.php tests/Feature/Mcp/AiReachTest.php
  vendor/bin/pint --dirty
  npm run type-check && npm run lint    # after a change in resources/js
  ```

- Setting up, the Docker commands and the browser tests: [docs/developing.md](docs/developing.md).

## Working on somebody's site

https://www.openpne.jp/agents.md leads to this file as it is in the newest release. The links are relative to
where it leads. If you do not run on the site's server, ask how you can reach it.

- **On a server that holds members' data**, or other people's: what you read there goes to the company that runs your
  model, if one does. Tell the person before you start, and let them choose whether you work there or
  [without seeing the data](docs/ai-help-steps.md).
- **Installing**: [docs/installing-with-an-agent.md](docs/installing-with-an-agent.md).
- **Updating**: [.agents/skills/updating-openpne/SKILL.md](.agents/skills/updating-openpne/SKILL.md).
- **Changing the source of a site**: [docs/changing-the-source.md](docs/changing-the-source.md) first, and record the change
  as it says. The next update depends on that record.
