# Security policy

## Supported versions

Security fixes go into the newest [release](https://github.com/openpne/openpne/releases) only. A fix
is published as a new release; earlier ones are not patched, and `main` between releases is the
development line.

## Reporting a vulnerability

Report it privately through this repository's advisory form:
<https://github.com/openpne/openpne/security/advisories/new>

Do not open a public issue or pull request for it. A report is easiest to act on when it says:

- the release or commit you tested;
- what an attacker gains, and what they need first (an account, a role, a setting);
- the steps, or a request, that show it.

## What to expect

Reports are read and answered on a best-effort basis; the project does not commit to a response
time. Please keep a report private until a release that fixes it is published. There is no bug
bounty.

## Vulnerable dependencies

The locked PHP and JavaScript packages are checked against the known advisories every four hours, on
every pull request, and again before a release, which is not published while one is open unless it is
found not to affect OpenPNE. Like a report, an advisory is acted on at best effort, with no committed
time; a fix reaches a site as a new release.

## Scope

This policy covers the OpenPNE code in this repository. A problem with one site — its
configuration, its hosting, or what its members have posted — goes to that site's operator.
