# IslaSource Seafoods API

Production **Laravel 13** REST API powering the **IslaSource Seafoods** customer storefront (`https://islasource.shop`) and admin workspace (`https://admin.islasource.shop`).

- **Live API:** `https://api.islasource.shop`
- **Production Stack:** Ubuntu + Nginx + PHP-FPM + MySQL 8.4 + systemd queue worker + cron scheduler on **AWS EC2**, behind **Cloudflare SSL Full (Strict)**
- **Testing & Quality:** Pest `5.3`, Laravel Pint, GitHub Actions CI/CD (`.github/workflows/deploy-ec2.yml`)

## Core Capabilities

- **Public Storefront API:** Published seafood catalog, product detail with historical slug redirect support, verified reviews, island blog, dynamic site settings, and 1-tap GCash/Maya QR attachment downloads (`Content-Disposition: attachment`).
- **Guest Quote-to-Order Pipeline:** Email OTP verification for guest RFQs, supply reschedule notices, private 64-character tokenized quotation viewing/acceptance/decline, automatic order creation, two-way order messaging with image attachments, delivery confirmation, and verified buyer reviews.
- **Manual GCash & Maya Payments:** Private disk storage for uploaded customer receipts (`JPG`/`PNG`/`WebP`/`HEIC`/`PDF` up to `8 MB`), strict upload locking while under review, and admin Approve/Reject workflows with email notifications (plus PayMongo webhook support).
- **IslaSource AI Assistant:** Rate-limited Gemini chat endpoint grounded in live published catalog and site settings, with global per-minute/daily quotas and an admin kill-switch.
- **Admin Operations & Reporting:** Stateless Sanctum bearer authentication, active-admin policies, integer-centavo quotation pricing, product & blog CMS, review moderation, sales reports, and DB-backed site settings.

## Local Setup

Requirements: PHP `8.3+`, Composer, and MySQL or SQLite.

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan storage:link
php artisan admin:create
php artisan serve --host=127.0.0.1 --port=8000
```

Run background mail/notification jobs locally when testing emails:

```bash
php artisan queue:work
```

### Custom Artisan Commands

| Command | Purpose |
| --- | --- |
| `php artisan admin:create [--name=] [--email=]` | Interactive active-admin provisioning (enforces 12–72 byte bcrypt password; never elevates existing accounts) |
| `php artisan seo:optimize-products [--dry-run]` | Idempotently enriches published product SEO metadata (`meta_title`, `meta_description`, `og_*`, `image_alt`) for Cebu & Bantayan search intent |

## Key Environment Variables

See `.env.example` for the full list. Important configuration keys:

| Variable | Description |
| --- | --- |
| `APP_URL` | Public API origin (`https://api.islasource.shop` in production) |
| `FRONTEND_APP_URL` | Exact storefront browser origin allowed by CORS and used in guest email links |
| `ADMIN_APP_URL` | Exact admin browser origin allowed by CORS |
| `SANCTUM_EXPIRATION` | Admin bearer token lifetime in minutes (recommended `120`–`240` in production) |
| `TRUSTED_PROXIES` | Trusted proxy IP/CIDR (`127.0.0.1` behind Nginx real-IP; loaded via `config/trustedproxy.php` so it works safely with `config:cache`) |
| `DB_*` | Database connection settings (`mysql` in production, `sqlite` for local/tests) |
| `QUEUE_CONNECTION` | `database` — processed by a dedicated worker (`islasource-queue.service` in production) |
| `MAIL_*` | SMTP transactional mail settings for OTP codes, quotations, receipts, and order updates |
| `GEMINI_API_KEY`, `GEMINI_MODEL` | Credentials and model for `/api/v1/assistant/chat` |
| `INTERNAL_SSR_KEY` | Optional shared secret for trusted storefront SSR requests |

## API Endpoints Overview

Base prefix: `/api/v1`. All responses are JSON (except binary file downloads/streams).

### Public Storefront & Guest Flows
| Method | Endpoint | Description |
| --- | --- | --- |
| `GET` | `/site-settings` | Public storefront settings, minimums, hero carousel, terms, and manual payment config |
| `GET` | `/site-settings/payment-qr/{wallet}` | Attachment download (`gcash` or `maya`) with `Content-Disposition: attachment` and exact MIME/extension |
| `GET` | `/seafood`, `/seafood/{slug}`, `/seafood/{slug}/reviews` | Published catalog, detail + previous slug redirects, and paginated verified reviews |
| `GET` | `/blog`, `/blog/{slug}` | Published island blog listing and article detail |
| `POST` | `/assistant/chat` | Rate-limited Gemini seafood assistant |
| `POST` | `/quote-requests/send-code`, `/quote-requests` | Guest email OTP request and verified RFQ submission |
| `GET` / `POST` | `/quote-requests/schedule/{token}[/respond]` | View and respond to supplier reschedule notice |
| `GET` / `POST` | `/quotations/{token}[/accept\|/decline]` | View and act on a tokenized personal quotation |
| `GET` / `POST` | `/orders/{token}` | View order, submit manual GCash/Maya proof (`/manual-payment`), fetch private receipt (`/payments/{payment}/proof`), send message (`/messages`), confirm receipt (`/receive`), or post review (`/review`) |

### Admin Authentication (`/api/v1/admin/auth`)
- `POST /login` (public, throttled) — issues plaintext Sanctum bearer token once (stored hashed).
- Protected (`auth:sanctum` + `EnsureActiveAdmin` + `Cache-Control: no-store`): `GET /me`, `POST /logout`, `POST /logout-all`, `POST /password`, `GET /tokens`, `DELETE /tokens/{token}`.

### Protected Admin Resources (`/api/v1/admin`)
All require an active admin bearer token (`admin` ability):
- **Products & Media:** `GET/POST /products`, `GET/PATCH/DELETE /products/{product}`, `POST /products/{archivedProduct}/restore`, `POST /product-images`
- **Blog:** `GET/POST /blog-posts`, `GET/PATCH/DELETE /blog-posts/{blogPost}`
- **RFQs & Quotations:** `GET /rfqs`, `GET/PATCH /rfqs/{rfq}`, `POST /rfqs/{rfq}/notes`, `POST /rfqs/{rfq}/supply-notice`, `POST /rfqs/{rfq}/quotations`, `GET/PATCH/DELETE /quotations/{quotation}`, `POST /quotations/{quotation}/{send|resend|cancel|revise}`
- **Orders & Payments:** `GET /orders`, `GET/PATCH /orders/{order}`, `POST /orders/{order}/messages`, `POST /orders/{order}/payments/{payment}/{approve|reject}`, `GET /orders/{order}/payments/{payment}/proof`
- **Reviews, Reports & Settings:** `GET /reviews`, `PATCH /reviews/{orderReview}`, `GET /reports/sales`, `GET/PUT /settings`, `POST /settings/reset`

## Security Highlights

- **Strict CORS & No Cookie Auth:** Exact origin allow-list (`FRONTEND_APP_URL`, `ADMIN_APP_URL`), `supports_credentials = false`, and `Cache-Control: no-store` on all authenticated and private guest routes.
- **Private Receipt Storage:** Payment proofs are stored off the public webroot and streamed only after token or admin authorization.
- **Tiered Rate Limiting:** Separate throttle profiles for admin login, password changes, heavy admin mutations, quote OTPs, guest actions, public catalog, and AI chat.
- **Production Hardening:** `APP_DEBUG=false`, locked `.env` permissions, Nginx dotfile/PHP-in-storage blocks, and daily scheduled token pruning via `php artisan schedule:run`.

## Verification

```bash
php artisan test --compact
php vendor/bin/pint --test
composer audit
```

> `phpunit.xml` isolates all Pest tests on in-memory SQLite so running tests never modifies your configured MySQL/local database.

## Deployment (AWS EC2 CI/CD)

Pushes to `main` run `.github/workflows/deploy-ec2.yml`:
1. **Test job:** Installs Composer dependencies on PHP `8.4` and runs the full Pest test suite (`php artisan test`).
2. **Deploy job:** Connects to AWS EC2 over SSH and executes `/usr/local/bin/islasource-deploy` (pulls `main`, installs `--no-dev` dependencies, runs `migrate --force`, rebuilds Laravel caches, restarts `php-fpm` and `islasource-queue.service`, and verifies local `/up` health check).

Required GitHub Actions repository secrets: `EC2_HOST` and `EC2_SSH_KEY`.
