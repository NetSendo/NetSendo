<div align="center">

![NetSendo Logo](https://gregciupek.com/wp-content/uploads/2025/12/Logo-NetSendo-1700-x-500-px.png)

# NetSendo

**An autonomous sales system for your business. A team of AI agents runs your sales by email and SMS, with no per-contact fees.**

[![Version](https://img.shields.io/badge/version-2.19.0-blue.svg)](https://github.com/NetSendo/NetSendo/releases)
[![PHP](https://img.shields.io/badge/PHP-8.5-purple.svg)](https://php.net)
[![Laravel](https://img.shields.io/badge/Laravel-13-red.svg)](https://laravel.com)
[![Vue.js](https://img.shields.io/badge/Vue.js-3.5-green.svg)](https://vuejs.org)
[![Inertia](https://img.shields.io/badge/Inertia-3-9553e9.svg)](https://inertiajs.com)
[![Tailwind](https://img.shields.io/badge/Tailwind-4-38bdf8.svg)](https://tailwindcss.com)
[![Vite](https://img.shields.io/badge/Vite-8-646cff.svg)](https://vite.dev)
[![MySQL](https://img.shields.io/badge/MySQL-8.4_LTS-4479a1.svg)](https://dev.mysql.com/doc/refman/8.4/en/)
[![License](https://img.shields.io/badge/License-Proprietary-orange.svg)](LICENSE.md)
[![Contributing](https://img.shields.io/badge/contributions-welcome-brightgreen.svg)](CONTRIBUTING.md)
[![GitHub Stars](https://img.shields.io/github/stars/NetSendo/NetSendo?style=social)](https://github.com/NetSendo/NetSendo/stargazers)

[📖 Documentation](https://netsendo.com/en/docs) • [📚 Guides](https://netsendo.com/en/guides) • [📢 Telegram](https://t.me/netsendo_official) • [🐛 Report Bug](https://github.com/NetSendo/NetSendo/issues/new?template=bug_report.md)

**[🇺🇸 English](#-about-netsendo)** | [🇵🇱 Polski](#-o-netsendo-pl) | [🇩🇪 Deutsch](#-über-netsendo-de) | [🇪🇸 Español](#-acerca-de-netsendo-es)

☁️ **Don't want to run a server?** [NetSendo Cloud](https://netsendo.com/en/pricing?utm_source=github&utm_medium=readme) runs NetSendo for you on a server in Germany: installed, updated and backed up every day. From $39 a month.

</div>

---

## 🚀 About NetSendo

NetSendo is an autonomous sales system for your business. A team of AI agents, NetSendo Brain (a coordinator and ten specialists), plans and runs email and SMS campaigns on your contact list. The dashboard shows the money first: revenue, sales, refunds and the campaign behind each payment, recorded from Stripe, Polar, Tpay and your shop. One button connects the tools of other services (hosting and mail, phone assistants, a shop, social media, AI images and video), and an MCP server with 154 tools lets your own agents drive NetSendo. Email, SMS, a CRM, funnels and webinars are built in, and pricing has no per-contact fees. Run it in [NetSendo Cloud](https://netsendo.com/en/pricing?utm_source=github&utm_medium=readme) or on your own server. Source-available under the NetSendo EULA, not open source.

- 🧠 **NetSendo Brain (multi-agent)** - A coordinator reads your request and hands it to one of ten specialist agents: campaign, copy, list, segmentation, CRM, funnel, deliverability, analytics, revenue and research
  - **Three work modes:** advises, asks for approval, or acts on its own
  - **Plans:** the chat in advise mode is in SILVER; the two automatic modes, goals, schedule, weekly digest, Telegram, voice and web research are GOLD
  - **AI Suite:** Campaign Auditor (GOLD), Advisor and content generation work next to Brain, with your own OpenAI, Anthropic Claude, Google Gemini or xAI Grok keys (OpenRouter and local Ollama models on GOLD), or on your ChatGPT plan
- 💰 **Sales results on the dashboard** - Revenue, number of sales, average sale and refunds for the chosen period, each next to the period before, with the latest payments and where the sales came from: your campaigns and funnels, or no click before the purchase. The *Sales* page lists every payment, refund and declared value with filters and a CSV export. In every plan
- 🔌 **MCP Server** - 154 tools for AI assistants over the Model Context Protocol (Claude, Cursor, VS Code)
- 📎 **[Files in the Brain chat](docs/BRAIN_CHAT_FILES.md)** - Add photos and PDFs to a message in the panel chat, or in Telegram (GOLD), and ask Brain about them
- 🔑 **[ChatGPT plan](docs/CHATGPT_PLAN.md)** (experimental) - Sign in with a code and Brain and the AI assistants work on your ChatGPT plan instead of an API key
- 🤝 **[AI connector](docs/MCP_CONNECTOR.md)** - Every installation is a remote MCP server with sign-in: connect Claude, Hermes, ChatGPT and other AI apps by pasting the instance address, no API key needed
- 🧰 **[Brain tool connections](docs/BRAIN_TOOL_CONNECTIONS.md)** (GOLD) - Connect the tool servers of other programs and decide what each tool may do. Aderlo Cloud (hosting, mail, domains), the phone assistants Telofia and Voxiora (calls, outbound calls, SMS), GAPLI (dropshipping), AI Agent HUB Social Media (posts, Reels and Stories), Higgsfield (AI images, animations and videos) and Stripe connect with one button and a sign-in at the service; any other server is added by its address. You can try the reading tools by hand, or ask Brain to use them
- 🦾 **[Brain uses connected tools](docs/BRAIN_TOOL_CONNECTIONS.md#brain-uses-the-tools)** (GOLD) - Ask in the panel chat and Brain calls the tools you switched on. It asks before it sends or changes anything unless you switch on full automatic, keeps within limits you set, can be stopped with one click and keeps a journal of its calls
- 🛍️ **Sales** - Sell digital products with Stripe, Polar and Tpay, take orders from Shopify and WooCommerce, and follow up with built-in sales funnels
  - **Sales ledger:** records every Stripe, Polar and Tpay payment and refund, and shows revenue per campaign on the dashboard and in Brain
- 📧 **Email Marketing** - Create and send email campaigns with advanced MJML editor
- 📱 **SMS Marketing** - Send SMS messages to your subscribers
- 🎥 **Webinars & Auto-Webinars** - Host live sessions or schedule automated evergreen webinars with simulated chat
- 👥 **CRM** - Manage subscribers, groups, and tags
- 🔄 **Automations** - Build complex scenarios and workflows
- 📦 **Integrations** - Native support for WordPress, WooCommerce, n8n, and more
- 📊 **Analytics** - Detailed open, click, and conversion statistics
- 🎨 **Templates** - Drag & drop email template builder
- 👥 **Live Visitors** - Real-time visitor tracking and analytics using WebSockets
- 🔒 **[NMI](docs/NMI.md)** - Professional mail infrastructure with dedicated IPs, IP warming, DKIM, and blacklist monitoring

### 🔐 Privacy

- The panel loads nothing from other hosts: fonts and scripts are served by your own installation, and there is no Google Analytics. A webinar page loads Google Fonts only when you pick a Google font for it.
- Telemetry is off by default. If the administrator switches it on, the installation sends one anonymous usage report a day; [docs/TELEMETRY.md](docs/TELEMETRY.md) lists every field.
- Activating and checking the licence sends netsendo.com the licence key or e-mail address, the domain and the NetSendo version. Your subscribers, messages and statistics stay on your server.

---

## 📸 Dashboard Preview

<div align="center">

![NetSendo dashboard with sales results](docs/images/dashboard-sales.jpg)

_The dashboard starts with sales: revenue, the latest payments and the campaigns behind them (sample data)_

</div>

---

## 📋 Requirements

- **Docker** with Docker Compose v2 (recommended), or for a manual setup:
  - PHP 8.5 (the Docker image and CI use 8.5)
  - MySQL 8.4 LTS (8.0 still works, but it reached end of life in April 2026)
  - Redis 7
  - Node.js 24 LTS and npm (to build the frontend)
  - Composer 2
  - **PHP GD Extension** (optional, for automatic color extraction from images)

> [!TIP]
> The PHP GD extension enables automatic color palette extraction from uploaded images in the Media Library. If GD is not installed, image uploads will still work, but color extraction will be skipped.

---

## 🐳 Installation (Docker)

> [!IMPORTANT]
> The production stack reads the `.env` file in the repository root (created from `.env.example`) and mounts it read-only, so set these values **before the first start**:
>
> - `APP_KEY` — must start with `base64:`; generate it with `openssl rand -base64 32`. The containers cannot write a key into the read-only file.
> - `APP_URL` — the address users open, e.g. `https://mail.example.com`.
> - `DB_PASSWORD` — change it from the default.
>
> AI keys do not go into `.env`: add OpenAI, Anthropic, Gemini or Grok keys, or connect a [ChatGPT plan](docs/CHATGPT_PLAN.md), in the panel under **Settings → AI Integrations**.

---

### 🚀 Production Deployment

**Option 1: Quick Install Script (Recommended)**

```bash
curl -fsSL https://raw.githubusercontent.com/NetSendo/NetSendo/main/install.sh | bash
```

The script creates a `netsendo/` folder with the compose file, its config files and a `.env` with a new `APP_KEY` and a random database password, then starts the stack on http://localhost:5029 (`HTTP_PORT=8080` in front of `bash` picks another port). It also gives Reverb its own random `REVERB_APP_KEY` and `REVERB_APP_SECRET`. To install a specific version:

```bash
curl -fsSL https://raw.githubusercontent.com/NetSendo/NetSendo/main/install.sh | VERSION=2.19.0 bash
```

**Option 2: Manual Production Deployment**

```bash
# Clone repository
git clone https://github.com/NetSendo/NetSendo.git
cd NetSendo

# Create .env file from example and put a new key into it
cp .env.example .env
sed -i.bak "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env && rm .env.bak
# Edit .env: APP_URL, DB_PASSWORD, mail settings

# Start production stack (uses pre-built images)
docker compose up -d

# Or specify a version
NETSENDO_VERSION=2.19.0 docker compose up -d
```

| Service      | Address               | Description                                  |
| ------------ | --------------------- | -------------------------------------------- |
| **NetSendo** | http://localhost:5029 | Main dashboard (`HTTP_PORT`)                 |
| **Mailpit**  | http://localhost:5031 | Test email inbox (`MAILPIT_HTTP_PORT`)       |
| **MySQL**    | 127.0.0.1:3306        | Database (`DB_PORT`, 3306 in `.env.example`) |
| **Reverb**   | localhost:8085        | WebSocket Server (`REVERB_PORT`)             |
| **NetSendo MTA** | `nmi-mta:25`, inside Docker only | Mail server for mailboxes with the *NetSendo MTA* provider (GOLD), see [docs/NMI.md](docs/NMI.md) |

> [!TIP]
> The web app, MySQL and Mailpit are bound to `127.0.0.1`; put a reverse proxy (nginx, Caddy) in front of the web app for public access. Reverb listens on all interfaces because browsers connect to it directly.

---

### 🛠️ Development Setup

```bash
git clone https://github.com/NetSendo/NetSendo.git
cd NetSendo

# The dev stack mounts ./src and uses src/.env
cp src/.env.docker src/.env

# Start development stack (builds from source)
docker compose -f docker-compose.dev.yml up -d --build
```

On first run, the container will automatically:

- ✅ Install Composer and NPM dependencies
- ✅ Generate application key (into `src/.env`)
- ✅ Run database migrations
- ✅ Build frontend assets

| Service      | URL                   | Description            |
| ------------ | --------------------- | ---------------------- |
| **NetSendo** | http://localhost:8080 | Main dashboard         |
| **Mailpit**  | http://localhost:8025 | Test email inbox       |
| **MySQL**    | localhost:33006       | Database               |
| **Reverb**   | localhost:8085        | WebSocket Server       |
| **Vite HMR** | http://localhost:5173 | Hot Module Replacement |

Run the tests from `src/` with `php artisan test` (SQLite in memory, no Docker needed).

---

## 🔑 Licensing

Every installation runs on a licence: SILVER is free, GOLD is a subscription. Without an active GOLD licence (no key, SILVER, or GOLD past its paid period) the GOLD features are switched off and everything else keeps working; nothing is deleted.

### License Plans

| Plan       | Price                 | Features |
| ---------- | --------------------- | -------- |
| **SILVER** | Free                  | Email and SMS marketing with unlimited lists and contacts, automations and funnels, complete CRM (incl. lead scoring and CardIntel), live webinars, AI assistants with your own OpenAI, Anthropic, Gemini or Grok keys or your ChatGPT plan (experimental), NetSendo Brain chat (manual mode), up to 3 AI campaigns, all integrations, public API and MCP server, affiliate program, owner + 1 team member, community support |
| **GOLD**   | $97/mo or $970/yr     | Everything in SILVER, plus: unlimited AI campaigns, OpenRouter and local Ollama models, autonomous NetSendo Brain (automatic modes, cron, goals, digest, Telegram, research, voice), semantic Brain knowledge base (vector search), AI Campaign Auditor, A/B tests (campaigns and funnel split steps), auto-webinars with the scenario builder, hybrid webinars, segmentation dashboard, Deliverability Shield, NetSendo Mail Infrastructure, unlimited team members, priority support |

The list the application enforces is `src/config/netsendo.php` (`plans`) and `App\Licensing\Feature`.

No plan includes white-label or rebranding rights (EULA §3.6, §7.3).

### License Activation

1. Open the application and register the administrator account.
2. The licence page opens. For **SILVER**, enter your e-mail address; the licence is activated automatically.
3. For **GOLD**, choose **Buy GOLD**: payment opens on netsendo.com in a new tab, and GOLD switches on in the panel as soon as the payment is confirmed. A key you already have goes in under **I have a license key**.

Plans and prices: [netsendo.com/en/pricing](https://netsendo.com/en/pricing).

---

## 🛠️ Docker Commands

### Production

```bash
# Start production stack
docker compose up -d

# Stop
docker compose down

# View logs
docker compose logs -f app

# Shell access
docker exec -it netsendo-app bash

# Artisan commands
docker exec netsendo-app php artisan <command>
```

### Development

```bash
# Start development stack
docker compose -f docker-compose.dev.yml up -d --build

# Stop
docker compose -f docker-compose.dev.yml down

# View logs
docker compose -f docker-compose.dev.yml logs -f app

# Shell access
docker exec -it netsendo-app bash

# Artisan commands
docker exec netsendo-app php artisan <command>

# Composer
docker exec netsendo-app composer <command>

# NPM
docker exec netsendo-app npm <command>
```

---

## 📁 Project Structure

```
NetSendo/
├── docker/                     # Docker configuration
│   ├── haraka/                # NMI mail server (Haraka MTA)
│   ├── nginx/                 # Nginx config
│   └── php/                   # PHP Dockerfile + entrypoint
├── docs/                       # Integration and feature docs
├── mcp/                        # MCP client (@netsendo/mcp-client on npm)
├── src/                        # Laravel source code
│   ├── app/                   # Application logic
│   ├── config/                # Configuration
│   ├── database/              # Migrations and seeders
│   ├── resources/             # Frontend (Vue.js, CSS)
│   ├── routes/                # Routing
│   └── public/                # Public files
├── backups/                    # Database backups
│   └── db/                    # MySQL backup files
├── docker-compose.yml          # Production configuration (main)
├── docker-compose.dev.yml      # Development configuration
├── install.sh                  # Quick install script
└── README.md                  # This file
```

---

## 🔧 Configuration

The production stack reads `.env` in the repository root (created from `.env.example`, read-only inside the containers). The development stack reads `src/.env` (created from `src/.env.docker`). After changing `.env`, run `docker compose up -d` again; the containers rebuild their configuration cache on start.

### Required Environment Variables

```env
# REQUIRED: Application Key (must start with base64:)
# Generate with: openssl rand -base64 32
APP_KEY=base64:YOUR_GENERATED_KEY_HERE

APP_URL=http://localhost:5029
APP_LOCALE=en

# Database (Docker) - CHANGE THE PASSWORD!
DB_HOST=db
DB_DATABASE=netsendo_prod
DB_USERNAME=netsendo_user
DB_PASSWORD=your_secure_password_here

# Redis
REDIS_HOST=redis

# Mail (Mailpit in Docker)
MAIL_HOST=mailpit
MAIL_PORT=1025
```

### AI Integrations

AI providers are not configured in `.env`. Add your keys in the panel under **Settings → AI Integrations**: OpenAI, Anthropic, Google Gemini and xAI Grok on every plan, OpenRouter and local Ollama models on GOLD. An administrator can also connect a [ChatGPT plan](docs/CHATGPT_PLAN.md) there by signing in with a code (every plan, experimental).

### WebSocket Configuration (Reverb)

> [!IMPORTANT] > **WebSocket server is required** for real-time features like Live Visitors, notifications, and real-time analytics.

NetSendo uses Laravel Reverb as a WebSocket server. The configuration is already included in `docker-compose.yml` and `docker-compose.dev.yml`.

**Required environment variables:**

```env
# Enable broadcasting via Reverb
BROADCAST_CONNECTION=reverb

# Backend configuration (for PHP/Laravel)
REVERB_APP_ID=netsendo
REVERB_APP_KEY=netsendo-reverb-key
REVERB_APP_SECRET=netsendo-reverb-secret
REVERB_HOST=reverb                    # Docker service name
REVERB_PORT=8085
REVERB_SCHEME=http

# Frontend configuration (for browser)
VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST=localhost             # Or your domain for production
VITE_REVERB_PORT=8085                  # 443 behind an HTTPS reverse proxy
VITE_REVERB_SCHEME=http                # https behind an HTTPS reverse proxy
```

**Key points:**

- `REVERB_HOST=reverb` - for backend (Docker internal network)
- `VITE_REVERB_HOST=localhost` - for browser (external access); on a public instance behind an HTTPS reverse proxy that forwards `/app/` to port 8085, use your domain with `VITE_REVERB_PORT=443` and `VITE_REVERB_SCHEME=https`
- Port `8085` is exposed by the `reverb` container
- The browser gets the `VITE_REVERB_*` values from the server when a page loads, so after changing them run `docker compose up -d`; no frontend rebuild is needed

### Production Configuration

> [!TIP] > **Auto-detected settings**: NetSendo automatically configures these from `APP_URL`:
>
> - `SESSION_DOMAIN` - extracted from APP_URL hostname
> - `SESSION_SECURE_COOKIE` - set to `true` if APP_URL uses `https://`

```env
# === REQUIRED ===
APP_URL=https://your-domain.com    # Your production URL (with https://)
APP_KEY=base64:...                 # Generate with: openssl rand -base64 32
APP_ENV=production
APP_DEBUG=false

# Database
DB_CONNECTION=mysql
DB_HOST=db
DB_DATABASE=netsendo_prod
DB_USERNAME=netsendo_user
DB_PASSWORD=your_secure_password   # CHANGE THIS!

# Redis (recommended for sessions/cache)
REDIS_HOST=redis
SESSION_DRIVER=redis
CACHE_STORE=redis
QUEUE_CONNECTION=redis

# Mail configuration
MAIL_MAILER=smtp
MAIL_HOST=your-smtp-server.com
MAIL_PORT=587
MAIL_USERNAME=your_username
MAIL_PASSWORD=your_password
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=noreply@your-domain.com
MAIL_FROM_NAME="${APP_NAME}"

# === OPTIONAL OVERRIDES ===
# These are auto-detected from APP_URL, only set if you need custom values:

# SESSION_DOMAIN=.your-domain.com       # Auto-detected from APP_URL
# SESSION_SECURE_COOKIE=true            # Auto-detected (true for https://)
# TRUSTED_PROXIES=*                     # Set if behind load balancer/CDN
```

> [!IMPORTANT] > **Reverse Proxy Configuration**: If using nginx/Caddy as reverse proxy, ensure your proxy passes the correct headers:
>
> ```nginx
> proxy_set_header X-Forwarded-Proto $scheme;
> proxy_set_header X-Forwarded-Host $host;
> proxy_set_header X-Real-IP $remote_addr;
> ```

---

## 🌍 Internationalization

NetSendo supports the following languages:

- 🇺🇸 English (default)
- 🇵🇱 Polski
- 🇩🇪 Deutsch
- 🇪🇸 Español

Language switcher is available in the application header.

---

## 📈 Updates

Check for available updates:

1. In the app: **Settings → Updates**
2. On GitHub: [Releases](https://github.com/NetSendo/NetSendo/releases)

### Update Process (Standard Docker Workflow)

1. **Back up the database.** Migrations run on start and cannot be undone:

   ```bash
   docker compose exec db sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE" > /backups/before-update.sql'
   ```

   The file lands in `backups/db/` next to `docker-compose.yml`.

2. **Update the configuration files.** `docker-compose.yml` mounts your own copies of `docker/php/docker-entrypoint.sh`, `docker/php/uploads.ini` and `docker/nginx/default.conf` over the ones in the image, so `docker compose pull` alone does not bring their changes. In a git checkout run `git pull`. In a folder made by `install.sh`, or with downloaded copies:

   ```bash
   V=v2.19.0   # the release you update to, or main for the newest
   for f in docker-compose.yml docker/php/docker-entrypoint.sh docker/php/uploads.ini docker/nginx/default.conf; do
     cp "$f" "$f.bak" 2>/dev/null
     curl -fsSL "https://raw.githubusercontent.com/NetSendo/NetSendo/$V/$f" -o "$f"
   done
   chmod +x docker/php/docker-entrypoint.sh
   ```

   If you changed one of these files, carry your change over from its `.bak` copy. `.env` is never replaced; compare it with [`.env.example`](.env.example) for new settings.

   Since 2.11.0 `docker-compose.yml` also runs the NetSendo MTA (service `nmi-mta`, image `ghcr.io/netsendo/netsendo:mta-<version>`). An installation that keeps an older compose file goes on working, but *Settings → Mailboxes* then reports that the MTA does not answer.

3. **Pull the images and start:**

   ```bash
   docker compose pull
   docker compose up -d
   docker compose logs -f app   # migrations run here; scheduler, queue and reverb wait for them
   ```

   With a `docker-compose.yml` older than 2.11.1, also run `docker compose restart webserver` once the app is up: the old file does not restart it, and nginx keeps the app's previous address (every page answers 502).

No frontend rebuild or cache clearing is needed: the image brings the built assets and the containers rebuild their caches on start.

**Update to specific version:**

```bash
NETSENDO_VERSION=2.19.0 docker compose up -d
```

Use the `docker-compose.yml` of the version you pin: versions before 2.11.0 have no `mta-` image, so the compose file of 2.11.0 or newer cannot start them.

## 📖 For detailed instructions, see [DOCKER_INSTALL.md](DOCKER_INSTALL.md)

## 🔧 Troubleshooting

### AI connector: AI apps cannot sign in (403 on `/.well-known/`)

`docker compose pull` does not update `docker/nginx/default.conf`: the installation keeps its own copy. Some copies deny every path that starts with a dot, which also blocks the connector's discovery documents. Check it on the server:

```bash
curl -s -o /dev/null -w "%{http_code}\n" http://127.0.0.1:${HTTP_PORT:-5029}/.well-known/oauth-protected-resource/mcp
```

`403` means the rule is there. Take the current file and reload nginx:

```bash
cp docker/nginx/default.conf docker/nginx/default.conf.bak
curl -fsSL https://raw.githubusercontent.com/NetSendo/NetSendo/main/docker/nginx/default.conf -o docker/nginx/default.conf
docker compose exec webserver nginx -t && docker compose exec webserver nginx -s reload
```

The current file also sends scripts and styles compressed. Details: [docs/MCP_CONNECTOR.md](docs/MCP_CONNECTOR.md#reverse-proxy).

### Container Won't Start

```bash
# Check logs
docker compose logs app

# Verify database is healthy
docker compose exec db mysqladmin ping -h localhost
```

### Clear Caches

```bash
docker compose exec app php artisan cache:clear
docker compose exec app php artisan config:clear
docker compose exec app php artisan view:clear
```

### Browser Cache Issues

If changes don't appear after update:

- Hard refresh: `Ctrl+Shift+R` (Windows/Linux) or `Cmd+Shift+R` (Mac)
- Clear browser cache or use incognito mode

### WebSocket Connection Failed

If you see errors like:

```
WebSocket connection to 'ws://localhost:8085/app/...' failed
```

**Cause:** Reverb is not configured or not running.

**Solution:**

1. **Check Reverb configuration in `.env`:**

   ```env
   BROADCAST_CONNECTION=reverb
   REVERB_PORT=8085
   VITE_REVERB_PORT=8085
   ```

2. **Verify Reverb container is running:**

   ```bash
   docker compose ps
   # Should show netsendo-reverb with status "Up"
   ```

3. **Check Reverb logs:**

   ```bash
   docker compose logs reverb
   # Should show: "Starting server on 0.0.0.0:8085"
   ```

4. **Apply the configuration again:**

   ```bash
   docker compose up -d
   docker compose restart reverb
   ```

5. **Verify port 8085 is accessible:**
   ```bash
   curl http://localhost:8085
   # Should return Reverb response
   ```

📖 For more troubleshooting, see [DOCKER_INSTALL.md](DOCKER_INSTALL.md#-troubleshooting)

---

## 🤝 Support

- 📖 **Documentation**: https://netsendo.com/en/docs
- 📚 **Guides**: https://netsendo.com/en/guides
- 🐛 **Report Bug**: [GitHub Issues](https://github.com/NetSendo/NetSendo/issues/new?template=bug_report.md)
- 🔒 **Security issues**: privately, as described in [SECURITY.md](SECURITY.md)
- 📧 **Technical support**: support@netsendo.com
- 📧 **Licensing, orders and business**: contact@netsendo.com

---

## 🤝 Contributing

We welcome contributions! Whether it's fixing bugs, improving documentation, or adding new features.

🏆 **Accepted contributions earn a free GOLD licence:** 12 months for your first one, no end date from your third. [How it works](CONTRIBUTING.md#-gold-for-contributors).

👉 **[Read our Contributing Guide](CONTRIBUTING.md)** to get started.

### Quick ways to help:
- ⭐ **Star this repo** — helps others discover NetSendo
- 🐛 **Report bugs** — [open an issue](https://github.com/NetSendo/NetSendo/issues/new?template=bug_report.md)
- 📝 **Improve docs** — fix typos, add examples
- 🌍 **Translate** — help with [translations](TRANSLATIONS.md)

### Community
- [📢 Telegram](https://t.me/netsendo_official) — product updates and announcements
- [📚 Guides](https://netsendo.com/en/guides) — learn NetSendo

## 📄 License

NetSendo is proprietary, source-available software licensed under the [NetSendo EULA](LICENSE.md). The code is public so you can read it, report issues and contribute — not to copy it.

- ✅ **Allowed:** running a licensed instance for your own business; forking to prepare pull requests to this repository (EULA §6.8).
- ❌ **Not allowed:** redistributing or republishing the code, rebranding or white-labelling it, offering it as SaaS, bypassing licence checks, building a competing product from it — by hand or with AI tools (EULA §7).
- 🤖 **AI:** using this repository for AI training or text and data mining is reserved and prohibited (EULA §7.9, §8.8). Notes for AI coding agents are in [AGENTS.md](AGENTS.md).

See also [NOTICE](NOTICE).

---

<details>
<summary>

## 🇵🇱 O NetSendo (PL)

</summary>

NetSendo to autonomiczny system sprzedaży dla Twojej firmy. Zespół agentów AI (NetSendo Brain) planuje i prowadzi kampanie e-mail i SMS na Twojej liście kontaktów, a pulpit zaczyna się od pieniędzy: przychód, sprzedaże, zwroty i kampania, która przyniosła każdą wpłatę. Jednym przyciskiem podłączasz narzędzia innych usług (hosting i poczta, asystenci telefoniczni, sklep, media społecznościowe, grafiki i filmy AI), a serwer MCP pozwala sterować NetSendo własnym agentom.

Nie chcesz stawiać serwera? [NetSendo Cloud](https://netsendo.com/pl/pricing?utm_source=github&utm_medium=readme) uruchamia NetSendo za Ciebie na serwerze w Niemczech: instalacja, aktualizacje i codzienna kopia zapasowa. Od 39 USD netto miesięcznie.

### Instalacja

```bash
curl -fsSL https://raw.githubusercontent.com/NetSendo/NetSendo/main/install.sh | bash
```

Skrypt tworzy folder `netsendo/` z konfiguracją i kluczem aplikacji. Aplikacja jest dostępna pod http://localhost:5029. Licencja SILVER jest darmowa, GOLD to subskrypcja; szczegóły w [cenniku](https://netsendo.com/pl/pricing). Pełna instrukcja: [Production Deployment](#-production-deployment).

</details>

<details>
<summary>

## 🇩🇪 Über NetSendo (DE)

</summary>

NetSendo ist ein autonomes Vertriebssystem für Ihr Unternehmen. Ein Team von KI-Agenten (NetSendo Brain) plant und führt E-Mail- und SMS-Kampagnen auf Ihrer Kontaktliste durch, und das Dashboard beginnt mit dem Geld: Umsatz, Verkäufe, Erstattungen und die Kampagne hinter jeder Zahlung. Mit einem Klick verbinden Sie die Werkzeuge anderer Dienste (Hosting und E-Mail, Telefonassistenten, Shop, soziale Medien, KI-Bilder und -Videos), und über den MCP-Server können Ihre eigenen Agenten NetSendo steuern.

Sie möchten keinen Server betreiben? [NetSendo Cloud](https://netsendo.com/de/pricing?utm_source=github&utm_medium=readme) betreibt NetSendo für Sie auf einem Server in Deutschland: Installation, Updates und tägliche Sicherung. Ab 39 USD netto pro Monat.

### Installation

```bash
curl -fsSL https://raw.githubusercontent.com/NetSendo/NetSendo/main/install.sh | bash
```

Das Skript legt den Ordner `netsendo/` mit Konfiguration und Anwendungsschlüssel an. Die Anwendung ist unter http://localhost:5029 erreichbar. Die SILVER-Lizenz ist kostenlos, GOLD ist ein Abonnement; Details in der [Preisliste](https://netsendo.com/de/pricing). Vollständige Anleitung: [Production Deployment](#-production-deployment).

</details>

<details>
<summary>

## 🇪🇸 Acerca de NetSendo (ES)

</summary>

NetSendo es un sistema de ventas autónomo para su empresa. Un equipo de agentes de IA (NetSendo Brain) planifica y ejecuta campañas de correo electrónico y SMS sobre su lista de contactos, y el panel empieza por el dinero: ingresos, ventas, reembolsos y la campaña detrás de cada pago. Con un botón conecta las herramientas de otros servicios (alojamiento y correo, asistentes telefónicos, tienda, redes sociales, imágenes y vídeos con IA), y el servidor MCP permite que sus propios agentes controlen NetSendo.

¿No quiere mantener un servidor? [NetSendo Cloud](https://netsendo.com/es/pricing?utm_source=github&utm_medium=readme) ejecuta NetSendo por usted en un servidor en Alemania: instalación, actualizaciones y copia de seguridad diaria. Desde 39 USD netos al mes.

### Instalación

```bash
curl -fsSL https://raw.githubusercontent.com/NetSendo/NetSendo/main/install.sh | bash
```

El script crea la carpeta `netsendo/` con la configuración y la clave de la aplicación. La aplicación está disponible en http://localhost:5029. La licencia SILVER es gratuita y GOLD es una suscripción; detalles en los [precios](https://netsendo.com/es/pricing). Guía completa: [Production Deployment](#-production-deployment).

</details>

---

<div align="center">

**Made with ❤️ by [NetSendo Team](https://netsendo.com)**

![NetSendo Icon](https://gregciupek.com/wp-content/uploads/2025/12/logo-netsendo-kwadrat-ciemne.png)

</div>
