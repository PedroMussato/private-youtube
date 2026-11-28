# My Videos – private YouTube offline library (PHP)

A private, single-owner website that

1. **collects** new videos from the YouTube channels you choose and stores them on the server,
2. **shows** them in a dark, ad-free grid with an overlay player (seeking works, phones work),
3. **cleans up** videos older than the number of days you set.

Everything is managed from the website. The only thing outside the website is **one scheduled script** (cron) that downloads new videos and then deletes old ones.

Stack: PHP 8.1+ (curl, pdo_sqlite, simplexml, mbstring), SQLite, vanilla JS/CSS. No Composer, no external services.

---

## 1. Read this first: can your hosting do it?

Downloading needs two programs next to PHP: **yt-dlp** and (to join picture + sound) **ffmpeg**. Many shared hosting plans do not allow this, limit script time/memory/disk, or YouTube refuses requests from hosting IP ranges.

The site tells you the truth: open **Settings → Scheduled run**. It shows whether `proc_open` is allowed and whether `yt-dlp` and `ffmpeg` were found.

Test on your Hostinger plan before relying on it:

| Check | How |
|---|---|
| Programs can run | Settings page shows "yt-dlp found / ffmpeg found" |
| Time limit | Run it once with **Run now** on the Activity page and read the log |
| Disk | Set a **Disk space limit** in Settings so the account never fills up |

If the plan cannot run yt-dlp, alternatives are a VPS plan, or running the collector at home. The viewer, login and catalogue still work without downloads.

## 2a. Installation with Docker (recommended if you have a VPS or home server)

Everything (PHP/Apache, ffmpeg, yt-dlp, the site and the scheduler) is installed by the image. No SSL is configured inside: put your own reverse proxy in front for HTTPS and let it send `X-Forwarded-Proto: https` (needed for secure cookies).

```
cp .env.example .env        # optional: WEB_PORT, RUN_EVERY_MINUTES, YTDLP_UPDATE_EVERY_HOURS
docker compose up -d --build
```

Open `http://SERVER:8080` and create your account. Two services run from one image:

- `web`: the site.
- `scheduler`: replaces cron. Runs the collect-then-clean script every `RUN_EVERY_MINUTES` (default 60) and updates yt-dlp every `YTDLP_UPDATE_EVERY_HOURS` (default 24). On the Settings page, set "cron interval" to the same number so the "next run" hint is right, and ignore the cron command shown there.

Data (database, downloads, sessions, yt-dlp copy) lives in the `ytlib-data` volume, so rebuilding or updating the image keeps your library. To use a normal folder instead, see the comment in `docker-compose.yml`. Forgotten password: `docker compose exec web php -r 'new PDO("sqlite:/var/www/app/data/library.sqlite")->exec("DELETE FROM users");'`

Update the code: `docker compose up -d --build`. Logs: `docker compose logs -f scheduler`.

## 2b. Installation (Hostinger / shared hosting)

Folder layout. The `app` folder must be **outside** the web root:

```
domains/your-site.com/
├── app/            <- upload the "app" folder here (NOT inside public_html)
└── public_html/    <- upload the CONTENTS of the "public" folder here
```

Steps:

1. In hPanel, pick PHP 8.1 or newer and make sure `curl`, `pdo_sqlite`, `simplexml`, `mbstring` are enabled.
2. Upload `app/` and the contents of `public/` as above (include the hidden `.htaccess` files).
3. Enable HTTPS (free SSL in hPanel). The site redirects HTTP to HTTPS.
4. Put the yt-dlp Linux binary at `app/data/bin/yt-dlp` and `chmod 755` it. Do the same for a static `ffmpeg` build at `app/data/bin/ffmpeg`. (Or set their paths on the Settings page.) Keep yt-dlp updated: replace the file now and then, because YouTube changes often.
5. Open the site. You are taken to **Create your account**. Choose a username and a password (min. 8 characters). You are logged in at once and this page closes for good.
6. Open **Settings**, choose retention days and what to download, add channels.
7. Add the cron job (next section).

If your `app` folder lives somewhere else, set the environment variable `YTLIB_APP_PATH` or edit the path at the top of `public/index.php`.

## 3. The scheduled job

In hPanel → Advanced → Cron Jobs add **one** job, for example every hour:

```
/usr/bin/php /home/USER/domains/your-site.com/app/cron/run.php
```

The exact command and, if your scheduler can only call a URL, the secret URL (`https://your-site.com/cron.php?key=...`) are shown on **Settings → Scheduled run** together with the time of the last run. The key can be regenerated there.

What a run does, in order:

1. Takes the run lock (only one run at a time; a marker older than 3 hours is treated as abandoned).
2. Removes partial files left by a crashed run.
3. **Collect:** for each enabled channel, in list order, reads the public upload list (10 s timeout). A broken channel is logged and skipped. For each video: link found → type allowed → not too old → not already saved → limits (disk, max per run, time budget). Then it downloads video and thumbnail. If the thumbnail fails the video file is removed again. A video that fails 5 times in a row is marked **given up** (retry it from the Activity page).
4. **Clean:** deletes videos older than the retention days (files first, then the records) and prunes old run logs.

Settings changed on the website apply to the next run (they are re-read at the start of the run).

## 4. Daily use

- **Library:** newest first, filter by channel, Short/Video tag, **Delete now**, click a card to play. Close with ×, a click outside, or Esc.
- **Settings:** download rules, channels, account, cron info, **Preview cleanup** (dry run). Lowering the retention days shows how many videos would be deleted and asks you to confirm.
- **Activity:** last run summary, run history with detail lines, failed / given-up videos, **Run now**, current status.

## 5. Forgotten password

There is no e-mail reset. Recovery is manual and keeps your library and settings:

1. Open `app/data/library.sqlite` with any SQLite tool (or run the command below over SSH).
2. Delete the account row: `DELETE FROM users;`
3. Open the site: the **Create your account** page appears again.

```
sqlite3 app/data/library.sqlite "DELETE FROM users;"
```

Without the `sqlite3` program, use this PHP one-liner:

```
php -r 'new PDO("sqlite:app/data/library.sqlite") ->exec("DELETE FROM users");'
```

## 6. Migrating from the old Python app

On **Settings → Import** you can

- paste or upload the old `settings.json` (channels, retention days, Shorts setting),
- paste or upload the old `data.json` catalogue.

To keep already downloaded videos, first copy the old video and thumbnail files into `app/data/storage/`. The importer understands both naming styles (short id for videos, prefixed id for thumbnails) and links each record to the files it finds.

## 7. Security notes

- Everything, including video and thumbnail files, is behind the login. Files are streamed by PHP (HTTP range requests supported) from `app/data/storage`, which the web server cannot reach directly. Only the expected file names are served.
- Passwords are stored with `password_hash`. Failed logins are limited (5 in a row, then 15 minutes per visitor address).
- CSRF token on every state-changing form/action. Sessions are regenerated at login; cookies are `Secure`, `HttpOnly`, `SameSite`.
- All text from YouTube is HTML-escaped. Nothing is passed into scripts unescaped.
- Data, logs, secret key and downloads live in `app/data`, protected twice: outside the web root and with `Require all denied`.
- Search engines are told not to index (robots.txt and `X-Robots-Tag`).

## 8. Files

```
app/cron/run.php          the scheduled script (CLI only)
app/src/                  logic: auth, db, settings, collector, cleaner, importer, media streaming
app/web/                  page code: login/setup, library, settings, activity
app/data/                 database, downloads, sessions, tools (created on first run)
public/index.php          front controller
public/cron.php           optional URL entry for the scheduler (needs the secret key)
public/assets/            style.css, app.js
```

## 9. Notes and limits

- Shorts are recognised by `/shorts/` in the feed link. If the link is a plain watch link and the mode needs to know, the app probes `youtube.com/shorts/<id>`.
- A run started from the browser is launched in the background when the server allows it. Otherwise it is limited to 2 downloads so the web request does not time out.
- The interface language is English.
