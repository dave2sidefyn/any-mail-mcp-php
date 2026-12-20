# Security in detail

How any-mail-mcp protects mailboxes. To report a vulnerability see [SECURITY.md](../SECURITY.md).

**Your data stays on your server.** E-mails are not stored – any-mail-mcp passes them between your mail server and the AI. What it does keep is encrypted with libsodium, with the key in its own file (`secret.key.php`): the settings with people, logins and mailboxes, mail passwords, e-mails waiting for approval (until they are sent or discarded, 7 days at most), the activity log (subjects and recipients, 90 days) and the addresses each mailbox wrote to. A leaked data file, or a backup without the key file, reveals none of it. As with any self-hosted software, whoever administers the server – you or your hosting provider, who also runs your mailboxes – has technical access.

**Keep the recovery key.** The admin area asks an admin to save the recovery key (the same key, written as 52 letters and digits) in a password manager. If `secret.key.php` is ever lost, the site asks for it and everything is back; without either, nobody can read the data – a fresh installation is the only way forward. There is deliberately no reset by e-mail: the server would have to keep the key where it could send it. Server backups should include the data folder; keep the recovery key apart from them.

- Apps connect with OAuth 2.1 (PKCE S256, rotating refresh tokens); only Claude, ChatGPT and localhost may register. Tokens are stored hashed.
- Each person signs in with their own login; Claude only ever sees that person's mailboxes. Removing a person or changing a password signs out all their apps.
- Mailboxes have owners. Only they open a mailbox's settings, give access, and see its activity log, statistics and held-back e-mails; being admin of the installation is not enough.
- A changed IMAP/SMTP server needs the mailbox password typed again, so a stored password cannot be redirected to another server.
- A password reset link comes from an admin, so using one pauses that person's mailboxes (and their activity and approvals) until an owner gives access back – an admin cannot get in by resetting someone's password.
- When people who are not admins may add mailboxes (off by default, *People → Own mailboxes*), their mail servers and autoconfig lookups must resolve to public addresses, so nobody can probe the server's own network. Adding is limited per person (number of mailboxes, 10 attempts per hour), and so are look-ups of people when sharing.
- Login passwords use `password_hash`.
- Failed sign-ins are limited per address (5 / 15 min) and per login (20 / 15 min) – no global lock anyone could trigger.
- Admin pages: CSRF tokens, HttpOnly + SameSite=Strict cookies (signed out after 8 h idle, 7 days at most), no JavaScript, strict CSP, HSTS, no framing.
- The data folder moves outside the web root by itself (`<app>-data` next to the app) whenever the hosting allows it; otherwise it stays protected by `.htaccess` and PHP guards, and admins see a hint.
- The site address is pinned on the first admin sign-in, so links never depend on the request's Host header.
- Protection against hidden instructions in e-mails (prompt injection), enforced by the server:
  - **Approvals:** e-mails to recipients the mailbox never wrote to wait until a person clicks "Send" (per mailbox: new recipients / always / never; trusted addresses and domains). The approved e-mail is sent exactly as shown, and only if the person who asked may still send.
  - **Limits:** more than N e-mails per hour, moving or deleting many messages at once, and permanent deletion wait for approval.
  - **Only what a reader sees:** hidden HTML (display:none, tiny or white text, off-screen), a differing plain-text version and invisible Unicode characters are removed before the AI reads an e-mail; the AI gets a warning when something was hidden.
  - **Marked content:** e-mail and attachment text reaches the AI between random markers that a sender cannot fake, labelled as data, not instructions.
