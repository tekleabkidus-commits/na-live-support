# Putting Na Live Support on a real server

This guide is for the owner. You do not need to be a programmer. Do the steps in order and
compare what you see with "You should see".

**Never paste a password, a token or a key into a chat, an email or a screenshot.** You type
them only on the server or in the platform itself. Nobody needs them to help you.

> **Not ready to launch yet.** Two programs are still missing from the main version: the one that
> sends replies to customers (`lanes`) and the one that sends live updates to the screens. You can
> install and test, but no customer would get an answer. `sudo na doctor` says `LAUNCH BLOCKED`
> until both are there.

---

## 1. What to buy

| What | Details |
|---|---|
| **A server** | Ubuntu 24.04 LTS, x86-64 (not ARM), 4 or more CPU cores, **16 GB memory**, **160 GB disk**, one fixed IPv4 address. Use it only for this platform. |
| **A domain name** | For example `yourcompany.com`. |
| **Email sending** | An account at an email provider that gives you a server name, a user name and a password ("SMTP"). It must use port 587 or 465. |
| **Backup storage** | "S3-compatible" storage at a **different company** than the server. Create one empty private bucket and an access key for it. If they offer "object lock", ask them how to turn it on. |
| **AI key** | From Addis AI. You can add it later. Without it the AI passes every chat to your staff. |
| **Telegram bot** | Made in Telegram with **@BotFather**. Keep the token private. |

In the server company's own firewall, allow incoming ports **22, 80 and 443** and nothing else.

## 2. DNS records

At the company where you bought the domain, add two records. Use your server's IPv4 address.

| Type | Name | Value |
|---|---|---|
| A | `support` | your server's IPv4 address |
| A | `media.support` | the same address |

- Do **not** add an AAAA record for these names.
- If you use Cloudflare, set both to "DNS only" (grey cloud).
- Use a sub-name like `support.yourcompany.com`, not `yourcompany.com` itself. The platform tells
  browsers to use only secure connections for its address and everything under it.

Wait about 30 minutes, then check from your computer:

```
ping support.yourcompany.com
```

**You should see** your server's address in the answer.

## 3. Install

Connect to the server (your server company shows you how), then paste these lines one at a time:

```
sudo apt-get update && sudo apt-get install -y git
```
```
sudo git clone https://github.com/tekleabkidus-commits/na-live-support.git /opt/na-live-support
```
```
sudo /opt/na-live-support/docker/prod/na install
```

It asks questions. Type the answer and press Enter. Passwords and keys stay **invisible** while you
type: that is normal.

| Question | Where the answer comes from |
|---|---|
| Web address of the platform | `support.yourcompany.com` |
| Web address for customer photos and files | press Enter |
| Your email | for certificate warnings |
| Mail server name, port, user name, **password** | your email provider |
| Emails are sent from | for example `support@yourcompany.com` |
| **Addis AI key** | Addis AI, or press Enter to skip |
| Storage address, bucket, **access key, secret key** | your backup storage company |

The first installation takes 20 to 40 minutes. **You should see**, near the end:

```
==> Backup
    database: … tables, …
    encrypted copy on this server: done
    encrypted copy off the server: done
```

then a list of checks. Some lines say `FAIL` at this point: the backup key (next step) and
`LAUNCH BLOCKED` (see the box at the top). `telegram bots` says `WARN … no bot connected yet`.

If it stops with a red `STOPPED:` line, read that line. It says what to fix. If it stopped before
"Installed", you can run the same command again; it keeps your answers and passwords.

## 4. Save the backup key. Do this now.

```
sudo na show-backup-key
```

Write the key on paper or in a password manager on your phone. **Without this key nobody can open
the backups, and the platform cannot be recovered if the server is lost.** Then type its last 6
characters to confirm. **You should see** `Thank you. Saved.`

Also keep, in the same safe place: the storage address, bucket name, access key and secret key.

## 5. Prove the backup works

```
sudo na restore-test
```

It builds a second private copy from the off-server backup, compares it, and removes it. The real
platform is not touched. **You should see:**

```
    empty database: 0 tables
    database: … tables, … rows — every count matches the backup
==> RESTORE TEST PASSED
```

Do this again every month.

## 6. Create your company and the first admin

> This command is in pull request #2. It works only after that is merged and installed.

```
sudo na artisan tenant:create --name="Your Company" --admin-name="Your Name" --admin-email="you@yourcompany.com"
```

The admin gets an email with a link to choose a password. If no email arrives, run `sudo na doctor`
and check the mail settings with `sudo na configure`.

## 7. Connect the Telegram bot

You type the bot token **in the platform, not on the server**:

1. Open `https://support.yourcompany.com` and sign in.
2. Open `https://support.yourcompany.com/admin/telegram` and add the bot. Paste the token there.
3. Run `sudo na doctor`. **You should see** `[ OK ] telegram @yourbot   webhook correct`.
4. Send the bot a message from your own phone, answer it from the inbox, and check that the answer
   arrives in Telegram. **Do not invite customers before this works.**

## 8. Every day: the doctor

```
sudo na doctor
```

It checks every program, the queues, the certificate, Telegram, the disk and the age of the last
backup. The last line is `RESULT: ALL GOOD` or `RESULT: NOT READY`. Nothing warns you by itself
yet, so run it every morning.

| It says | Do this |
|---|---|
| a program is `not running` or `unhealthy` | `sudo na restart`, wait 5 minutes, run the doctor again |
| `certificate … has no valid certificate` | check the two DNS records and that ports 80 and 443 are open |
| `disk … 80% full` or more | ask the server company for a bigger disk |
| `last backup` or `off-server copy` is old | `sudo na backup` and read what it says |
| `off-server copy … not set up` | `sudo na configure`, then `sudo na backup` |
| `LAUNCH BLOCKED` | this version cannot serve customers yet |

To see what a program writes: `sudo na logs app` (stop with Ctrl+C). Read it before you share it: it
can contain customer details.

## 9. Install a new version

```
sudo na update
```

It makes a backup, builds the new version, updates the database, switches, and checks. People see a
short pause. Telegram keeps new messages and sends them again. If the new version is not healthy,
the old one comes back by itself. If you do not like the new version: `sudo na rollback`.

## 10. Change a setting, a password or the AI key

```
sudo na configure
```
```
sudo na restart
```

Press Enter at every question you do not want to change.

## 11. If something terrible happens

**The data is wrong, the server is fine.** This goes back to the last backup:

```
sudo na restore
```

It asks you to type `RESTORE`. Everything after that backup disappears from the screens. The
current database is kept aside on the server.

**The server is lost.** Buy a new one, point the two DNS records at it, then:

```
sudo apt-get update && sudo apt-get install -y git
```
```
sudo git clone https://github.com/tekleabkidus-commits/na-live-support.git /opt/na-live-support
```
```
sudo /opt/na-live-support/docker/prod/na restore --from-offsite
```

It asks for the backup key and the four storage answers from step 4.

**How much can be lost:** backups run once a night (03:30 in Addis Ababa). In the worst case, one
full day of messages.

## 12. What only your real server can prove

The automatic test installs everything on a test machine with a test certificate. It cannot prove:

- that Let's Encrypt gives your real domain a certificate, and renews it after about 60 days;
- that Telegram delivers to and from your real bot;
- that your email provider accepts the mail and it does not land in spam;
- that the AI answers well with your real key;
- that your backup storage company accepts the copies;
- that everything starts again after the server restarts (try it: `sudo reboot`, wait 10 minutes, `sudo na doctor`);
- how fast it feels from Ethiopia, and how many chats at the same time this server can carry.
