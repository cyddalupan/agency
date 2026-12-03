# Deployment notes

## Where production actually runs

`landas.fixitautoservices.com` is served by **Apache** (nginx is installed but inactive) from:

    /var/www/landas-fixit/public

That directory is a **live git checkout**, not a build artefact. Committing does not deploy,
and deploying is not a git operation here — the served tree *is* the working tree. Treat every
file edit in that directory as an immediate production change.

Apache vhosts pointing at this same root:

- `landas.fixitautoservices.com`
- `gulfcsdi.com` (+ `www`)
- `finas.toybits.cloud`
- `gulf.fixitautoservices.com`

## The deploy script points somewhere else

`deploy.sh` has `DEPLOY_PATH=/var/www/agency.classapparelph.com`. That is a **different
application** (own `.env`, own Brevo key, `APP_URL=https://agency.classapparelph.com`), last
commit 2026-07-27, and it is not what serves landas.

Consequence: running `deploy.sh` deploys the wrong app. It also runs that tree's own older
`deploy.sh`, which has none of the cache-permission fix below.

**Decision pending (owner: Cyd):** repoint `DEPLOY_PATH` to `/var/www/landas-fixit`, or build a
separate deploy target and point the vhost at it. Deploying into the webroot is why
"committed" and "live" are the same thing on this box.

## Cache permissions (fixed 2026-11-17, commit 512c182a)

`php artisan optimize:clear|config:cache|route:cache|view:cache` run as root (umask 0022), so any
file-cache prefix dir they create is born `0755`. www-data (umask 0002) then cannot create the
nested subdirs inside it, producing:

    file_put_contents(.../cache/data/da/0f/...): No such file or directory

which surfaces as a 500 on first login.

`deploy.sh` now chmods the prefix level to `2775` after the last root cache write and re-chowns
`storage/framework` to `www-data`. `tests/Feature/DeploymentCacheWritableTest.php` asserts the
base dir and every prefix dir are group-writable and not root-owned. Do not weaken that test to
get a green run; the check is a legitimate preflight.

## Email — Brevo (configured 2026-11-17)

`config/mail.php` ships a `brevo` mailer using `symfony/brevo-mailer`. Production `.env` sets:

    MAIL_MAILER=brevo
    BREVO_API_KEY=<transactional API key from the Brevo account>
    MAIL_FROM_ADDRESS=cydmdalupan@gmail.com   # temporary - see below
    MAIL_FROM_NAME="${APP_NAME}"

Before this, mail was configured as `smtp` / `mailpit:1025`, and **nothing listens on 1025 on
this host**. Every password reset would have failed.

### Outstanding: authenticate the sending domain

The Brevo account has **0 authenticated domains**. Its only validated sender is
`cydmdalupan@gmail.com`, which is why that is the from-address. Password resets therefore send
from a personal Gmail address, which is deliverability-hostile and looks wrong to recipients.

To send from `noreply@gulfcsdi.com`:

1. Add `gulfcsdi.com` as a sender domain in Brevo.
2. Add the DKIM + SPF DNS records Brevo provides.
3. Verify the domain in Brevo.
4. Set `MAIL_FROM_ADDRESS=noreply@gulfcsdi.com` and re-clear config.

Verify a send actually delivered — do not trust a successful `send()` call alone. Brevo accepts
the request and then rejects it asynchronously. Check:

    GET https://api.brevo.com/v3/smtp/statistics/events?limit=10

A rejected sender appears as `error` with *"Sending has been rejected because the sender you
used ... is not valid"*. That is how the first attempt at this was caught.

### Note on `.env`

`.env` is gitignored and has **never** been in this repo's history. Keep it that way. Any
`BREVO_API_KEY` belongs in the server's `.env`, not in a committed file.

## Known repo hazards

- **Uncommitted work is load-bearing.** On 2026-11-17 a clean checkout of `master` 500'd on
  every authenticated route, because four things referenced by committed code existed only in
  the working tree (`module.access` middleware alias, `Agent::creator()`, two Blade views).
  If you edit a file that a route or config depends on, commit it the same day.
- **Do not use `git stash` for work that matters.** A stashed fix is invisible on the served
  tree and one stray `git stash pop` from being clobbered.
- **`APP_DEBUG=true` in production.** Stack traces are exposed on every error page. Should be
  `false`.
