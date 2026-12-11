# Security policy

## Supported versions

Ada is before 1.0: only the latest release receives security fixes.

## Reporting a vulnerability

Please do not open a public issue for a security problem.

Report it privately through GitHub: on the repository, **Security → Report a vulnerability**
(a [private security advisory](https://github.com/ada-assistant/ada/security/advisories/new)). Describe what
you found, how to reproduce it and what an attacker could reach.

You will get an answer within a week. Once a fix is released, the advisory is published and credits
you unless you prefer otherwise.

## Scope

Ada is self-hosted software. A report is in scope when it affects the code of this repository: the
API, the web interface, the `ada` command-line client, the published images.
The configuration of someone's own deployment is theirs to secure — the
[installation guide](docs/installation.md) says what a production setup needs.
