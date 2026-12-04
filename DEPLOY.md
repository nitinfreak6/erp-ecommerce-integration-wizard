# Putting the Free Sync Wizard live

Written for someone setting up a server for the first time. Do the steps in order and tick the checklist at the end.

## What you need

| Thing | Notes |
|---|---|
| A server or hosting plan | Any Linux server (or a PHP host with SSH and cron). 1 CPU and 1 GB of memory is enough to start. |
| PHP 8.2 or newer | With the extensions: `mbstring`, `openssl`, `pdo_mysql`, `curl`, `xml`, `zip`, `intl`, `bcmath`, `ctype`, `fileinfo`. |
| MySQL 8 or MariaDB 10.4+ | One empty database and a user for it. |
| Composer and Node 20+ | Only needed to build. You can build on your own computer and upload the result. |
| A domain with HTTPS | **Required.** The app refuses to connect to a customer's system over plain http in production, and visitors' details must travel encrypted. |
| An email service | See "Email" below. Without one, sign-in links never reach anybody. |

## 1. Get the code onto the server

Upload the project folder (or `git clone` it), then from inside it:

```bash
composer install --no-dev --optimize-autoloader
npm ci && npm run build        # builds the styles and scripts into public/build
cp .env.example .env           # then edit .env, see the next section
php artisan key:generate
```

Point the web server's document root at the **`public`** folder, not the project folder. Anything outside `public` must not be reachable from the web.

Make these folders writable by the web user: `storage` and `bootstrap/cache`.

## 2. Settings (`.env`)

Edit `.env`. The ones that matter:

```ini
APP_NAME="Free Sync Wizard"
APP_ENV=production
APP_DEBUG=false                       # never true on a live site
APP_URL=https://sync.yourcompany.com  # the real address, with https

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=sync_wizard
DB_USERNAME=sync_wizard
DB_PASSWORD=a-long-random-password

SESSION_DRIVER=database
QUEUE_CONNECTION=database
CACHE_STORE=database

# Email (see below)
MAIL_MAILER=smtp
MAIL_HOST=...
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS="hello@yourcompany.com"
MAIL_FROM_NAME="${APP_NAME}"

# The admin login, used once when seeding (step 3). Pick a strong password.
ADMIN_EMAIL=you@yourcompany.com
ADMIN_PASSWORD=...

# Follow-up emails print this under each message. Marketing email laws expect a postal address.
WIZARD_COMPANY_ADDRESS="Your Company, 1 Example Street, City, Country"
```

Optional settings and their defaults:

| Setting | Default | What it does |
|---|---|---|
| `WIZARD_CREDENTIAL_TTL_HOURS` | 24 | A visitor's stored connection details are removed after this many hours of inactivity. |
| `WIZARD_WARM_FOLLOWUP_HOURS` | 24 | Hours after scoring before the warm follow-up goes out. |
| `WIZARD_COLD_NURTURE_HOURS` | 72 | Hours after scoring before the cold nudge goes out. |
| `SHOPIFY_API_VERSION` | 2026-04 | Shopify retires API versions about a year after release. Check it twice a year. |
| `SHOPIFY_PRODUCT_STATUS` / `WOOCOMMERCE_PRODUCT_STATUS` | DRAFT / draft | New products arrive as drafts so a free test never publishes to a shop. |
| `ODOO_TIMEOUT`, `SHOPIFY_TIMEOUT`, `WOOCOMMERCE_TIMEOUT` | 30 / 20 / 25 | Seconds to wait for a customer's system. |

> **Back up `APP_KEY` somewhere safe.** Visitors' connection details are encrypted with it. If it is lost, those stored details cannot be read. (They are removed on their own anyway, so the worst case is that visitors reconnect.)

## 3. Set up the database

```bash
php artisan migrate --force
php artisan db:seed --force        # creates the platform list and the admin login from ADMIN_EMAIL / ADMIN_PASSWORD
php artisan optimize               # caches config, routes and views
```

Then sign in at `https://your-domain/admin`. Under **Platforms**, switch on the ones you want visitors to see. Under **Limits & lead rules**, set:

- the free limits (records per run and per sync),
- **Hot lead alert goes to**, **Quote and call requests go to**, **Engineer help requests go to** (all email addresses), and
- **Book a call link** (for example your Calendly page).

The warm follow-up and cold nurture emails are **off** by default. Switch them on only once you have set the postal address above and have read the notes under "Email".

## 4. The two background jobs (do not skip)

The wizard needs two things running all the time, or real transfers never run and reminders never send.

**a) The scheduler.** Add this one line to the server's cron (`crontab -e`), changing the path:

```cron
* * * * * cd /var/www/sync-wizard && php artisan schedule:run >> /dev/null 2>&1
```

It sends the "finish later" reminders, removes stored credentials from idle visitors, and sends the follow-up emails.

**b) The queue worker.** Real transfers run in the background. Keep this running under a process manager. With systemd, create `/etc/systemd/system/sync-wizard-queue.service`:

```ini
[Unit]
Description=Free Sync Wizard queue worker
After=network.target

[Service]
User=www-data
WorkingDirectory=/var/www/sync-wizard
ExecStart=/usr/bin/php artisan queue:work --tries=1 --timeout=900 --sleep=2 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl enable --now sync-wizard-queue
```

(`--max-time=3600` makes the worker restart every hour, which keeps its memory tidy.) After every deploy, run `php artisan queue:restart` so the worker picks up the new code.

On shared hosting without a process manager, run `php artisan queue:work --stop-when-empty` from cron every minute instead.

## Email

Until a real email service is connected, every email is only written to `storage/logs/laravel.log`, so visitors never get their sign-in or verification links.

- Pick a transactional email service (for example Amazon SES, Postmark, Mailgun, Brevo or your hosting provider's SMTP) and put its details in the `MAIL_*` settings above.
- Set up **SPF, DKIM and DMARC** for your sending domain with that service, or the emails will land in spam.
- Send yourself a sign-in link from `/login` to prove it works.
- The follow-up emails are marketing mail. Check the rules for the countries you sell to (consent, opt-out, a postal address). Every follow-up has a one-click unsubscribe link, and an unsubscribed person is never emailed again.

## After every update

```bash
git pull                              # or upload the new files
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize
php artisan queue:restart
```

## Go-live checklist

- [ ] The site opens on `https://` with no warnings, and `APP_DEBUG=false`.
- [ ] `public` is the document root and `.env` cannot be downloaded from the browser.
- [ ] A visitor can go through the whole journey with a real email address and receives the verification link.
- [ ] The cron line is installed (`php artisan schedule:list` shows the jobs) and the queue worker is running (`systemctl status sync-wizard-queue`).
- [ ] You can sign in to `/admin`, and the right platforms are switched on.
- [ ] The admin email addresses (hot leads, quotes and calls, engineer help) are filled in.
- [ ] `APP_KEY` and a database backup are stored somewhere other than the server.
- [ ] A test transfer between your own test accounts completes, and the results page shows the report.
- [ ] Follow-up emails are still off, or you have set the postal address and checked the email rules.

## Backups and care

- **Database:** back it up daily. It holds the leads, which are the point of the whole tool.
- **Logs:** `storage/logs/laravel.log` grows; rotate it (or set `LOG_CHANNEL=daily`).
- **Shopify:** when a visitor connects their own Shopify store, their app needs the permissions listed in the connection screen (products, inventory, orders and, for shipments, the merchant-managed fulfilment orders). Reading orders also needs Shopify's "protected customer data" approval. For visitors you don't control, the clean long-term fix is one public Sync Wizard app with Shopify (a "Connect Shopify" button); that is a separate project.
