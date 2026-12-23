# any-mail-mcp-php

[![Tests](https://github.com/dave2sidefyn/any-mail-mcp-php/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/dave2sidefyn/any-mail-mcp-php/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/dave2sidefyn/any-mail-mcp-php)](https://github.com/dave2sidefyn/any-mail-mcp-php/releases/latest)
[![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)](#requirements)
[![License: MIT](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![Score on Glama](https://glama.ai/mcp/servers/dave2sidefyn/any-mail-mcp-php/badges/score.svg)](https://glama.ai/mcp/servers/dave2sidefyn/any-mail-mcp-php)

**Your e-mail is self-hosted – in Plesk, cPanel or on your own server – and you want to use it with AI. any-mail-mcp connects it to Claude and ChatGPT.**

Pure PHP: upload a ZIP to the web hosting you already have, and paste one URL into Claude or ChatGPT. No Node, no Docker, no third-party service in between. It speaks plain IMAP/SMTP, so it works with any standard mail server.

<p align="center"><img src="assets/how-it-works.svg" alt="Claude or ChatGPT talks to any-mail-mcp on your web space, which reads and writes mail in your mailboxes over IMAP and SMTP." width="720"></p>

## Highlights

| | any-mail-mcp | E-mail MCP server on your computer |
|---|---|---|
| **Runs on** | your web hosting, always on | usually each person's computer |
| **Set up** | in the browser; mail servers are detected | usually a config file or command line |
| **Works in** | any app that accepts a connector URL, also on the web and phone | apps on that computer |
| **Teams** | own login per person, shared mailboxes with access levels | usually one person |
| **Mail passwords** | encrypted on your server, never shown to the AI | on each computer |
| **Sending** | drafts first; new recipients wait for a person's approval | depends on the server |
| **Hidden instructions in e-mails** | hidden text removed, content marked as data | depends on the server |
| **Control** | activity log and statistics in the admin area | depends on the server |

Want local extras such as desktop notifications? Then a server on your own computer fits better.

## Contents

[What you can ask](#what-you-can-ask) · [Screenshots](#screenshots) · [Install](#install) · [Connect](#connect-your-ai-app) · [Tools](#tools) · [Mail servers](#mail-servers) · [Security](#security) · [Update](#update) · [Troubleshooting](#troubleshooting) · [Development](#development)

## What you can ask

- "What came in since yesterday that needs an answer from me?"
- "Find the contract from Meier AG, whatever folder it is in, and summarize the PDF."
- "Draft a reply to Anna: Tuesday works, and attach the offer from last week."
- "Invite Tom and Lisa on Friday from 2 to 3 pm, at our office." – and later: "Move it to Monday, same time."
- "Move all newsletters of this month to the folder Newsletter."

## Screenshots

<p align="center"><img src="docs/screenshots/overview.png" alt="Overview: your mailboxes with unread counts and who may use them, other mailboxes on the site (owners only, no content), the connector URL" width="760"></p>

<table>
<tr>
<td width="50%"><a href="docs/screenshots/approvals.png"><img src="docs/screenshots/approvals.png" alt="Approval of an e-mail to a new recipient"></a><br><b>Approvals</b> – e-mails to new recipients wait for a person</td>
<td width="50%"><a href="docs/screenshots/activity.png"><img src="docs/screenshots/activity.png" alt="Activity log"></a><br><b>Activity</b> – everything the AI did, per mailbox and person</td>
</tr>
<tr>
<td><a href="docs/screenshots/stats.png"><img src="docs/screenshots/stats.png" alt="Usage statistics"></a><br><b>Statistics</b> – who uses it, with which app</td>
<td><a href="docs/screenshots/signature-editor.png"><img src="docs/screenshots/signature-editor.png" alt="Visual signature editor"></a><br><b>Signatures</b> – visual editor, logo, rotating variants</td>
</tr>
</table>

<sub>Demo data: Acme Studio and all names and addresses are made up.</sub>

## Install

### Requirements

PHP 8.2+ with `openssl`, `mbstring`, `json`, `sodium`, `iconv`, and HTTPS. Optional: `curl`, `gd`, `zip`, `dom`. No `ext-imap` needed.

### Steps

1. **Create a subdomain**, e.g. `mail-ai.example.com`, with HTTPS (Let's Encrypt) and PHP 8.2 or newer.
2. **Upload** `any-mail-mcp.zip` from the [latest release](https://github.com/dave2sidefyn/any-mail-mcp-php/releases/latest) and extract it, so that `index.php` sits in the document root. All dependencies are included.
3. **Open the site within one hour.** It checks the server, creates your admin account and helps you add your mailbox: enter address and password, the servers are found automatically.

<details>
<summary>Plesk, nginx, Composer</summary>

- **Plesk:** set the document root to `<subdomain>/any-mail-mcp` and extract the ZIP in `<subdomain>/`. New subdomains can start with PHP off: *Websites & Domains → the subdomain → PHP → "PHP support"*. If you see PHP source code instead of a page, PHP is off.
- **nginx without Apache behind it:** see [docs/nginx.md](docs/nginx.md).
- **Composer:** `composer create-project --no-dev dave2sidefyn/any-mail-mcp-php mail-ai`, then point the document root at the new folder.
- **Command line:** `php bin/amm set-password`, `php bin/amm add-account`, `php bin/amm test <email>`.

</details>

## Connect your AI app

Copy the connector URL from the admin area. It looks like `https://mail-ai.example.com/mcp`.

| App | Where to paste it |
|---|---|
| **Claude** (web, desktop, phone) | Customize → Connectors → + Add → Add custom connector; then it also works on your phone |
| **Claude Code** | `claude mcp add --transport http mail https://mail-ai.example.com/mcp`, then `/mcp` to sign in |
| **ChatGPT** | Plugins → + → Add custom MCP server, with OAuth. Not there? Switch on developer mode under Settings → Apps → Advanced settings |
| **Scripts, n8n** | create an access token under *Connections* and send it as `Authorization: Bearer <token>` |

Then sign in with your any-mail-mcp login. One URL covers all your mailboxes. Colleagues you invite under *People* use the same URL with their own login and see only their mailboxes.

## Tools

The AI sees 19 tools. What it may use depends on the permissions of each mailbox.

| Tool | What it does |
|---|---|
| **Read** | |
| `list_accounts` | Mailboxes you can use, and what is allowed in each |
| `list_folders` | Folders with their role and, on request, unread counts |
| `list_messages` | List or search, in one folder or all of them |
| `read_message` | One e-mail with attachment list and invitation details |
| `get_thread` | The whole conversation, including your own answers |
| `get_attachment` | Text from PDF, Word, Excel and text files; pictures as images |
| **Write** | |
| `save_draft` | New draft or calendar invitation, or a new version of a draft |
| `update_draft` | Change text, subject, recipients or attachments of a draft; the rest stays |
| `reply_message` | Answer in the same conversation, with the original quoted |
| `forward_message` | Forward with attachments |
| `send_draft` | Send a draft exactly as it is |
| `send_message` | Send a new e-mail or calendar invitation right away |
| `list_signatures` | The signatures of a mailbox by name |
| `create_upload_url` | Upload a large attachment (up to 25 MB) before attaching it |
| `respond_invite` | Accept, decline or tentatively accept an invitation |
| `update_invite` | Change or cancel an invitation you sent |
| **Organize** | |
| `set_flags` | Read/unread, flagged, answered |
| `move_messages` | Move or copy, archive, report spam or bring back |
| `delete_messages` | To the trash, or for good after approval |
| `create_folder`, `rename_folder`, `delete_folder` | Manage folders; only empty ones can be deleted |

Replies and forwards are saved as drafts unless you ask to send them. Signatures are added automatically, directly below the text and above the quote, with "Freundliche Grüsse" before them when the text has no closing yet: per mailbox or per person, with logo and rotating variants, and several per mailbox with a name ("answer with the signature geschaeftlich"). Attachments can be up to 25 MB: inline, from an https URL, or uploaded first.

## Mail servers

| | |
|---|---|
| **Self-hosted and web hosting** | Plesk, cPanel, DirectAdmin, ISPConfig, Mailcow, Postfix/Dovecot and any other standard IMAP/SMTP server |
| **Big providers** | Gmail, iCloud, Yahoo, GMX and others with IMAP; most need an app password, and the setup tells you how to get one |

**Outlook.com and Microsoft 365 often do not work:** the app signs in with a password, and Microsoft has switched that off for personal accounts and many companies.

## Security

**Your data stays on your server.** E-mails are not stored; they only pass from your mail server to the AI app you connected. Settings, mail passwords, waiting e-mails and the activity log are encrypted.

- **You decide what the AI may do:** send, move, delete and folders are separate permissions per mailbox. Mailboxes are shared read only, with drafts, or fully.
- **Approvals:** e-mails to new recipients, many e-mails per hour, bulk moves and permanent deletion wait until a person approves them.
- **Protection against hidden instructions:** invisible text is removed before the AI reads an e-mail, and everything a sender wrote is marked as data.
- **Activity log:** everything the AI did, per mailbox and person, for 90 days.
- **Sign-in** with OAuth 2.1; every connection can be ended at any time.

These rules are enforced by the server, whatever the AI is told. Keep the **recovery key** from the admin area in a password manager: without it and the key file, nobody can read the stored settings again.

All details: [docs/security.md](docs/security.md). Report a vulnerability: [SECURITY.md](SECURITY.md).

## Update

Admins see a notice when a new version is out and install it with one click under *Updates*. The download is checked against GitHub's checksum, and the previous version is put back if the new one does not start. Your settings live in a separate folder (`<app>-data` next to the app) and stay untouched. What changed: [CHANGELOG.md](CHANGELOG.md).

**By hand** – for versions up to 1.2.0, without the PHP extension `zip`, or when PHP may not write to the app folder: download the new ZIP and extract it over the old one.

The installation asks GitHub for the latest release once a day. Switch that off under *Updates*, or for a whole server with `ANY_MAIL_MCP_NO_UPDATE_CHECK=1`.

## Troubleshooting

| Problem | Solution |
|---|---|
| You see PHP code instead of a page | PHP is off for this subdomain; switch it on in the hosting panel |
| Setup says "locked" | Delete `admin.php` in the data folder and reload |
| Mailbox: "authentication failed" | Wrong password, or the provider needs an app password |
| Mailbox: "Cannot connect" | Try the server name your host shows in the mail settings; some hosts block port 465/587 |
| Claude says the connector failed | The URL must end with `/mcp`, use HTTPS on the normal port and be reachable from the internet |
| ChatGPT: "Couldn't discover OAuth settings" | The hoster's firewall blocks the user agent `aiohttp`, which ChatGPT uses for its automatic setup. Open *Connections → Set it up by hand*, or ask the hoster to allow it |

More help is in the app itself, under *Help*.

## Development

```sh
composer install
docker run -d --name amm-greenmail -p 3465:3465 -p 3993:3993 \
  -e GREENMAIL_OPTS='-Dgreenmail.setup.test.all -Dgreenmail.hostname=0.0.0.0 -Dgreenmail.users=alice:secret@example.test,bob:secret@example.test -Dgreenmail.users.login=email' \
  greenmail/standalone:2.1.3
vendor/bin/phpunit
```

The tests run against a local GreenMail mail server. Plans: [docs/ROADMAP.md](docs/ROADMAP.md).

## Contributing

Bug reports, ideas and pull requests are welcome – see [CONTRIBUTING.md](CONTRIBUTING.md).

## Help with setup

Prefer not to do it yourself? [sidefyn](https://sidefyn.ch) installs and hosts any-mail-mcp for you and helps you bring Claude into your daily work – write to info@sidefyn.ch.

## License

MIT – made by [sidefyn](https://sidefyn.ch).
