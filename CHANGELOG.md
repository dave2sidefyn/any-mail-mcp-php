# Changelog

What changed for people who use or run any-mail-mcp. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versions: [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.6.0] - 2026-12-23

### Added
- Large attachments: up to 25 MB (was 15 MB). Files can come from a public https URL, which the server downloads itself (`url`), or be sent with one PUT request to an upload URL from the new tool `create_upload_url` (`attachment_id`). Inline base64 and re-attaching with `uid` and `section` work as before.
- Several signatures per mailbox, each with a name (e.g. `geschaeftlich`, `duell`): the owner sets them up in the admin area, the AI picks one with `signature: "<name>"` (or `false` for none) and lists them with the new tool `list_signatures`.
- A closing such as "Freundliche Grüsse" is put before the signature unless the text already ends with one; each signature can have its own closing or none. The signature always sits directly below the own text, above the quoted e-mail.
- `update_draft` changes only what is given in a draft – text, subject, recipients, attachments or signature – and keeps the rest, including the quoted original and the attachments. The old draft is deleted.
- `reply_message` and `forward_message` take `replace_draft_uid`, so a reply written again replaces its earlier draft.

### Fixed
- Umlauts in e-mails whose parts use different character sets (Outlook: text in UTF-8, HTML in ISO-8859-1) came out garbled ("GrÃ¼sse") in the text and in quotes. Each part is now decoded by its own charset; a missing or wrong charset is read as UTF-8 first, then as Windows-1252. Text that clearly went through a wrong charset once too often is repaired, and when the HTML version is broken but the text version is fine, the text version is used.
- Unknown character sets in e-mails no longer stop `read_message` with an internal error.

### Changed
- Signatures in HTML e-mails are marked (`amm-signature`), so later changes to a draft find them again.

## [1.5.0] - 2026-12-20

### Added
- Messages can be copied to another folder, not only moved (`copy` in `move_messages`).

### Changed
- Tool descriptions explain better how parameters work together, what comes back and what cannot be undone.

## [1.4.1] - 2026-12-20

### Security
- Updated the bundled library `symfony/mime` to 7.4.27, which fixes five reported vulnerabilities (CVE-2026-149604 to CVE-2026-149608). any-mail-mcp builds its e-mails itself and does not use the affected code.

## [1.4.0] - 2026-12-20

### Added
- Search across the whole mailbox: `list_messages` with `all_folders` covers every folder except Trash and Spam, and each result says which folder it is in.
- Calendar invitations: `save_draft` and `send_message` accept an `event` (time, time zone, place). Recipients can accept or decline in their mail app. `update_invite` changes or cancels an invitation sent this way, for everyone invited.

### Changed
- All tools and parameters tell the AI more precisely what they do, when to use another tool instead, and what they return. `save_draft` now names `to` as required, which it always was.
- `list_folders` marks the spam folder even when the server does not.

### Fixed
- Creating a folder that exists already, or renaming to such a name, gives a clear message instead of "Internal error".

## [1.3.0] - 2026-12-20

### Added
- Admins install updates with one click (*Updates* in the admin area, [#3](https://github.com/dave2sidefyn/any-mail-mcp-php/issues/3)): the download is checked against GitHub's checksum, and the previous version is put back when the new one does not start. Needs the PHP extension `zip` and write access to the app folder. The update to 1.3.0 itself is still done by hand.

## [1.2.0] - 2026-12-20

### Changed
- Replies quote the original by default, in the form mail apps collapse ("On … wrote:"). When the AI sets `to`, `cc` or `bcc` itself, the original is quoted only on request, so a conversation does not reach new people by accident.
- The AI is told to answer e-mails with `reply_message`, so answers stay in their conversation.

### Fixed
- An edited reply draft (`save_draft` with `replace_uid`) stays in its conversation.
- Replies written only in HTML have their text in the plain-text version too.
- About 1 in 300 people could not sign in or accept their invitation, because their internal id had only digits. Existing accounts work again after the update.

## [1.1.0] - 2026-12-19

### Added
- Mailbox owners: only they open a mailbox's settings, decide who may use it, and see its activity, approvals and statistics. Existing mailboxes are owned by the admins at the time of the update.
- Share a mailbox *read only*, with *read and drafts*, or in *full*.
- People who are not admins may add mailboxes of their own, up to a limit per person (off by default, *People → Own mailboxes*).
- Recovery key for the case that `secret.key.php` is lost. Save it in a password manager after the update.
- Command line: `bin/amm recovery-key`, `restore-key` and `export-config`.

### Changed
- Admins see that other people's mailboxes exist, not their content.
- People who are not admins share a mailbox by typing a login instead of picking from a list of everyone.

### Fixed
- An approved e-mail is sent only if the person who asked may still send.

### Security
- Settings, approvals, activity log and known recipients are stored encrypted.
- Changing a mail server needs the mailbox password again, so a stored password cannot be redirected.
- Using a password reset link pauses that person's mailboxes until an owner gives access back.
- Mailboxes added by people who are not admins may only connect to public addresses.

## [1.0.2] - 2026-12-16

### Fixed
- Folder names like `Sent` or `Drafts` find the right folder on servers that name them differently ([#1](https://github.com/dave2sidefyn/any-mail-mcp-php/issues/1)).
- Error messages for numbers out of range name the allowed range ([#2](https://github.com/dave2sidefyn/any-mail-mcp-php/issues/2)).

## [1.0.1] - 2026-12-13

### Added
- Set up ChatGPT by hand when a hoster's firewall blocks its automatic setup (*Connections → Set it up by hand*).

## [1.0.0] - 2026-12-13

### Added
- Notice in the admin area when a new release is out (can be switched off), and an *Updating* section in the guide.
- Version number in the footer.

## [0.5.0] - 2026-12-13

First public release.

### Added
- 18 mail tools for Claude and ChatGPT over IMAP/SMTP: read, search, conversations, attachments, drafts, send, reply, forward, flags, folders and calendar invitations.
- Setup wizard that finds the mail servers by itself, and an admin area for mailboxes, people, connections, activity and statistics.
- Teams: own login per person, invitation links, personal signatures.
- Signature editor with logo and rotating variants.
- Protection against hidden instructions in e-mails: approvals for new recipients, limits, and only visible text reaches the AI.

[Unreleased]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v1.6.0...HEAD
[1.6.0]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v1.4.1...v1.5.0
[1.4.1]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v1.0.2...v1.1.0
[1.0.2]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/dave2sidefyn/any-mail-mcp-php/compare/v0.5.0...v1.0.0
[0.5.0]: https://github.com/dave2sidefyn/any-mail-mcp-php/releases/tag/v0.5.0
