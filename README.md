<p align="center">
  <img src="docs/logo.jpg" width="400" alt="Grizzly Music Archive">
</p>

# 🐻 Grizzly Music Archive

![GitHub release](https://img.shields.io/github/v/release/recycledesign9/grizzly-music-archive?display_name=tag)
![License](https://img.shields.io/github/license/recycledesign9/grizzly-music-archive)
![Docker](https://img.shields.io/badge/docker-compose-blue)
![PHP](https://img.shields.io/badge/PHP-8.3.37-777bb4)
![MySQL](https://img.shields.io/badge/MySQL-8.0-4479A1)
![Self-hosted](https://img.shields.io/badge/self--hosted-ready-success)

> A self-hosted web application for cataloguing and listening to your personal vinyl, CD, cassette and digital collection.
> **Docker stack:** PHP + Apache and MySQL 8.0.46 (Debian variant). Bootstrap 5 · Vanilla JS. No separate frontend build step. Legacy PHP 7.4 deployments are not security-supported.

---

## ✨ Features

**Catalogue**

- Add, edit and delete albums; artists, genres and labels are created from the album form
- Shared genre normalization for manual entry, metadata suggestions and automatic scanning, reusing equivalent genre names
- Cover art and tracklist from MusicBrainz and Cover Art Archive, with Deezer and Discogs as fallbacks, or manual entry
- Album suggestions from ListenBrainz similar artists, with no API key required
- Advanced search by artist, title, format, genre, year and label
- Archive in list or grid view, with the same sorting in both
- Artist page with biography, photo, and a single list that combines the official discography with the albums in your archive
- Collection overview with recent arrivals, collection-aware suggestions, playlists, shelf picks, genres, format composition and listening statistics

**Listening**

- Sticky audio player for MP3 and FLAC: single-row layout, repeat (queue or track), remaining time, minute ruler and an editable play queue
- Separate Queue and History tabs, with independent scrolling and counts; previous tracks are shown separately from upcoming tracks
- Confirmation before replacing a playlist, Instant Mix or customised queue with playable tracks still remaining
- Individual tracks from album tracklists and listening history can play next or be added to the end of the queue; redundant placement choices are skipped
- **Instant Mix**: pick genres, a period and a number of tracks, and Grizzly builds a varied mix from the files in your archive, with play-history weighting, recent-mix memory, artist rotation and an optional discover priority; ready to play and optionally saved as a playlist
- Playlists with drag-and-drop ordering
- Download playlists as streamed ZIP archives (including ZIP64 for archives larger than 4 GB), with MP3/FLAC files in playlist order and an M3U8 playlist; no temporary archive or additional PHP ZIP extension required
- Persistent listening history of the latest 300 distinct tracks, grouped by date with local listening times when available; replay a track immediately without rewinding the active queue, or add it to the queue
- Persistent play counts for local audio: a play is counted after half the track duration or four minutes of actual playback, whichever comes first
- Tracklists can display duration or play counts, with a saved preference
- Listening statistics on the collection overview: total plays, distinct tracks and artists, and the most listened-to artists and tracks
- YouTube lookup for tracks, with in-page preview

**Audio library**

- Upload MP3/FLAC files, one track at a time or in bulk with automatic track matching
- Automatic library scan: Grizzly watches a folder chosen in Settings and imports albums in the background
- Scanned files are indexed in place and never copied, moved or deleted
- Folders can be excluded from the scan (for example a downloads-in-progress folder)
- The watched folder can be changed later: Grizzly verifies the indexed files in the new location and updates their paths

**Other**

- Dark and light mode
- Archive export and import (portable archives do not include listening history or play counts; use a full database backup to preserve them)
- External API credentials configurable from Settings, with environment variables as fallback

---

## 🚀 Quick Start with Docker

### Prerequisites

- [Docker](https://docs.docker.com/get-docker/) and [Docker Compose](https://docs.docker.com/compose/install/)
- Port `8080` (or your chosen `APP_PORT`) available
- A compatible platform for the selected database image; the `mysql:8.0.46-debian` tag was verified on `linux/amd64`. Check image availability before deploying on ARM systems such as Raspberry Pi.

### 1. Clone the repository

```bash
git clone https://github.com/recycledesign9/grizzly-music-archive.git
cd grizzly-music-archive
```

### 2. Configure the environment

```bash
cp .env.example .env
```

Configure the address and port, and **replace the example `DB_PASS` and `DB_ROOT_PASS` credentials with unique strong passwords before the first start**:

```dotenv
BASE_URL=http://localhost:8080
APP_PORT=8080
```

If the app is reachable from more than one address (localhost, a LAN IP, a local hostname, a reverse proxy domain), list them in `ALLOWED_HOSTS`:

| Scenario                              | `BASE_URL`                     | `APP_PORT` | `ALLOWED_HOSTS`                                          |
| ------------------------------------- | ------------------------------ | ---------: | -------------------------------------------------------- |
| Local machine (Mac / Windows / Linux) | `http://localhost:8080`        |     `8080` | `localhost,localhost:8080,127.0.0.1,127.0.0.1:8080`      |
| Home or LAN server (IP address)       | `http://192.168.1.x:8080`      |     `8080` | `192.168.1.x:8080`                                       |
| Server with domain name               | `https://music.yourdomain.com` |     `8080` | `music.yourdomain.com`                                   |
| Reverse proxy + local access          | `https://music.yourdomain.com` |     `8080` | `music.yourdomain.com,192.168.1.x:8080,music.local:8080` |

- **`BASE_URL`**: canonical URL of the application, with no trailing slash. It is used when the request host is not in `ALLOWED_HOSTS`.
- **`APP_PORT`**: port exposed on the host. Change it if `8080` is already in use.
- **`ALLOWED_HOSTS`**: comma-separated hostnames or `host:port` pairs allowed to serve the app.

Keep installation-specific environment values in `.env` rather than changing `docker-compose.yml`. Behind a reverse proxy such as Nginx Proxy Manager, SSL normally terminates at the proxy and the container keeps running over HTTP.

> ⚠️ **Access control notice**
> Grizzly is designed for **personal use inside your own network**. It has **no built-in authentication**: anyone who can reach the URL can add, edit and delete albums, upload files and consume your external API quota.
> If the app is reachable from the internet, protect it at the proxy or network level, for example with **Basic Authentication / Access Lists in Nginx Proxy Manager**, an IP allow-list, or a VPN (WireGuard, Tailscale).

### 3. Start

```bash
docker compose up -d --build
```

Docker builds the PHP/Apache image, starts **MySQL 8.0.46 (Debian image)** and the background scan worker, imports the schema and demo data **only when the database volume is new**, and serves the app at `BASE_URL`. Both `app` and `worker` use the same PHP image. Use `--build` the first time; afterwards `docker compose up -d` is enough. For an existing installation, read the upgrade precautions below before running Compose.

> The **first startup** can take several minutes while images are downloaded and built. Later starts are much faster.

### 4. Open the app

Open the `BASE_URL` you set in `.env`, for example `http://localhost:8080`. The archive starts with 12 demo albums (Beatles, Pink Floyd, Radiohead, Nirvana…).

To start **completely empty**, comment out the seed line in `docker-compose.yml` before the first start:

```yaml
# - ./docker/db/02_seed.sql:/docker-entrypoint-initdb.d/02_seed.sql:ro
```

**Never use `docker compose down -v` on an installation with real archive data.** It deletes all Compose named volumes, including the database and managed uploads. Existing installations must preserve their volumes and follow the upgrade procedure below.

### Stop / restart

```bash
docker compose down        # stop (data is preserved in volumes)
docker compose up -d       # start again
```

---

## 📂 Automatic scan

The folder to scan is configured **only from Grizzly**, under **Settings → Automatic scan**. No music-library path goes in `.env`.

1. Enter the **real absolute path on the host**, for example `/mnt/media/music`. Do not enter `/hostfs/...`: Grizzly maps the host path internally to `/hostfs` in Docker.
2. Turn on **Enable automatic scan**.

The worker picks up the change by itself, with no restart. Albums are imported once their folder has stopped changing, so files that are still downloading are not imported half-way.

- **Index in place**: scanned MP3/FLAC files stay in your library; Grizzly stores their path and streams them. Deleting a scanned album from Grizzly never deletes the original files.
- **Excluded folders**: subfolders listed in Settings (for example a downloader's temporary folder) are skipped together with everything inside them.
- **Changing the watched folder**: after saving a new folder, the worker checks that the albums already in the archive are in the new location and updates their paths. Settings shows the progress; until it finishes, playback keeps using the previous folder.

To follow the worker:

```bash
docker compose logs -f worker
```

---

## ⬆️ Upgrading an existing installation

The `Dockerfile` pins the PHP/Apache base image by digest. `app` and `worker` share this image; the database is a separate service. **PHP updates never require a MySQL major-version upgrade.** Check [supported PHP versions](https://www.php.net/supported-versions.php) and update the pinned digest when security fixes are released.

**Protect your existing installation:** keep `.env`, Compose overrides, database volumes, uploads, backups and host music directories. Before updating, confirm the effective database image and back up your data. If your installation runs an older MySQL major version, preserve that image with a local override; never start a different MySQL major version against the same data volume.

```bash
docker compose config -q
docker compose config | grep -E 'image: (mysql:|grizzly-music-archive:)'
docker compose exec -T db sh -c 'mysql --version'
```

Back up the running installation **outside the build context**:

```bash
umask 077
mkdir -p ../grizzly-backups && chmod 700 ../grizzly-backups
docker compose exec -T db sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines --triggers "$MYSQL_DATABASE"' > "../grizzly-backups/grizzly-db-$(date +%Y%m%d-%H%M%S).sql"
docker compose exec -T app tar -C /var/www/html/public -cf - uploads > "../grizzly-backups/grizzly-uploads-$(date +%Y%m%d-%H%M%S).tar"
```

Check that backups are nonempty and readable. External music indexed in place is **not** included in the uploads backup; retain a separate backup of your music library.

Read the release notes before updating. Database migrations, if required, must be run separately and **only** on existing databases; fresh installations already load `docker/db/01_schema.sql`.

**Version 0.7.1 requires a database migration when upgrading from 0.7.0 or any supported earlier version.** The new `instant_mix_tracks` table records recent Instant Mix suggestions and starts empty on upgrade. Existing listening history and play counts are retained.

For existing installations (0.4.0 through 0.7.0, as listed in the migration header), apply the current cumulative migration `docker/db/migrations/grizzly_0.7.1_migration.sql`. It includes the earlier schema upgrade steps and can be rerun without resetting existing mix history. Earlier migration files remain available in their release tags and do not need to be applied separately. Fresh installations already include the new table. Never import `01_schema.sql` over an existing database. Existing genre assignments are not bulk-normalized by the new migration.

```bash
# Stop only the app and worker; leave MySQL running.
docker compose stop app worker
git pull --ff-only
```

**For existing databases upgrading to 0.7.1** (skip for a fresh database):

```bash
docker compose exec -T db sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' < docker/db/migrations/grizzly_0.7.1_migration.sql
```

If a migration was required, proceed only after it completed successfully and its verification reports `instant_mix_tracks_table_of_1 = 1`. Rebuild the shared image and recreate the application services without recreating MySQL:

```bash
docker compose build app
docker compose up -d --no-deps --force-recreate app worker
docker compose ps
docker compose exec -T app php -v
docker compose exec -T worker php -v
docker compose exec -T app php -i | grep session.upload_progress.enabled
```

Verify the dashboard, album editing, MP3/FLAC playback, queue controls, listening history, Instant Mix (including discover priority) and automatic scanner. Check that equivalent genre names reuse an existing genre. `session.upload_progress.enabled` should be `Off`. **Never run `docker compose down -v`** on an installation containing real data, and do not remove or replace database volumes during a PHP update.

---

## 🔑 API Keys (optional)

**No API key is required for the core metadata lookup.** MusicBrainz supplies album metadata and tracklists; Cover Art Archive supplies cover images. Add an album and press **Cerca nelle fonti** to look up the available details.

| Feature               | Service             | Variable          | Notes                                                                        |
| --------------------- | ------------------- | ----------------- | ---------------------------------------------------------------------------- |
| Cover art + tracklist | **MusicBrainz**     | none              | ✅ Works out of the box                                                       |
| Tracklist + durations | **Deezer**          | none              | ✅ Works out of the box, fallback when MusicBrainz has no tracklist or durations |
| Artist biographies    | **Wikipedia / Wikidata** | none         | ✅ Works out of the box                                                       |
| Similar artists       | **ListenBrainz**    | none              | ✅ Works out of the box, used for suggestions from your archive               |
| Albums outside the archive | ListenBrainz   | `LISTENBRAINZ_TOKEN` | Optional user token: adds suggestions of albums you don't own. [Get a token](https://listenbrainz.org/settings/) |
| Cover art             | Discogs             | `DISCOGS_TOKEN`   | Optional fallback. [Get a token](https://www.discogs.com/settings/developers) |
| YouTube integration   | YouTube Data API v3 | `YOUTUBE_API_KEY` | Required for YouTube search and preview. [Get a key](https://console.cloud.google.com) |

Keys can be saved from **Settings → External services**, with no restart. A key saved there takes precedence over the environment variable; removing it from Settings falls back to `.env`. Saved keys are never shown back in full.

If you edit `.env` directly, recreate the application containers:

```bash
docker compose up -d --no-deps app worker
```

### YouTube embed on LAN servers

When the app is opened through a raw private IP (for example `http://192.168.1.x:8082`), YouTube may refuse some embeds with "Video unavailable". Map a local hostname to the server IP in the `hosts` file of every device that uses the app (`/etc/hosts` on macOS and Linux, `C:\Windows\System32\drivers\etc\hosts` on Windows):

```text
192.168.1.x    grizzly.local
```

Then use that hostname in `.env` and restart the containers:

```dotenv
BASE_URL=http://grizzly.local:8082
APP_PORT=8082
ALLOWED_HOSTS=grizzly.local,grizzly.local:8082,192.168.1.x:8082
```

---

## 🛠 Local Development (without Docker)

Requirements (legacy non-Docker development): PHP 7.4+ at application level, MySQL 5.7+ or MariaDB 10.6+, Apache with `mod_rewrite`. **PHP 7.4 is end-of-life and is not recommended for an exposed or production installation**; use a supported, patched PHP runtime instead. The Docker runtime is specified in `Dockerfile`.

```bash
# 1. Import the database
mysql -u root -p -e "CREATE DATABASE grizzly_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p grizzly_db < docker/db/01_schema.sql
mysql -u root -p grizzly_db < docker/db/02_seed.sql

# 2. Configure the environment
cp .env.example .env
# Edit .env:
#   DB_HOST=localhost
#   DB_PORT=3306   (8889 for MAMP)
#   BASE_URL=http://localhost:8888/grizzly-music-archive   (adjust to your setup)
#   ALLOWED_HOSTS=localhost,localhost:8888

# 3. Point the Apache DocumentRoot to the project folder
# 4. Enable mod_rewrite and AllowOverride All
```

The **automatic scan** needs no extra setup without Docker. When scanning is enabled in Settings, Grizzly starts the background worker itself and shows its status in the **Worker** row. The worker keeps running when the browser is closed, stops when scanning is disabled or the database is unreachable, and is started again by the first page served after the server comes back. Nothing is registered in the operating system.

This requires macOS or Linux, a PHP 7.4+ command-line binary with `pdo_mysql` and `openssl` (MAMP and standard Linux packages include one), and a `storage/` folder writable by the web server. Logs are written to `storage/logs/media-scan-worker.log`. On Windows, Settings shows the command to start the worker manually.

To manage the worker with your own service (systemd, launchd), set `GRIZZLY_WORKER_AUTOSTART=0` in `.env` and run `php media-scan-worker.php`. Only one worker per installation runs at a time.

---

## 📁 Project Structure

```text
grizzly-music-archive/
├── docker/
│   ├── apache/vhost.conf        < Apache virtual host
│   └── db/
│       ├── 01_schema.sql        < Current database structure for fresh installs
│       ├── 02_seed.sql          < Demo data
│       └── migrations/          < Current cumulative database upgrade migration
├── app/
│   ├── controllers/             < Album, Artist, Playlist, Mix, Settings, Media…
│   ├── models/                  < Album, Artist, Track…
│   ├── services/                < Metadata, scanner pipeline, Instant Mix, path resolution…
│   └── lib/getid3/              < Audio tag reader
├── config/                      < config.php (env-driven), database.php (PDO)
├── views/                       < PHP templates
├── public/                      < css, js, img, uploads (covers and audio, gitignored)
├── api/                         < Lightweight endpoints (YouTube)
├── docs/                        < Logo and project images
├── media-scan-worker.php        < Background scanner
├── storage/                     < Worker state and logs, created at runtime (gitignored)
├── Dockerfile
├── docker-compose.yml
└── .env.example                 < Template, copy to .env
```

---

## 🗄 Database Schema

| Table                 | Description                                                     |
| --------------------- | --------------------------------------------------------------- |
| `artists`             | Artists and bands, with MusicBrainz/Deezer identity and bio/image cache |
| `artist_discography`  | Official discography cached from MusicBrainz                    |
| `albums`              | Album metadata (title, year, condition, cover, release and release-group MBID) |
| `album_formats`       | Formats owned for each album, with manual/scanner provenance    |
| `formats`             | Vinile / CD / Musicassetta / Digital                            |
| `genres`, `labels`    | Genres and record labels                                        |
| `tracks`              | Tracklists with duration and cached YouTube ID                  |
| `audio_files`         | Uploaded audio and external audio indexed in place              |
| `listening_history`   | Recent listening history, capped at 300 distinct tracks         |
| `track_plays`         | Persistent qualified playback events, linked to tracks          |
| `instant_mix_tracks`  | Recent Instant Mix suggestions, linked to tracks                 |
| `playlists`, `playlist_tracks` | Playlists and their ordered tracks                     |
| `media_scan_ignored`  | Source folders of albums deleted from Grizzly, never re-imported |
| `media_scan_excluded` | Folders excluded from the automatic scan                        |
| `settings`            | Application settings, scan state and optional API credentials   |

---

## ⚙️ Configuration Reference

Infrastructure settings live in `.env` (see `.env.example`). The watched folder and the API credentials are managed from Settings.

| Variable                   | Default                                             | Description                                                    |
| -------------------------- | --------------------------------------------------- | -------------------------------------------------------------- |
| `BASE_URL`                 | `http://localhost:8080`                             | Canonical URL, with no trailing slash                          |
| `APP_PORT`                 | `8080`                                              | Host port for the web server                                   |
| `ALLOWED_HOSTS`            | `localhost,localhost:8080,127.0.0.1,127.0.0.1:8080` | Allowed hostnames or host:port pairs                           |
| `DB_HOST`, `DB_PORT`       | `localhost`, `3306`                                 | Database server (without Docker)                               |
| `DB_NAME`                  | `grizzly_db`                                        | Database name                                                  |
| `DB_USER` / `DB_PASS`      | `grizzly` / `grizzly_secret`                        | Database credentials                                           |
| `DB_ROOT_PASS`             | `root_secret_change_me`                             | MySQL root password                                            |
| `DEBUG`                    | `false`                                             | Show PHP errors (`true` only for development)                  |
| `LISTENBRAINZ_TOKEN`       | *(empty)*                                           | ListenBrainz user token, used when none is saved in Settings   |
| `DISCOGS_TOKEN`            | *(empty)*                                           | Discogs token, used when none is saved in Settings             |
| `YOUTUBE_API_KEY`          | *(empty)*                                           | YouTube key, used when none is saved in Settings               |
| `GRIZZLY_WORKER_AUTOSTART` | `1`                                                 | Without Docker: `0` stops Grizzly from starting the worker     |
| `GRIZZLY_PHP_CLI`          | *(auto)*                                            | Without Docker: path of the PHP CLI, if not found automatically |

---

## 🔒 Security Notes

- **No built-in authentication**: restrict access at the proxy or network level if the app is reachable from outside your LAN (see the access control notice above).
- **Runtime:** Docker pins the PHP base image by digest and disables `session.upload_progress.enabled`; update the digest for security releases and rebuild both app and worker.
- **MySQL:** the default Docker image is `mysql:8.0.46-debian`. Existing installations with an older major version must keep their current database image until a separate, tested database migration is completed.
- **Host filesystem access:** the official `app` service mounts host `/` under `/hostfs` read-write, while `worker` mounts it read-only. This behavior remains unchanged for scanner/path compatibility but is broad access: run Grizzly only on trusted systems and restrict the web entry point.
- **Publishing:** do not expose an unauthenticated instance directly to the Internet. Place an authenticated reverse proxy with HTTPS or a VPN in front of it.
- Never commit `.env` to version control, and keep `DEBUG=false` outside local development.
- Credentials saved in Settings stay in the installation and are not included in archive exports.
- Audio outside the web root is streamed through PHP with strict path validation. Docker maps host paths under `/hostfs`; review per-service mount permissions in `docker-compose.yml`.
- All database queries use PDO prepared statements; uploads are validated by MIME type and extension.

---

## 🤝 Contributing

Pull requests are welcome. For major changes please open an issue first.

1. Fork the repo
2. Create your branch: `git checkout -b feature/my-feature`
3. Commit your changes: `git commit -m 'Add my feature'`
4. Push: `git push origin feature/my-feature`
5. Open a Pull Request

---

## 📸 Screenshots

### Desktop interface

<p align="center">
  <img src=".github/assets/screenshots/01-dashboard-desktop.jpg" alt="Grizzly Music Archive desktop dashboard" width="100%">
</p>

<p align="center">
  <strong>Collection overview</strong><br>
  Recent arrivals, collection-aware suggestions, playlists, shelf picks, genres and format composition.
</p>

---

<p align="center">
  <img src=".github/assets/screenshots/02-album-detail-dark-player.jpg" alt="Grizzly Music Archive album detail with tracklist and audio player" width="100%">
</p>

<p align="center">
  <strong>Album detail and player</strong><br>
  Album metadata, tracklist, MP3/FLAC upload, YouTube lookup and sticky audio player.
</p>

---

| Archive view                                                                                                      | Artist profile                                                                                                                                            |
| ----------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------- |
| <img src=".github/assets/screenshots/03-archive-list.jpg" alt="Grizzly Music Archive archive table" width="100%"> | <img src=".github/assets/screenshots/04-artist-profile-discography.jpg" alt="Grizzly Music Archive artist profile and official discography" width="100%"> |
| Searchable album table with cover, artist, format, year, genre and actions.                                       | Artist biography, discography and the albums in your archive.                                                                                             |

### Mobile interface

| Mobile dashboard                                                                                                                                   | Mobile artist page                                                                                                                         |
| -------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------ |
| <img src=".github/assets/screenshots/05-mobile-dashboard-player.jpg" alt="Grizzly Music Archive mobile dashboard with sticky player" width="100%"> | <img src=".github/assets/screenshots/06-mobile-artist-discography.jpg" alt="Grizzly Music Archive mobile artist discography" width="100%"> |
| Collection overview with recent arrivals, playlists and sticky player.                                                                             | Artist page with discography and cover thumbnails.                                                                                         |

---

## 💬 Community & Support

- 🐛 [GitHub Issues](https://github.com/recycledesign9/grizzly-music-archive/issues): report bugs and request features
- ☕ [Support Grizzly on Ko-fi](https://ko-fi.com/recycledesign): help fund ongoing development

---

## 📜 License

MIT, see [LICENSE](LICENSE) for details.

---

> 🚫 **Boycott Last.fm**
>
> Grizzly no longer relies on Last.fm. The project prefers open, privacy-respecting and community-driven metadata sources whenever possible.

