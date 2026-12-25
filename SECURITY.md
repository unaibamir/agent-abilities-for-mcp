# Security Policy

## Supported versions

Security fixes go onto the current release. Older versions are not patched separately.

## Reporting a vulnerability

Report security issues privately so a fix can go out before the details are public. Please don't open a public GitHub issue or post in the WordPress.org support forum for anything security-related.

Two private channels:

- Preferred: open a private report on GitHub. Go to the repository's Security tab and choose "Report a vulnerability." The thread stays private until there's a fix.
- Email: unaibamiraziz@gmail.com

To make triage faster, include what you can: the affected version, what the issue is and what it lets an attacker do, and the steps to reproduce it. A small proof of concept helps a lot.

You'll get an acknowledgement within a few days, then an assessment and coordination on a fix and a disclosure timeline. Reporters who want credit get it once the fix ships.

The plugin has four outbound network paths and no telemetry:

- The Connection tab's checks against your own site.
- The upload-media-from-url ability, which fetches a URL an agent supplies. It stays off until you enable it.
- With OAuth and "Let apps identify themselves with a web address" on, reading the public details of an app that uses a web address as its ID. This happens only when a signed-in user opens or approves that app's approval page.
- With OAuth and "Let apps identify themselves with a web address" on, a request to api.wordpress.org that finds out whether the site can reach outside addresses.

It stores OAuth 2.1 credentials as SHA-256 hashes in its own tables. Reports most often land on capability checks, input handling, the OAuth flow, or the SSRF hardening around the two fetches of an address someone else supplies: the agent's URL and the app's web address. Both refuse private and reserved addresses and follow no redirects.
