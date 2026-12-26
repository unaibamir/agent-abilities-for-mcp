# Agent Abilities for MCP - Connect Claude and ChatGPT with Permission Controls and Audit Log

WordPress MCP server for Claude and ChatGPT with limited access, a pause switch, read-only mode, drafts you approve, playbooks and an audit log.

| | |
|---|---|
| **Contributors** | unaibamir |
| **Tags** | mcp-server, ai-agent, claude, mcp, abilities-api |
| **Requires at least** | 6.9 |
| **Tested up to** | 7.2 |
| **Requires PHP** | 7.4 |
| **Stable tag** | 1.14.0 |
| **License** | [GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html) |

Agent Abilities for MCP is a free WordPress MCP server plugin. It adds an MCP endpoint to a site and exposes WordPress abilities to AI agents, so Claude, ChatGPT, Cursor and other MCP clients can work on it as a WordPress user you choose, with that user's role and no more. It ships 229 abilities (97 core, 132 for plugins such as WooCommerce, ACF and Yoast SEO) and all start switched off, except the read tools first-run setup turns on.

This is the GitHub home of the plugin. The listing for site owners lives on [WordPress.org](https://wordpress.org/plugins/agent-abilities-for-mcp/), and this page is for anyone who wants to read the code, wire the plugin into their own stack or send a patch.

## What the plugin does

Typical setups:

* Connect Claude (custom connector) or ChatGPT (custom MCP server) to WordPress over OAuth, or connect Cursor, VS Code and other clients with OAuth or an Application Password.
* Give an AI agent read-only access: read-only mode unloads every write tool this plugin serves.
* Let Claude or ChatGPT draft posts without publishing: Force draft on create saves the posts, pages and products an agent creates as drafts, and the Needs review card on the Dashboard lists them.
* Pause one OAuth connection, give it an end date or a lower rate limit, or refuse every MCP request at once with Pause all access.
* Revert what an agent changed from the Changes tab, which covers 25 of this plugin's tools and keeps 30 days.

Abilities are registered on the WordPress 6.9 Abilities API and served through the official MCP Adapter, which is bundled, so if the standalone Adapter plugin is active too the plugin uses whichever copy loads first. Every call to its tools runs as the WordPress user the connection belongs to, over OAuth or an Application Password, and is checked against that user's capabilities.

The admin screen has a switch for each ability, plus read-only mode, per-role and per-connection allowlists, a rate limit, an IP allowlist and Pause all access, and each OAuth connection gets its own pause, end date, rate limit and access preset. An Activity Log table in the site's own database records the acting user, the tool, the argument keys and an identifier-only note, and it never stores free-text content.

The Changes tab keeps 30 days of what agents changed with 25 of the plugin's tools and reverts a change if the item hasn't been edited since. It shows field names, never contents, though the earlier values are stored in a table in the site's database, which uninstall always drops. Two optional tools, `aafm/list-changes` and `aafm/undo-change`, let an agent undo what its own connection changed in the last 24 hours. Both start off, and the Read only, Content editor and Shop manager presets leave `aafm/undo-change` out.

Playbooks are step-by-step instructions the owner writes, and agents read the Active ones through two read tools, `aafm/list-playbooks` and `aafm/get-playbook`. Writes through the plugin's general content tools to pages owned by Elementor, Divi, Enfold, WPBakery or another page builder on the list in the readme.txt FAQ are refused, except Restore revision on Avada and WPBakery pages. An edit that only sets the excerpt goes through and leaves the stored content as it was, unless the plugin can't tell which builder owns the post. Avada and WPBakery pages have their own tools instead: they read a page as an outline, change an element's settings or text, add, move and remove elements, and refuse any save that would change something else on the page.

Minimum versions: WooCommerce 9.1, All in One SEO 4.9.8, The Events Calendar 6.17.3.1 and Event Tickets 5.29.3.1. Below these, their tools stay hidden and the Integrations tab says why. A plugin that doesn't declare its reads as read-only has them treated as writes, so read-only mode unloads them. A tool whose own permission check needs an item id is listed for anyone who can edit posts, and that plugin's own check refuses the call if their role can't run it.

One scope note: the Adapter has a default server that other plugins can publish tools to, and those tools are outside this plugin's controls, except that Pause all access refuses requests to that server too. A Settings choice (Automatic, Always on, Always off) decides whether that server runs, and this plugin's own tools are never on it.

## Install and connect

1. Copy the plugin to `/wp-content/plugins/agent-abilities-for-mcp`, or install it from the Plugins screen, and activate it.
2. Open Agent Abilities for MCP in the admin menu and switch on the tools you want on the Abilities tab, since first-run setup turns on only a set of read tools and nothing else is on by default.
3. Copy the endpoint from the Connection tab. Hosted apps (ChatGPT, Claude, Manus) take the URL as a custom connector and ask you to approve it once over OAuth.
4. Click Check my connection to confirm the server answers.

The [getting started guide](https://agentabilitieswp.com/docs/getting-started/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo) and [connecting a client](https://agentabilitieswp.com/docs/connecting-a-client/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo) cover each client. Claude takes the endpoint under Customize, then Connectors, as a custom connector, while ChatGPT takes it on the web under Plugins, Add custom MCP server, and per OpenAI's [help article](https://help.openai.com/en/articles/12584461) that needs a Business or Enterprise/Edu workspace for full access, or Pro for read and fetch only.

### Endpoint and client config

The endpoint sits under your REST API (replace `example.com` with your domain):

```
https://example.com/wp-json/agent-abilities-for-mcp/mcp
```

OAuth discovery documents are served at `/.well-known/oauth-protected-resource` and `/.well-known/oauth-authorization-server`, so a server rule that blocks dotfile paths makes discovery fail, and the nginx rule that fixes it is in the [troubleshooting guide](https://agentabilitieswp.com/docs/troubleshooting/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo).

Editors and command-line clients use a config file. The standard block runs the open-source [`mcp-remote`](https://www.npmjs.com/package/mcp-remote) bridge on your own machine, which walks you through the same one-time OAuth approval in the browser, so the file itself holds no secret:

```json
{
  "mcpServers": {
    "agent-abilities": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "https://example.com/wp-json/agent-abilities-for-mcp/mcp"]
    }
  }
}
```

VS Code keys the same block as `servers` in `.vscode/mcp.json`. If you'd rather use an Application Password, create the dedicated agent user the Connection tab offers (a Subscriber, so raise its role to match the job) and connect through the [`@automattic/mcp-wordpress-remote`](https://www.npmjs.com/package/@automattic/mcp-wordpress-remote) bridge:

```json
{
  "mcpServers": {
    "agent-abilities": {
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@latest"],
      "env": {
        "WP_API_URL": "https://example.com/wp-json/agent-abilities-for-mcp/mcp",
        "WP_API_USERNAME": "your-agent-user",
        "WP_API_PASSWORD": "PASTE-APPLICATION-PASSWORD-HERE"
      }
    }
  }
}
```

The Connection tab generates both blocks with your real endpoint, plus a Windows variant that wraps `npx` in `cmd /c`. An Application Password works across the whole REST API, so this plugin's limits apply only to calls through its MCP endpoint, whereas a token it issues over OAuth works on that endpoint alone.

## For developers

### Hooks and filters

These are the main extension points. Every name starts with `aafm_`.

| Hook | Type | What it does |
|---|---|---|
| `aafm_mcp_allowed_origins` | filter | The browser origins allowed to call the endpoint, as `scheme://host[:port]`. Defaults to the site's own origin plus claude.ai, claude.com, chatgpt.com and chat.openai.com. A request with no Origin header is never affected. |
| `aafm_meta_write_full_resave` | filter | Receives `false`, `'post'` or `'term'`, and the ID. Return `true` to re-save the object after an agent changes only its custom fields, for page caches that listen to `save_post`. The default only clears the cache entry. |
| `aafm_agent_meta_written` | action | Fires with `'post'` or `'term'` and the ID after an agent changes only custom fields. |
| `aafm_oauth_min_capability` | filter | The capability needed to approve an OAuth connection. Default `edit_posts`. If any callback is attached, it overrides the Settings role list. |
| `aafm_playbook_starters` | filter | Add starter playbooks. The five built-in starters are restored after the filter, so it cannot remove or replace them. |
| `aafm_ability_called` | action | Fires with the normalized record after an Activity Log row is written. |
| `aafm_write_completed` | action | Fires with a copy of the result and the target once a write's outcome is decided, for every status. |
| `aafm_force_read_only_mode` | filter | Return `true` to force read-only mode on. It can only turn the mode on, never off. |
| `aafm_high_risk_abilities` | filter | Add ability names or other plugins' slugs to the high-risk set. The built-ins are merged back in, so it can only add. |
| `aafm_force_block_high_risk_abilities` | filter | Return `true` to keep the high-risk lock on whatever Settings says. It can only lock, never unlock. |
| `aafm_serve_openid_configuration` | filter | Return `false` on a subfolder install that runs its own OpenID Connect provider, so `/.well-known/openid-configuration` is left to it. Default `true`. |
| `aafm_bridge_discovery_capability` | filter | The capability a user needs to see a bridged tool whose own permission check needs an object id. Default `edit_posts`. Receives the wrapper tool name. |
| `aafm_rate_limit_per_min`, `aafm_ip_allowlist`, `aafm_max_title_len` | filters | Adjust the stored value. A filter cannot switch off a limit the site owner set in Settings. |
| `aafm_page_builder_markers` | filter | Map of post meta key to builder name used by the page builder guard. |
| `aafm_allowed_post_types` | filter | Custom post types exposed to the content tools. Types that fail the eligibility check stay refused. |
| `aafm_undo_secret_key_patterns` | filter | Regular expressions for meta keys whose values change history must never keep. Receives the default pattern and can only add; the defaults always stay. |
| `aafm_build_server_tools_for_request` | filter | Whether this request builds the MCP tool set. Since 1.13.0 a request that is not for the MCP route (another REST route, wp-admin, cron) skips it, on PHP runtimes that start fresh for every request. Return `true` to build it on every request, as before 1.13.0. Code that calls `rest_do_request()` for the MCP route from another kind of request must add this filter before the first `rest_get_server()` call. |
| `aafm_backup_gate_vouch` | filter | Return exactly `true` to say a good backup exists by other means (a host backup, another backup plugin) for one tool call. It receives the ability name and has no effect while the backup gate is off. |
| `aafm_backup_gate_inline_checksum_max_bytes` | filter | How many bytes in total one backup check may hash during a tool call. Default 8388608 (8 MB), clamped to 0 to 32 MB. |
| `aafm_site_purge_budget` | filter | Tune the page cache purge budget: window, limit, whole-site cost and cooldown, wall time, request cap and timeout. Receives an array with the keys `window`, `limit`, `site_cost`, `site_cooldown`, `wall_seconds`, `http_cap` and `http_timeout`. Values are clamped, so it cannot switch the budget off. |
| `aafm_site_litespeed_serving` | filter | Receives whether a LiteSpeed or OpenLiteSpeed server was detected. Return `true` on a site behind a LiteSpeed ADC or QUIC.cloud front, which cannot be told from the request; any other value counts as no LiteSpeed cache. LiteSpeed Cache must still be active. |
| `aafm_site_redirect_protected_paths` | filter | Add paths, each starting with `/`, that a redirect should not take over. In 1.13.0 the list only sets the `protected_path` flag of the test redirect tool. The built-in paths (the home path, the REST prefix, wp-admin, wp-login.php and the other core entry points) are added back afterwards, so it can only add. |

### WP-CLI

```
wp aafm catalog export [--pretty] [--include-native]
```

It prints the abilities that other active plugins register as `aafm.catalog/v1` JSON, and `--include-native` appends this plugin's own abilities.

### Running the checks

Everything runs in DDEV on PHP 8.3:

```
ddev exec phpunit
ddev exec phpcs
ddev exec phpstan analyse
```

Don't run `wp plugin check` against the dev checkout, because the plugin is symlinked to the repo root and Plugin Check follows the link into the bundled WordPress install. [CONTRIBUTING.md](CONTRIBUTING.md) explains how to run it against a clean export, and how an ability goes from a registry row to an MCP tool.

### Contributing and security

Patches are welcome. Read [CONTRIBUTING.md](CONTRIBUTING.md) first and keep each commit to one logical change. A vulnerability should go through the Report a vulnerability option on the repository's Security tab (see [SECURITY.md](SECURITY.md)) and not a public issue.

## Outbound requests

This plugin sends no telemetry and, on its own, sends none of your content to an AI provider.

It makes four kinds of outbound request. The first is the Connection tab's checks: requests from your site to its own address. The second needs the upload-media-from-url ability, which is off by default: it fetches the HTTPS URL your AI client supplies into your media library, refuses private and reserved addresses and follows no redirects. That server sees the URL, your site's IP address, the time and this plugin's name. The plugin adds no content, credentials or site data.

The other two happen only with OAuth and "Let apps identify themselves with a web address" on. When someone opens the approval page for an app that uses a web address, such as Claude or ChatGPT, your site reads the app's public details there (claude.ai or chatgpt.com) and sometimes again on approval. To find out whether it can reach outside addresses, your site also requests a small public version list from api.wordpress.org: when either setting is turned on, when you choose Check my connection, and in the background weekly, or daily until a check passes. Neither request carries your content, credentials or site data. The other server sees your site's IP address, the time and this plugin's name. Turning that setting off stops both.

When an agent calls Avada Studio tools, Avada downloads content from avada.studio under your Avada registration; this plugin sends nothing. Avada's [terms](https://avada.com/terms-and-conditions/) and [privacy policy](https://avada.com/privacy-policy/) apply. The bridges above run on your own machine and are not bundled.

Policies: [WordPress.org privacy](https://wordpress.org/about/privacy/), Anthropic [terms](https://www.anthropic.com/legal/consumer-terms) and [privacy](https://www.anthropic.com/legal/privacy), OpenAI [terms](https://openai.com/policies/terms-of-use/) and [privacy](https://openai.com/policies/privacy-policy/).

## FAQ

### Why do I see "Another version of MCP Adapter is already loaded"?

That notice comes from a copy of the MCP Adapter that runs its own loader and finds the adapter already loaded by a different copy. This plugin bundles adapter 0.7.4 and loads it without that loader, so its own copy never prints the notice. When the standalone Adapter plugin loads first, its copy runs; when it loads second, this plugin asks it to step aside unless WP_MCP_AUTOLOAD is set.

If the notice still shows, another plugin ships its own copy of the adapter. The Connection Doctor report on the Connection tab shows which copy is running. If it says bundled, this plugin's copy is in use and the notice comes from the other plugin's copy, so update or remove the plugin that bundles its own MCP Adapter.

### An app shows a 403 error before the approval page appears. What can I do?

A firewall on your host or CDN may be refusing the request, because it contains a web address. Ask your host to allow a web address inside requests to your site's sign-in address (`/?aafm_oauth=authorize`), to `/wp-json/agent-abilities-for-mcp/` and to `/wp-login.php`, and to keep the firewall's other rules on for them, above all on the login page. If the firewall also stops Revoke on the Connection screen, Pause all access still works, but it stops every connection until you resume.

### Can an AI agent clear my page cache, check redirects or see my backups?

Yes, with 13 tools that need a user who can manage options. All start switched off, but first-run setup turns on the three health tools below with its other read tools. Four work with your page cache plugin: one reports which supported cache plugins are active, and three clear one post, one URL or the whole site. Each result says, per plugin, whether a cached copy was found and removed, the purge was only requested, or it failed or was skipped. LiteSpeed Cache, W3 Total Cache and Proxy Cache Purge can't confirm a removal, so their results say requested. Supported: WP Super Cache, WP Fastest Cache, W3 Total Cache, WP-Optimize, Cache Enabler, Hummingbird, Jetpack Boost, SpeedyCache, Breeze, SiteGround Speed Optimizer, LiteSpeed Cache, Nginx Helper and Proxy Cache Purge.

Four more tools read redirects from Redirection, Rank Math, Safe Redirect Manager, 301 Redirects and Slim SEO. They list redirects, read one and test which redirect a URL would hit, and they list not-found addresses for every plugin except Safe Redirect Manager, which keeps no such log. They change nothing. Two tools report UpdraftPlus backups, and three report Site Health results, waiting updates and scheduled tasks. On a multisite network the purge and backup tools are refused and the health tools need a super admin.

These tools call the other plugin's own purge and read functions, and this plugin sends no request of its own for them. This plugin doesn't purge a CDN, Cloudflare, Varnish or a host's cache itself, but a cache plugin can pass the purge on to one it is set up for: Proxy Cache Purge to its proxy, Nginx Helper to nginx, SiteGround Speed Optimizer to SiteGround's server cache, and W3 Total Cache or WP Fastest Cache to Varnish, Cloudflare or a CDN configured inside them. Some cache plugins also send requests to your own site while they purge.

### What is the backup gate?

A setting on the Settings tab that starts off. You tick the risky tools it covers, and each one is then refused unless UpdraftPlus has a database backup from the last 24 hours that passed a check. A small backup is compared with the checksum UpdraftPlus recorded when the tool is called, and a larger one is checked in the background about once an hour. A backup too large to check in time keeps those tools refused unless you switch on Large backups to accept it on its size alone. A backup kept only off-site has no file here to check, so it stays refused unless you switch on Off-site backups, which trusts UpdraftPlus's own record of it. Without UpdraftPlus every ticked tool is refused. The gate covers tools run through this plugin, not tools another plugin serves from its own MCP server. No tool can start a backup, so run one in UpdraftPlus or let its schedule do it.

## More documentation

- [Documentation](https://agentabilitieswp.com/docs/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo)
- [Safety controls](https://agentabilitieswp.com/docs/safety-controls/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo)
- [Connection controls](https://agentabilitieswp.com/docs/connection-controls/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo)
- [Block tools](https://agentabilitieswp.com/docs/block-tools/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo)
- [Supported clients](https://agentabilitieswp.com/clients/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo)
- [Security](https://agentabilitieswp.com/security/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo)

## Disclaimer

The Model Context Protocol is an open specification that Anthropic originally developed. Claude, ChatGPT, Cursor, VS Code, Gemini and other product names belong to their owners, and Agent Abilities for MCP is a third-party plugin that isn't affiliated with, endorsed by or sponsored by any of them.

## Changelog
### 1.14.0

* **Feature:** Apps such as Claude and ChatGPT can identify themselves with a web address instead of registering on your site first. It is on by default unless you had turned Dynamic client registration off, it has its own switch on the Connection screen, and a person still approves every new connection.
* **Feature:** With OAuth and that option on, your site reads an app's public details from the app's web address when the approval page opens, and requests a small public file from api.wordpress.org to check that it can reach outside addresses. Neither request carries your content. Turning the option off stops both.
* **Feature:** The plugin screens, setup wizard and approval page have the new logo and colours. The layout and every setting are where they were.
* **Fix:** Sign-ins could fail when WordPress is in a subfolder, when an app's `state` value held special characters, or when an app used a `[::1]` address; all three now work. Approving the Gemini app in Chrome left you on the approval page; it now connects. Notices from other plugins now show between the header and the tabs instead of above the header, the approval page follows right-to-left languages, and switches, filters and keyboard focus stay visible in high-contrast mode and near the save bar.
* **Fix:** SEO variables such as `%%category%%` and text such as `25%ca` lost characters in titles, SEO fields and schemas; they are now kept. Changing only the start or end of an event in The Events Calendar could block later updates to it, and addresses with a quote or backslash failed on GeoDirectory 2.8.202 and newer; both now work. New links made from a title no longer contain codes such as `%ca`, which gave a 404. MCP Adapter is now 0.7.4.

### 1.13.2

* **Fix:** Agent writes to pages built with Enfold, Thrive Architect, SiteOrigin, BeTheme and nine other page builders (the FAQ lists them) reported success but could change nothing or damage the layout; they are now refused, as for Elementor and the rest. Only an excerpt-only edit goes through, so title, status and term changes sent with the update tools are refused too, and a title, content or status change made on such a page before the update can't be undone from change history.
* **Fix:** On WordPress 7.2, a whole number in the 64-bit integer range sent as a custom field value no longer loses digits, and WordPress 7.2's default theme, Ipsum, no longer starts the MCP Adapter's default server in Automatic mode.
* **Fix:** On WordPress 7.2 the WPBakery and Avada text tools let a user who can't post unfiltered HTML write a square bracket as a character reference with no semicolon; it is now refused. On a WPML site the Connection tab could show the endpoint inside a language directory, where OAuth sign-in fails; it now shows the main address. The setup wizard now turns OAuth on when you copy the URL, so a client can connect before you click Continue.
* **Fix:** Requests that failed with an MCP protocol error (an unknown method or tool, an unsupported protocol version) left no row in the Activity Log; they are logged again, and a request refused over its Mcp-Method or Mcp-Name header is now logged too. An unknown method inside a session is answered in band again, not with an HTTP 404 that a client reads as a closed session, and browser clients can send the Mcp-Method and Mcp-Name headers.
* **Chore:** Tested up to WordPress 7.2. The FAQ lists every page builder the guard covers and explains which WPBakery and Avada edits, and which reverts, a user who can't post unfiltered HTML is refused from WordPress 7.2.

### 1.13.1

* **Fix:** Clients that left out the MCP-Protocol-Version header after connecting got an HTTP 400 on every later request; they now connect, with the bundled MCP Adapter updated to 0.7.2.

### 1.13.0

* **Feature:** Agents can clear one post, one URL or the whole site from the page cache of 13 cache plugins, including LiteSpeed Cache, WP Super Cache and W3 Total Cache. Each plugin's result says whether a cached copy was found and removed, the purge was only requested, or it failed or was skipped.
* **Feature:** Agents can list redirects, read one and test which redirect a URL would hit in Redirection, Rank Math, Safe Redirect Manager, 301 Redirects and Slim SEO, and see not-found addresses in all of them but Safe Redirect Manager. None of it changes anything. wpbakery-replace-text now returns a restore point when the site keeps revisions, and Check my connection shows when another plugin, such as WP Rocket or Rank Math, also runs an MCP server.
* **Feature:** Backup gate: a Settings option, off by default, that refuses the risky tools you pick unless UpdraftPlus has a checked backup from the last 24 hours. New read tools report those backups, Site Health results, waiting updates and scheduled tasks, and make no outbound requests.
* **Fix:** A stored Bridge list could register the MCP Adapter's own tools, which let an agent run another plugin's tools past the Bridge enable list and the high-risk lock; those tools are never bridged now.
* **Fix:** Codex and other clients that send a client title could fail to connect with an "Expected object, got array" error; they now connect. Undo now records update-term calls made without a taxonomy and puts AIOSEO's meta rows back exactly, lists and search include past events from The Events Calendar, and smaller fixes cover page totals, menu item order, clearer refusals, prices, stock quantity and captions in list rows, WPBakery image ids, skipping the MCP tool set on other REST routes, the FAQ and the admin header.

### 1.12.0

* **Feature:** Agents can edit WPBakery Page Builder and Avada pages element by element with tools such as avada-update-element and wpbakery-insert-template. Restore revision works there too. [See every tool](https://agentabilitieswp.com/abilities/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo).
* **Feature:** Users who can manage options can change WPBakery settings, Avada Global Options, layouts and Slider settings, and import Avada Studio items. Page CSS and page options can be set per page.
* **Feature:** list-navigations and update-navigation read and replace block-theme menus, pages take a parent and a template, update-site-settings sets the static homepage, and wc-update-product can remove an attribute.
* **Feature:** Connection adds Add to Cursor and Add to VS Code links and can end tokens issued for an old site address. Other plugins is now Plugins' own tools, and the accent follows your Admin Color Scheme.
* **Fix:** update-page, update-post and replace-in-post overwrote Divi page layouts and now refuse them, and avada-replace-text refuses a save that would strip other content.
* **Fix:** Expired or revoked OAuth tokens now get error="invalid_token", and alert emails go through WP-Cron on hosts that can't finish the page before sending.

### 1.11.2

* **Feature:** A new Changes tab keeps 30 days of what agents changed with 25 tools and reverts a change if the item hasn't been edited since, and a site-wide find and replace reverts as one group. Every write tool now reports whether its change can be undone, with a reason when it can't (permanent deletes, orders, refunds).
* **Feature:** Two new tools, list-changes and undo-change, let an agent see and undo its own changes from the last 24 hours, up to 30 undo calls an hour per connection. Both start off, and undo-change is destructive, so the Read only, Content editor and Shop manager presets leave it out.
* **Fix:** wc-update-payment-gateway's order is now a zero-based position, as wc-get-payment-gateway reports it, and the write renumbers the stored gateway order, so a script that passed a stored sort value now gets a position. wc-get-order returns payment_method and payment_method_title, a variation's sale price can be cleared with an empty string, and WordPress's export and erase personal data tools now cover the activity log and the new change history.
* **Fix:** A refund above the remaining amount, a user deleting their own account, deleting or demoting the last administrator, a missing reassign user, trashing an item already in the Trash and a tool aimed at a content type that isn't exposed now each return a named error instead of a generic one.
* **Chore:** Change history is stored in its own table, which is dropped on every uninstall and emptied by Reset, and several tool descriptions and messages were reworded.

### 1.11.1

* **Fix:** The high-risk lock now holds wc-create-order, WooCommerce's own order status and order update tools, and the Secure Custom Fields tools that can store a callback name, and its filter accepts other plugins' slugs. Shop manager connections no longer reach wc-create-order, and post tools no longer reach a type whose own tool is off.
* **Fix:** Agent writes to WPBakery, Bricks, Oxygen, Breakdance and Brizy pages are refused, but a page builder's post or page now accepts an edit that only sets the excerpt and keeps its stored content as it was, unless the plugin can't tell which builder owns it. A role with only read_private_posts no longer lists other people's drafts, the user meta tools can't reach the MCP session store, Test connection no longer sends your login cookies to another host, and a bridged tool's crash text no longer reaches the agent under WP_DEBUG.
* **Fix:** Bridged WooCommerce product create and update tools no longer leave ChatGPT stuck on an old tool list. Rank Math's get-head shows a post's own title and description, the Activity Log records which object each built-in write tool changed (a count for the site-wide replace), and invalid URLs, an event end before its start, a sale price above the regular price and similar bad input are refused with an error instead of being saved or ignored.
* **Fix:** A batch of smaller fixes across Quick Connect and Reset, subsite deletion, Force draft on product variations, meta tools that now say why a key was refused, the product types wc-create-product offers, protected excerpts, term backslashes, empty meta, SEO head and search answers, OAuth discovery on subfolder installs, and LiteSpeed and WP Fastest Cache purging after agent meta writes.
* **Chore:** Five old admin save actions are gone (a script calling them directly should use aafm_save_abilities_page), readme wording is corrected, and integration minimum versions are listed.

### 1.11.0

* **Feature:** The Other plugins tab says which plugin provides each group of tools (or its namespace, when the plugin cannot be identified), labels each tool Read, Write or Destructive from the plugin's own annotations (an unlabelled tool is treated as destructive and says so), and marks tools that may return personal data such as form entries, orders, learner or member records. That mark is a hint from the plugin and tool name, not a full check.
* **Feature:** When a plugin update or a newly activated plugin adds tools, a "New tools since your last review" card lists them. They stay off until you switch them on, and Settings can send a notification for them.
* **Feature:** Each plugin on the Other plugins tab has an "Allow only read tools" button, and the Activity Log can filter to one plugin's tools.
* **Fix:** A bridged tool's error names the plugin, using the name from its header once cleaned up, for example "WPForms Lite" instead of "wpforms", or names the tool namespace and says so when the plugin cannot be identified. The Quick Connect note no longer promises deletes go to Trash, the upload tools name the upload-files capability, and Content editor and Shop manager say they can read playbooks.
* **Chore:** The TEC events list says whose draft events it returns, the Avada descriptions lost a dash, and leftover internal notes came out of the plugin's PHP comments.

### 1.10.2

* **Fix:** A request from another site's web page now gets a 403 even when it carries wrong credentials, and responses requested with ?_envelope=1 send Cache-Control: no-store like every other response.
* **Fix:** Content editor and Shop manager connections can read playbooks. The Playbooks editor refuses to save over a playbook someone else changed after you opened it, and keeps your text in the form.
* **Fix:** The unknown ACF field refusal names fields only for callers who can list them. A paused connection no longer leaves a "paused" note in the server instructions after you resume it. An app the site no longer recognizes now gets the steps and MCP URL to add it again.
* **Fix:** Seven integration tool descriptions now match what the tools do, and every description that lists page builders names all five.
* **Chore:** The ability picker on the Playbooks tab has space between its search box and the count line.

### 1.10.1

* **Feature:** The new Playbooks tab holds step-by-step instructions for agents. Tick the abilities each one uses or add one of five starters. Two read tools, off until you enable them, let agents list and load Active playbooks.
* **Fix:** A paused connection now signs in and lists tools, and each tool call returns a message that the connection is paused. Claude used to show a firewall or sign-in error instead.
* **Fix:** The MCP endpoint refuses requests from web pages on other sites, as the MCP specification requires, and sends Cache-Control: no-store on every response. Clients that open with server discovery now get the playbook list too.
* **Fix:** A blocked address, the rate limit and an unknown ACF field name now say why in the refusal. An unreadable playbook list is reported rather than overwritten, and a connection row shows Saved after you save it.
* **Chore:** New FAQ answers cover refreshing a client's tools, ChatGPT plans, playbooks and refused browser clients. The delete-tool and ChatGPT menu wording is corrected.

### 1.10.0

* **Feature:** Each OAuth connection can be paused and resumed without signing in again, given an end date and a lower rate limit of its own, and shows when and from which address it was last used. Approving an app, and Quick Connect, offer Read only, Content editor, Shop manager or Custom access.
* **Feature:** The Connection tab now has OAuth and Application Passwords tabs, a token lifetimes card (the client registration switch moved there from Settings), a switch that pauses all MCP access to the site, and a list of the agent users' Application Passwords with their last use and a Revoke button.
* **Feature:** Settings can limit which roles may connect an app and can read the visitor's real address behind Cloudflare or another proxy. Connection Doctor checks MCP headers, JSON bodies, redirects and stale or blocked discovery documents; the Dashboard says why an enabled tool is missing; tabs show a dot while they have unsaved changes; the Abilities tab opens on an All view listing every ability under its category, with the same bulk buttons each category has.
* **Feature:** Agents can list the site's block types and read one block's attributes, supports and styles, plus, for ACF blocks, its field names, choices and an example payload. A new Replace block tool swaps one block in a post or page without resending the whole page. Like every other tool, they stay off until you turn them on in the Abilities tab.
* **Fix:** Plain attribute text that WordPress would only entity-encode, such as an & in an ACF field, is now stored as written for users who may post unfiltered HTML, style and script elements are removed with their contents, WooCommerce product descriptions and Events Calendar events no longer strip the backslash escapes from block attributes, and writes that return content warnings now also flag unknown blocks or ACF fields, invalid attribute JSON and ignored block gaps. A custom-field-only change now clears that post's or term's cache entry (with an action for page caches and an opt-in full re-save for caches that need one), blank-looking IP allowlist lines are dropped, Settings and the Dashboard no longer scroll sideways on a phone, new drafts report real dates, OAuth clients and tokens record their creation time in UTC, and the Activity Log and Connection Doctor show placeholders while they load. The bundled MCP Adapter moves to 0.7.1.

### 1.9.0

* **Feature:** The Activity Log can be searched and filtered by user, connection, tool, plugin, date and text. Each call shows its connection and IP address, and its duration when it ran; the log adds a 7-day summary and a Live view. The CSV export follows your filters.
* **Feature:** Optional alerts, off by default: an admin notice, an email right away or a daily email when an app is authorized to connect, an Application Password is created for a user who can edit posts or for the agent user, a high-risk tool or permanent delete runs, calls are denied in a burst, or read-only mode or the high-risk lock is switched.
* **Fix:** A denied call now records why in the Activity Log, for example "key is not on the allowlist"; the message the agent sees is unchanged. Reading a meta key now logs a note the way writing one does.
* **Chore:** The Cloudflare advice in the FAQ, README and Help tab now points to "Configure AI bot policies" instead of the deprecated "Block AI bots" switch, and adds steps for WP Engine edge traffic rules and HTTP 429 limits.

### 1.8.1

* **Fix:** Bridged tools such as WooCommerce orders and products failed in strict clients like Claude when a value didn't match the format the source plugin declared, for example a date without a timezone or an empty URL. Bridged tools no longer advertise strict formats; the values are unchanged.

### 1.8.0

* **Feature:** A Site Brief box on the Settings tab lets you describe your site in a few lines. Every agent that connects to this plugin reads it.
* **Feature:** The Connection tab has a Connection Doctor. One click checks the connection from your own server and tells you what to fix, for example a host that strips the Authorization header.
* **Feature:** A Needs review card on the Dashboard lists the drafts your agents wrote, with Preview, Open in editor, Publish and Discard buttons. Discard moves the post to the Trash.
* **Fix:** Other plugins' tools on the MCP Adapter's default server stopped working while this plugin was active. A new Settings switch (Automatic, Always on, Always off) brings that server back, and existing sites move to Automatic, which starts it only when another plugin publishes tools there. This plugin's own tools never appear on it, so a site that used it only for WordPress core abilities should pick Always on.
* **Fix:** With Force draft on, an agent that sent "publish" again for a post that was already live took it offline. The post now stays live. A "WP_MCP_VERSION already defined" warning next to the standalone MCP Adapter 0.6.x and a Settings crash with an older adapter copy are also fixed, and the plugin title now names Claude and ChatGPT.

### 1.7.10

* **Fix:** Query Monitor showed a "bundled dependency" deprecation warning from the MCP Adapter on every request that started it; it no longer does.

### 1.7.9

* **Fix:** With the standalone MCP Adapter plugin (0.7.0) active and loading before this one, the /mcp endpoint returned a 404. It now serves in either load order.
* **Fix:** The standalone MCP Adapter plugin showed a red "Another version of MCP Adapter is already loaded" notice while this plugin's copy was in use. It no longer does.
* **Fix:** The adapter's per-request "bundled dependency" deprecation line no longer lands in the PHP error log.
* **Chore:** The bundled MCP Adapter moves from 0.6.1 to 0.7.0, and adapter versions 0.6.1 through 0.7.x are supported. The adapter itself now returns error -32602 instead of -32003 for an unknown tool, and clients must send the MCP-Protocol-Version header after initialize.

### 1.7.8

* **Feature:** A bridged ability's error now says which plugin returned it, and the Activity Log records that plugin's error code (the code only, never its message).
* **Fix:** 37 bridged tools from WooCommerce, Meta Box, SiteOrigin, Premium Addons, SEOPress, WPForms, Elementor and ElementsKit worked when called but never showed in the tool list. They now list for users who can edit posts, and the source plugin still decides whether a call is allowed.
* **Fix:** Deleting through bridged ACF reported an error after the item was already deleted. It now returns ACF's own result.
* **Fix:** Bridged results holding plain objects (such as a PixelYourSite response) were refused after the write had already happened. They now come through, and a refused call is logged as an error instead of success.
* **Fix:** On WordPress 7.0 and later, the raw exception text from a throwing plugin no longer reaches the client.

### 1.7.7

* **Feature:** The Abilities tab now has one Save changes button that saves every section on it, with an "Unsaved changes" note and a warning if you leave the page with edits pending.
* **Feature:** The Activity Log gets a row when an exposed list changes (content types, or post, user or term meta keys), giving the list name and how many keys were added and removed.
* **Fix:** Edits to exposed meta keys or content types were lost when you pressed only the main Save. The four separate section buttons are gone, and the one Save covers them.
* **Fix:** When a section fails to save, the page names it and keeps your edits so you can retry. Sections that did save stay saved.
* **Fix:** The Activity Log table scrolled sideways when a value such as the detail JSON was long; the columns now share the page width and long values wrap.

### 1.7.6

* **Fix:** An OAuth token issued for the MCP endpoint also signed its holder in on other REST routes, admin-ajax.php, admin-post.php, the comment form, the OAuth authorize screen and discovery URLs. It now works on the MCP route only.
* **Fix:** Meta, SEO, media, WooCommerce and The Events Calendar writes now check the database for what actually landed and report written, unchanged, refused or a failed read. The Activity Log records each outcome, identifiers only.
* **Fix:** Read-only mode, the high-risk lock, ability switches and the allowlist are read from the database on every MCP request. A failed read keeps the stricter setting, so a stale object cache can't loosen them.
* **Fix:** WP-CLI printed a pair of "called incorrectly" notices for each enabled bridge tool whose source plugin was inactive; those tools are now skipped quietly. Activity Log rows for denied calls now read "Attempted: ..." instead of looking like the change happened.
* **Fix:** Under a persistent object cache, the review prompt wiped other plugins' cached "option doesn't exist" entries; it now clears only its own. Smaller fixes land in replace-sitewide, WooCommerce gateway ordering, the Rank Math and AIOSEO head previews, and several tool descriptions.

### 1.7.5

* **Feature:** The Connection tab swaps the allowlist textarea for a searchable checkbox picker and adds role and client selects, a Client ID copy control, paginated tables, and cross-tab abilities search.
* **Fix:** A zero-match abilities search left the Save button stranded on an empty card; the savebar now hides and returns with the results.
* **Fix:** The client picker's hover and selected states looked identical; hover is now a border outline only.
* **Fix:** Ability order now survives a re-save, a stale search clears on keyboard navigation, a large allowlist no longer renders every checkbox at load, and new controls have accessible names and translations.
* **Fix:** Post, block and template writes now confirm what landed, a stuck OAuth migration can no longer re-enable a switch you disabled, comment counts no longer include hidden comments, and a failed token revoke no longer reports success.

Full release history: [agentabilitieswp.com/changelog](https://agentabilitieswp.com/changelog/?utm_source=github&utm_medium=readme&utm_campaign=plugin-repo)
