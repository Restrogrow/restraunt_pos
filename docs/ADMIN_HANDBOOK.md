# RestroGrow admin handbook

**Private: for the RestroGrow team only.** It's in the private GitHub repo and in **Super Admin › Tools › Admin handbook**. The public website can't serve it: `.htaccess` blocks every `.md` file and the `docs/` folder. No passwords, keys or tokens go in this file. It only says where each one is set.

Last updated: 16 October 2026.

---

## 1. Quick links

| What | Live | Local (XAMPP) |
|---|---|---|
| Marketing website | https://restrogrow.com | http://localhost/menuwebsite/ |
| Restaurant admin login | https://restrogrow.com/main/admin/login.php | http://localhost/menuwebsite/main/admin/login.php |
| Super Admin | https://restrogrow.com/main/superadmin/login.php | http://localhost/menuwebsite/main/superadmin/login.php |
| Super Admin dashboard | https://restrogrow.com/main/superadmin/dashboard.php | http://localhost/menuwebsite/main/superadmin/dashboard.php |
| My to-do | https://restrogrow.com/main/superadmin/todo.php | http://localhost/menuwebsite/main/superadmin/todo.php |
| Demo restaurant (Create / Reset) | https://restrogrow.com/main/superadmin/demo_restaurant.php | http://localhost/menuwebsite/main/superadmin/demo_restaurant.php |
| Blog (posts, keywords, starter posts) | https://restrogrow.com/main/superadmin/blog.php | http://localhost/menuwebsite/main/superadmin/blog.php |
| Email (settings, jobs, test send) | https://restrogrow.com/main/superadmin/email.php | http://localhost/menuwebsite/main/superadmin/email.php |
| Email book | https://restrogrow.com/main/superadmin/email_book.php | http://localhost/menuwebsite/main/superadmin/email_book.php |
| Admin handbook (this file) | https://restrogrow.com/main/superadmin/handbook.php | http://localhost/menuwebsite/main/superadmin/handbook.php |
| Features list | https://restrogrow.com/main/superadmin/features.php | http://localhost/menuwebsite/main/superadmin/features.php |
| **One-tap demo (private link)** | **https://restrogrow.com/demo** | http://localhost/menuwebsite/demo/ |
| Demo restaurant's website | https://restrogrow.com/spice-garden-indiranagar | http://localhost/menuwebsite/spice-garden-indiranagar |
| Partner app in the browser (public, linked from the homepage) | https://restrogrow.com/app-demo/ | http://localhost/menuwebsite/app-demo-local/ |
| Staff app in the browser (on the demo restaurant) | https://restrogrow.com/staff-app-demo/app/ | http://localhost/menuwebsite/staff-app-demo-local/app/ |
| Super Admin app in the browser (your real login) | https://restrogrow.com/superadmin-app-web/app/ | http://localhost/menuwebsite/superadmin-app-web-local/app/ |
| Health check (for UptimeRobot) | https://restrogrow.com/main/api/health.php?check=orders | |
| Demo video (public, 24 MB) | https://restrogrow.com/demo-video.mp4 (file `demo-video.mp4` in the repo root; replace the file to change it) | http://localhost/menuwebsite/demo-video.mp4 |
| Our profiles and listings | LinkedIn, Instagram, X, YouTube, Product Hunt, Medium, Trustpilot, SoftwareSuggest, AlternativeTo: see section 11 | |
| GitHub (private) | https://github.com/Restrogrow/restraunt_pos (branch `main`) | |
| Hosting | Hostinger hPanel (database `u509616587_restrogrow`) | XAMPP, database `menuwebsite_db` (root, no password) |

---

## 2. The demo restaurant

**Spice Garden Indiranagar** (restaurant ID `RESSGI002`) is the restaurant we show to people. It's a full, realistic restaurant:
- 54 dishes in 9 menus, with photos, descriptions, calories and sizes. Breakfast is served 8:00–11:30 and thalis at lunch only.
- Veg and non-veg subcategories, bestsellers with offer prices, and today's specials.
- 15 tables in Ground Floor, Rooftop and Private Dining. 5 staff and 40 customers.
- About 1,200 orders over six weeks (busier at weekends, slowly growing).
- **Live orders right now**: 2 new website orders waiting to be accepted, food cooking, orders ready, and tables served and calling the waiter.
- Upcoming table bookings and 4 coupons.
- GST 5% with a GSTIN on the bill, delivery by distance (₹8 per km, 7 km radius), minimum order ₹199 and packaging ₹20.

### Logins (password for all: `demo`)

| Who | Username / email | Opens |
|---|---|---|
| Owner | `demo` | Full admin dashboard |
| Manager | `neha@spicegardenindiranagar.com` | Manager dashboard |
| Waiters | `ravi@spicegardenindiranagar.com`, `imran@spicegardenindiranagar.com` | Waiter dashboard (calls, active orders, POS) |
| Kitchen | `suresh@spicegardenindiranagar.com`, `lakshmi@spicegardenindiranagar.com` | Chef dashboard (KOT screen) |
| Coupons to try on the website | `WELCOME50`, `SPICE20`, `WEEKEND15` (TREAT40, SAVE75, FEAST150 apply by themselves in the cart) | |

### Showing the demo
- **`/demo`** is a private page with every app and direct links to its main screens: owner dashboard (37 pages), staff screens, customer website (12 pages), Partner app (13 screens), Staff app (manager / waiter / chef screens), customer app. Nobody needs to type anything. Signed in to Super Admin, it also shows a **Team only** part: the Super Admin app, the panel, the Email book. Super Admin › Tools › **All demos** opens it.
- `/demo?go=admin` (or `manager`, `waiter`, `chef`) logs straight in; add `&page=ordersPage` (any dashboard page) to open that page. Handy as a link in a WhatsApp message.
- Partner app demo links: `/app-demo/app/?screen=pos` (home, orders, pos, menu, kitchen, tables, waiter-calls, bookings, customers, reports, loyalty, logs, settings) log in by themselves. Staff app links: `/staff-app-demo/app/?as=waiter&screen=tables`.
- The app demos are web builds with a fixed folder, so this PC uses the `-local` copies (gitignored) and `/demo` picks the right one by itself.
- `/demo` is **not linked from any public page**, and it's marked `noindex`, so search engines won't show it. Share it only with people you're pitching to.

### Keeping it clean
- Anyone with the link can log in, so the demo account **can't** change its password, login or email, payment-gateway keys, currency or timezone, upload a logo or QR, or rename the restaurant (the name is the website address).
- **WhatsApp never sends** from the demo restaurant. Sends report success but nothing goes out (`waSend()` in `main/config/whatsapp_engine.php`).
- Everything else (orders, menu, settings) visitors can change. A reset undoes it:
  - **Super Admin › Tools › Demo restaurant › Reset demo** (about 10–30 seconds).
  - Press **Reset demo** before showing it to someone too: that also makes "today" fresh (new orders waiting, food cooking). No cron is used for this, by choice. `main/cron/reset_demo_restaurant.php` exists if that ever changes.
  - Local: `php main/database/seed_demo_restaurant.php`.
- All of this is one file: `main/config/demo_restaurant.php`. The menu data, the logins and what the demo is allowed to do are all there.
- Photos: `main/assets/demo_restaurant/` (Wikimedia Commons, credits in `/demo-credits.txt`, which must stay public because of the CC licences).
- **First time on a new server:** after deploying, open [Super Admin › Tools › Demo restaurant](https://restrogrow.com/main/superadmin/demo_restaurant.php) and press **Create demo**. It also removes the old "Spice Garden Demo" (`RESDEMO01`) if that was created earlier. Done on the live site on 17 Oct 2026.

---

## 3. Accounts and roles

| Type | Stored in | Logs in at | Lands on |
|---|---|---|---|
| Super Admin | `super_admins` | `/main/superadmin/login.php` | Super Admin dashboard |
| Restaurant owner | `users` (one row per restaurant) | `/main/admin/login.php` | `main/views/dashboard.php` |
| Multi-branch owner | `branch_admins` + `branch_restaurant_links` | same login | `main/views/branches.php` |
| Staff (Manager, Waiter, Chef) | `staff`, log in by email or phone | same login | manager, waiter or chef dashboard |
| Delivery rider | none (QR link) | `main/delivery/rider-page.php` | |
| Customer | `customers`, WhatsApp OTP | `/{restaurant-slug}/login` | restaurant website |
| Partner app | owner or staff login | Android app "Restrogrow Partner" | |

- **Super Admin accounts:** no screen creates them. Add a row to `super_admins` with a `password_hash()` bcrypt hash. The local database has one, `sujay`. Check the live one in phpMyAdmin.
- **Forgot password (Super Admin):** the reset link always goes to **sujaysarraf55@gmail.com** (hard-coded in `main/superadmin/forgot_password.php`) and lasts 5 minutes.

### Local test logins (local database only, from the seed scripts)

| Login | Password | What |
|---|---|---|
| `sg_owner` | `Owner@123` | Spice Garden chain owner: Koramangala, HSR Layout and the Indiranagar demo |
| `sg_koramangala`, `sg_hsr` | `Branch@123` | Branch admins |
| `<manager\|waiter\|chef>.<kor\|hsr>@spicegarden.test` | `Staff@123` | Staff at those branches |
| `demo` | `demo` | The demo restaurant (§2) |
| `admin` | see local setup | Old "Demo Restaurant" (`RES001`) from the schema seed |

Re-create everything with `php main/database/seed_multibranch_demo.php` (this also rebuilds the demo restaurant and links it to `sg_owner`). Loyalty demo data: `php main/database/seed_loyalty_demo.php RESSGI002`.

---

## 4. Emails and contacts

| Address | Used for |
|---|---|
| **support@restrogrow.com** | Public contact on the website (footer, contact section, about, loyalty and policy pages, Google structured data). Fallback restaurant email on policy pages. Shown by the chatbot, on the dashboard's Renew button, in the "contact support" message for online renewal, and in the "send login details" WhatsApp text in Super Admin. |
| **restrogrow@gmail.com** | Default email sender (SMTP login) in `main/config/email_config.php`, unless `.env` sets another. Allowed to sign in to Super Admin with Google. |
| **sujaysarraf55@gmail.com** | Super Admin password-reset links (hard-coded) |
| **teamrestrogrow@gmail.com** | Team Google account. The Google Cloud organisation for Google Business is `teamrestrogrow-org` (project `restrogrow-gmb`). |
| asfluencernandkishor@gmail.com | Default "To" in Super Admin › Settings › Email check (test sender) |
| admin@restrogrow.com | Web-push VAPID "subject" default (`VAPID_SUBJECT`). Not a real inbox. |
| demo@restrogrow.invalid | Email of the demo restaurant (a deliberately undeliverable address) |
| Phone on the website | +91 63775 68749 |

**Staff roles:** Admin (full dashboard), Manager (everything except staff and settings), Waiter (floor: tables, POS, table orders; no online delivery / takeaway orders), Chef (kitchen), **Cashier** (billing counter: orders incl. online, POS, payments, customers, tables, riders and cash; no reports, menu, staff or settings), **Delivery rider** (own deliveries only). Permissions: `main/config/authorization_config.php`; Cashier and Delivery are added to `staff.role` on first use (`main/config/staff_roles.php`). Demo: `kavita@spicegardenindiranagar.com` / `demo`.

**Delivery riders** (plan and status: `docs/RIDER_PLAN.md`): switched on per restaurant in **Settings › Delivery › "We deliver with our own riders"** (off by default; while off, Delivery › Riders, the Delivery rider staff role, Assign rider and the apps' Riders tile are hidden and the server refuses rider actions; the QR link for outside riders always works). Staff with the role "Delivery rider" log in to the Staff app or the website and see only their deliveries (Picked up → On the way → Delivered, cash on delivery, live location for the customer). The owner or a manager assigns deliveries in Order details or Delivery › Riders (also More › Riders in both apps), and settles the riders' cash there. "Riders can pick open deliveries themselves" is a switch on that page. The old QR link stays for outside riders. Demo riders: `arjun@spicegardenindiranagar.com` / `demo`.

**Blog: Super Admin › Tools › Blog** (`main/superadmin/blog.php`, API `blog_api.php`, engine `main/config/blog_engine.php`, public pages `blog/*.php`). Write posts (editor with images, cover, categories, tags), schedule or publish, and get a live SEO score with a Google preview; "Fill with AI" and "Write a draft with AI" use Gemini. The **Keywords** tab is the keyword plan: add searches to rank for (or AI ideas), see which posts cover them and which have no post yet, and start a post from a keyword. Public: `restrogrow.com/blog`, `/blog/<post>`, `/blog/category/<name>`, `/blog/feed.xml`, `/sitemap-blog.xml` (listed in robots.txt). Uploaded images go to `main/uploads/blog/` on the server (not in git). Always read AI drafts and add real experience before publishing.

**Getting a new post indexed.** Publishing or updating a post submits it to **IndexNow** by itself (`main/config/indexnow.php`), which tells Bing, Yandex, Seznam and Naver in one call; the save response says whether it went. The site's key is made on first use, kept in `main/uploads/cache/indexnow/` (per server, not in git) and served at `restrogrow.com/<key>.txt`. **Google is the manual part** — it dropped sitemap pings in 2023 and its Indexing API only takes job postings and live videos, so a new post waits for the next crawl of `sitemap-blog.xml` unless someone opens Search Console › URL Inspection, pastes the URL and presses **Request Indexing**. Do that once per post on the day it goes live; `docs/BLOG_KEYWORD_PLAN.md` keeps the list of URLs waiting for it.

**See every email: Super Admin › Tools › Email book** (`main/superadmin/email_book.php`). All emails full size, grouped by who gets them, with when and why each is sent, and what's still needed to switch sending on (green when done). It is made live from the sending code, so it is always up to date.

**Manage everything in Super Admin › Tools › Email:**
- **All emails:** every email (32 previews of 21 types) as it really looks, who gets it, when and what starts it, how many went out in 30 days, and **Send me a test** for any of them. Type your address once at the top.
- **Sent log:** every email sent, failed or waiting, with View and Send again (reset links are never kept).
- **Settings & jobs:** the sending account, a plain test email, each email type on/off, and whether the two scheduled jobs (cron) are running (green "Running" means they ran in the last 30 / 45 minutes).

**How email is sent:**
- Google Workspace SMTP (`smtp.gmail.com:587`, TLS) with an App Password, through the built-in client in `main/config/email_config.php`. Limit: 2,000 emails a day per Workspace user.
- `main/config/mail_engine.php` makes every email: one branded design (RestroGrow for owners; the restaurant's name, logo and phone for customers, sent as "Spice Garden via RestroGrow" with replies going to the restaurant).
- Every email goes into the `email_outbox` table and is sent seconds later, after the page has answered, so checkout never waits. Failed ones are retried 3 times (after 10, 20, 30 minutes).
- Date-based emails (trial ending, renewal, payment received, gift emails, booking reminders) are made by an hourly check: the email cron, or any open dashboard if the cron isn't there.
- Different emails can come from different addresses via `MAIL_FROM_BILLING`, `MAIL_FROM_ALERTS`, `MAIL_FROM_ORDERS`, `MAIL_FROM_ACCOUNTS`, `MAIL_FROM_SUPPORT` and `MAIL_FROM_SALES` (each must be an alias of the SMTP user in Google Admin). `MAIL_TEAM` is where new leads and signups go.
- On a local PC, `MAIL_SINK_DIR=<folder>` in `.env` saves emails as .html files instead of sending them.
- The full list of emails and their timing is in `docs/EMAIL_PLAN.md` and on the All emails tab.

**Who gets what (short version):**
- Owners: welcome, trial and renewal reminders, payment received, invoices, new-device login, support replies, password resets, optional morning report.
- RestroGrow team: new signups, contact-form and chatbot leads. Contact-form visitors get "we got your message".
- Customers: order confirmed, order updates (takeaway / delivery), e-bill, table bookings, account welcome, password reset, loyalty gifts (only if they don't get WhatsApp).
- The restaurant: a "new order" email for every order.

---

## 5. Super Admin panel

Sidebar groups, and what each page does:
- **Overview:**
  - Dashboard: totals and recent activity.
  - Analytics: MRR estimate, paying vs trial, trial-to-paid, churn, 12-month charts.
- **Restaurants:**
  - Restaurants: search, detail drawer, feature switches per restaurant, bulk actions, create a restaurant and send its login on WhatsApp.
  - **Access** (button on each restaurant row): which dashboard sections that restaurant gets. Each section has a switch, and sections with several pages have a chip per page, so you can give e.g. Loyalty Studio but not WhatsApp. Ready sets: Everything, POS only, Online ordering, Loyalty & Growth only. Sections: POS billing, Kitchen (KOT), Online orders, Tables & QR, Reservations, Inventory, Customers, Staff, Payments, Reports & analytics, **Loyalty & Growth** (Loyalty Studio plus the whole Growth menu: WhatsApp, WhatsApp ordering, AI manager, segments, referrals, growth reports), Offers, Marketing, Google & SEO, Delivery, Feedback, Website design. Always on: Dashboard home, Menu, Orders, Settings, Profile.
    - Off means the page is gone from their sidebar and home shortcuts, and the APIs that belong only to that page answer 403 (Partner and Staff app included). APIs other sections share (orders, menu, customers, KOT, POS saving) stay open, so nothing else breaks.
    - Saved in the `restaurant_access` table (created by itself) as the list of what's OFF; no row = everything on. The restaurant sees the change on its next page load.
    - To add a new dashboard page to it: add the page id (and any API used only by that page) in `accessModules()` in `main/config/access_control.php`.
    - **Customers too:** a switched-off section also stops on the restaurant's website and in its automations. Loyalty Studio off = no points, stamps, cashback, rewards, VIP, phone card or referral gifts (website, POS, autopilot); Referrals off = no referral gifts; Scratch card, Wallet and Complete your meal leave checkout; Combos & deals, Today's special, Bestsellers (badges and offer prices) and Offer filters leave the menu; Coupons off = only personal reward codes still work; Reservations and Catering pages go back to the menu and their forms refuse; WhatsApp off = no automatic gifts or campaigns; WhatsApp ordering off = the bot stays quiet; AI manager off = no morning report. Code: `accessPageOn()` in `main/config/access_control.php`, called from each feature's settings function. The restaurant's own settings are kept, so switching the section back on brings everything back as it was.
    - Meal plans and Photo gallery keep their own switches on the row, as before.
    - **Apps follow it too** (Partner 1.2.0, Staff 1.0.3, Super Admin 1.1.2): `get_session.php` sends the switched-off pages as `access_off` and the apps re-read it every 20 seconds, so a section switched off in Super Admin leaves the app's tabs, More menu and home shortcuts within about 20 seconds, with no new app. A screen that is already open shows "Not switched on". Mapping app screen → dashboard page: `utils/access.js` (same file in `app/` and `staff-app/`). The Super Admin app has the same editor: restaurant › Features › **Dashboard sections**.
  - Renewals: plans ending soon, payment link, WhatsApp reminder, extend.
  - Menus from photos: Gemini reads a photo of a paper menu.
  - Branch admins, and Coupons across all restaurants.
- **Growth:**
  - Leads: website contact form, with stages and notes.
  - Chat leads: from the website's AI chatbot.
  - Support tickets, and Announcements to restaurants.
- **Money:** Subscriptions, Payments, Payment links (PhonePe), Settlements, Invoices & GST (monthly CSV) and the Invoice generator.
- **System:**
  - Security & activity: logins, blocked IPs, audit log.
  - Platform health: database, disk, WhatsApp queue, backups.
  - Settings: trial days, prices, auto-renewal, our business name, GSTIN, email, phone and address, GST %, invoice prefix, email test, database tools.
  - Error monitor.
- **Tools:**
  - My to-do: the jobs only you can do (keys, approvals, cron, DNS).
  - Blog: posts, keyword plan (paste the researched plan from `docs/BLOG_KEYWORD_PLAN.md`), categories, SEO and AI writing help; **Add 10 starter posts** puts the ready-written posts in as drafts.
  - Email book: every email full size, who gets it, when and why.
  - Email: every email with previews and test sends, the sent log, on/off per email, cron status.
  - Admin handbook: this file, plus every other doc in the repo.
  - Features: every feature, where it is and what it needs.
  - **Usage & sign-ups** (Super Admin › Tools, or "What they use" in a restaurant's menu): every restaurant's plan, last login, orders and share of features used; per restaurant all 46 features as Using / Used before / Only looked / Never touched / Switched off with counts and dates, logins (owner/staff, app/web), pages opened and what to talk to them about; and the sign-up funnel (opened → code → verified → named → account → menu → first order). Page opens are counted from 18 Oct 2026 (`dashboard_usage`). Code: `config/usage.php`, `superadmin/usage.php`; add a new feature to `usFeatures()`.
  - Undo design: pick the look of the Undo box restaurants see after deleting something (try each one live first). Deleting a menu item, menu or subcategory, a staff member, a customer, a booking, an area, a table (one or many), a coupon, a combo, a stock item or a payment method no longer asks "Are you sure?": it disappears at once and a floating box offers **Undo** for 6 seconds (Ctrl+Z works too). The real delete is sent only when the time is up, or straight away if the page is closed; if the server refuses, the item comes back with the reason. Four looks (Dark pill, Countdown ring, Snackbar, Floating glass) can be tried live and picked in Super Admin › Tools › **Undo design** (`sa_settings` `undo_design`, default Dark pill). Code: `main/assets/js/rg-undo.js` (`rgUndo({ html, hide, request, onDone })`).
  - Demo restaurant: reset or remove the demo.

Code: `main/superadmin/dashboard.php` (sidebar around line 190, one `<div class="menu-item" data-page="…">` per tab plus a matching `<div id="…Page" class="page">`). It's backed by `api.php` and `api_platform.php`; newer pages load through `sa-platform.js`.

---

## 6. Integrations: what's set up and what's missing

Settings live in `main/.env` on each server (never in git; `main/.env.example` lists every key).

| Integration | `.env` keys | Status | Needed for |
|---|---|---|---|
| Database | `DB_HOST_*`, `DB_NAME`, `DB_USER`, `DB_PASS` | ✅ Working | Everything |
| Email (Google Workspace SMTP) | `SMTP_*`, `MAIL_FROM_*`, `MAIL_TEAM` | ⚠️ Local: test mode (`MAIL_SINK_DIR`). Live: set `SMTP_ENABLED=true` + an App Password, then Super Admin › Email › Settings & jobs › Send test. Add SPF, DKIM, DMARC (My to-do). | Every email (Super Admin › Tools › Email) |
| PhonePe | `PHONEPE_*` | ⚠️ Test mode with demo credentials. Production merchant credentials missing. Each restaurant's own keys are in `users`. **Plan renewals use only RestroGrow's own `PHONEPE_CLIENT_ID` / `SECRET`** (never a restaurant's keys); without them renewal is demo mode and activates nothing. **India only:** restaurants in other countries get no PhonePe at all ("contact support"). | Online payment, wallet top-up, VIP, subscription renewal and payment links |
| WhatsApp via RepeatGrow (shared number) | `REPEATGROW_API_URL`, `REPEATGROW_API_KEY`, `REPEATGROW_OTP_TEMPLATE_*`, `REPEATGROW_GIFT_TEMPLATE` | ⚠️ API key set (live key). Local API URL is a placeholder. `REPEATGROW_GIFT_TEMPLATE` is missing. Numbers get the restaurant's own country code (+977 Nepal …); `REPEATGROW_DEFAULT_COUNTRY_CODE` only when the country is unknown. | Customer OTP login, loyalty gifts, campaigns |
| Connect RepeatGrow (each restaurant's own number) | `REPEATGROW_CONNECT_URL`, `REPEATGROW_CLIENT_ID`, `REPEATGROW_CLIENT_SECRET`, `WA_KEY_SECRET` | ❌ The RepeatGrow side isn't built (contract: `docs/REPEATGROW_CONNECT.md`). The button stays hidden until the client ID and secret are set. | One-click template creation |
| Google Maps | `GOOGLE_MAPS_API_KEY` | ❌ The local key is invalid. Without it, address search falls back to OpenStreetMap. | Address autocomplete, delivery map |
| Gemini AI | `GEMINI_API_KEY`, `GEMINI_MODEL` | ✅ The local key works (since 16 Oct; local PHP needs `AI_CAINFO` because the antivirus re-signs HTTPS). Check the live key. | Menus from photos, website chatbot, SEO AI, blog AI, WhatsApp AI ordering, AI manager, AI review replies |
| Google Business Profile | `GOOGLE_GBP_CLIENT_ID`, `GOOGLE_GBP_CLIENT_SECRET`, `GOOGLE_PLACES_API_KEY` | ⏳ Places key set. The OAuth client and Google's API approval are pending (`docs/GOOGLE_BUSINESS_TODO.md`). Shows "Coming soon" until then. | Reviews, replies, posts, insights |
| Google Search Console | `GOOGLE_SEO_CLIENT_ID`, `GOOGLE_SEO_CLIENT_SECRET` | ✅ Set | Dashboard › SEO |
| Continue with Google (sign-in) | `GOOGLE_LOGIN_CLIENT_ID/SECRET`, else the GBP or Search Console client | ✅ Uses the Search Console client. The OAuth client must list `https://restrogrow.com/main/api/google_login_callback.php` (and the localhost one), and the consent screen must be **In production** with email/profile/openid scopes | Owner/staff login, customer login on every restaurant website, Partner app login |
| Web push (browser alerts) | `VAPID_*` (optional) | ✅ Keys generate themselves into `push_vapid` | New-order alerts in the browser |
| Apple and Google Wallet cards | `GOOGLE_WALLET_*`, `APPLE_*` | ❌ Missing. The buttons stay hidden. | Loyalty card on the phone |
| Sentry | `SENTRY_DSN` | ✅ A default DSN is built into `config/sentry.php` | Error tracking |
| Borzo (local riders) | `BORZO_API_TOKEN`, `BORZO_CALLBACK_SECRET`, `BORZO_ENVIRONMENT`, `BORZO_COD` | ⏳ Client ID 119672, test token in hand. Test orders **334124** and **334125** made through the integration on 29 Nov 2026 — email those to api.in@borzodelivery.com for the production token. **Three things still to do:** put the keys in the live `main/.env`; set the Callback URL to `https://restrogrow.com/webhooks/borzo` in Borzo Cabinet › Integration and copy its Callback Secret Key across; and **ask Borzo to switch cash collection on** (`taking_amount` answers `not_allowed`, so `BORZO_COD=0` and cash-on-delivery orders are kept away from Borzo until they enable it). | Order details › Delivery › Borzo rider; books by itself on accept / ready |
| Shiprocket Quick (local riders) | `SHIPROCKET_EMAIL`, `SHIPROCKET_PASSWORD`, `QUICK_DELIVERY_WEBHOOK_TOKEN` (optional) | ⏳ API user made (KYC done). Add the API password to the live `main/.env`, recharge the wallet, then Super Admin › Quick delivery › Test connection and switch restaurants on. Pincodes come from the map pin (Geoapify key, else OpenStreetMap). | Order details › Delivery › Shiprocket Quick rider; the second company when Borzo finds no rider |
| Cron by URL | `CRON_SECRET_KEY` | ❌ Not set (crons run through the command line instead) | Running crons through a URL |
| Other | `APP_URL`, `HEALTH_CHECK_KEY`, `RECONCILE_SECRET`, `TRUSTED_PROXY_IPS` | ❌ Not set (defaults are used) | Links in messages, detailed health check |

Not used: reCAPTCHA, Cloudinary (images are stored in the database and served by `main/api/image.php`), analytics tags. Geoapify is deprecated.

---

## 7. Server, deploy and cron jobs

- **Deploy:** push to `main` and Hostinger deploys restrogrow.com automatically (there are no GitHub Actions). Every push is a production change: test locally first, and only push when the owner says "push".
- **Live database:** new tables and columns create themselves on first use. The live database never ran `local_schema_upgrade.sql`, so new code must add any missing column or table itself, outside a transaction. Example: POS Pay failed on 15 Oct 2026 until `posEnsureBillColumns()` was added.
- **When "it creates itself" doesn't:** `rgHasColumn` / `rgEnsureOnce` keep their "this column exists" notes in `main/tmp/schema_cache_<hash>.json`, one file per database. Two things used to make those notes lie, both fixed 9 Nov 2026 — they were kept in a single file for the whole installation, so the local copy and the server described each other; and an ensure whose `ALTER` failed was still recorded as done, because these functions catch their own errors (an ensure may now return `false` to say it did not succeed). **After restoring a dump, delete that database's cache file:** the schema changed under the same name, so the notes describe migrations that have not actually run. If a column is missing and the code that should add it looks right, check this first.
- **A behind-schema database does not announce itself.** On 9 Nov 2026 the only symptom of a missing `orders.delivery_zone_id` locally was that every website order was refused, with a message naming neither the column nor the order that was lost. When something fails for no visible reason, read `error.log` for `Unknown column` or `doesn't exist` before anything else.
- **Sign-up:** every "Start free trial" opens `login.php?tab=signup`. Three steps: phone + WhatsApp code (or Google), restaurant name + type of place + city, email + password (no username or confirm password; a username is made from the restaurant name). The owner is signed in and lands on the dashboard with the tour. Owners can also log in with their phone number (only when exactly one owner has it). Trial length is one setting everywhere: Super Admin › Settings › trial days (sign-up page, homepage, FAQ and About read `main/api/public_info.php`). A cloud kitchen starts with dine-in off.
- **First day:** a "Get your restaurant ready" card on the dashboard home (menu, tables with one-tap T1–T10, logo + hours, share the website, team, first order) that ticks itself off from the restaurant's data, and an animated product tour with small screenshots (`main/assets/images/tour/`, retake them from the demo when screens change). Both are saved per restaurant on the server (`onboarding_state`), so they never ask twice; Help › Take the tour / Setup guide bring them back. Code: `config/onboarding.php`, `api/onboarding.php`, `assets/js/onboarding.js`.
- **Follow-up (hourly with the email cron):** a phone that asked for the code but never made an account becomes a lead in Super Admin › Leads and the team gets an email; setup reminder emails on day 1, 3 and 7 while the guide isn't done (`setup_nudge`). WhatsApp welcome and reminders go from RestroGrow's number only once the approved templates `REPEATGROW_WELCOME_TEMPLATE` ({{1}} first name, {{2}} restaurant, {{3}} dashboard link, {{4}} website link) and `REPEATGROW_SETUP_TEMPLATE` ({{1}} first name, {{2}} restaurant, {{3}} next step, {{4}} dashboard link) are set in `.env`.
- **Staying signed in:** dashboard, Super Admin and app logins last 400 days and renew themselves once a day while used (`SESSION_KEEP_SECONDS` and `keepSessionCookieFresh()` in `main/config/session_config.php`), so nobody sees "Session expired" in normal use. Logging out still ends it at once. Before 18 Oct 2026 every login ended after 24 hours.
- **Crons** (hPanel › Advanced › Cron Jobs › Custom). `<HOME>` is the folder shown in hPanel › File Manager,
  which on this account is `/home/u509616587/domains/restrogrow.com/public_html`.
- **⚠ Always `/opt/alt/php82/usr/bin/php`, never `/usr/bin/php`.** On this server `/usr/bin/php` is **PHP 7.3**
  while the site runs **8.2** — a cron pointed at it dies on syntax it cannot parse, printing nothing and
  writing nothing, so Super Admin can only say "Never ran". **Every one of the eleven jobs sat dead that way
  until 29 Nov 2026**, which is why WhatsApp, emails, scheduled orders and the rest only ever happened while
  somebody had a dashboard open. hPanel's **PHP** radio button hard-codes the 7.3 path, so always pick
  **Custom** and type the full command. `main/db_connection.php` now refuses to run under PHP 7 on the
  command line and says so, rather than failing silently. Hostinger builds live in `/opt/alt/php52…php86`;
  if the site's PHP version is ever changed, change these commands to match.

| Job | Command | When | Status |
|---|---|---|---|
| WhatsApp sending | `/opt/alt/php82/usr/bin/php <HOME>/main/cron/whatsapp_dispatch.php` | every 5 min | check it's added |
| Loyalty gifts | `/opt/alt/php82/usr/bin/php <HOME>/main/cron/loyalty_autopilot.php` | daily 09:00 | check it's added |
| Scheduled orders | `/opt/alt/php82/usr/bin/php <HOME>/main/cron/activate_scheduled_orders.php` | every 5 min | check it's added |
| Meal-plan deliveries | `/opt/alt/php82/usr/bin/php <HOME>/main/cron/generate_subscription_deliveries.php` | daily 05:00 | check it's added |
| Emails (reminders, retries) | `/opt/alt/php82/usr/bin/php <HOME>/main/cron/email_dispatch.php` | every 10 min | Super Admin › Email › Settings & jobs shows if it runs |
| AI manager morning report | `/opt/alt/php82/usr/bin/php <HOME>/main/cron/owner_brief.php` | every 15 min | Super Admin › Email › Settings & jobs shows if it runs |
| Quick delivery riders, Borzo and Shiprocket (book due rides, follow live ones, catch a missed webhook) | `/opt/alt/php82/usr/bin/php <HOME>/main/cron/quick_delivery.php` | every 2 min | Super Admin › Quick delivery shows when it last ran |

- **Pages that set things up when opened.** Some setup runs the first time a Super Admin page is opened, not from a migration. On the live site all of these were done on 17 Oct 2026. Open them again after a fresh database or a new server:

| Open | What it sets up | Live |
|---|---|---|
| [Dashboard](https://restrogrow.com/main/superadmin/dashboard.php) | Adds the database speed indexes (`main/config/db_indexes.php`, once per version; the 15-minute cron does it too) | ✅ 17 Oct 2026 |
| [My to-do](https://restrogrow.com/main/superadmin/todo.php) | Creates `sa_todos` and fills it with the owner's jobs; new jobs in the code appear on the next visit | ✅ 17 Oct 2026 |
| [Demo restaurant](https://restrogrow.com/main/superadmin/demo_restaurant.php) | Press **Create demo** (later **Reset demo**) | ✅ 17 Oct 2026 |
| [Blog](https://restrogrow.com/main/superadmin/blog.php) | Press **Add starter posts** (10 drafts); Keywords › *Add many at once* with the block from `docs/BLOG_KEYWORD_PLAN.md` | ✅ 17 Oct 2026 |
| [Email](https://restrogrow.com/main/superadmin/email.php) | Creates `sa_settings` (email on/off switches, job status) | ✅ 17 Oct 2026 |

- **Uptime:** UptimeRobot keyword monitor on `/main/api/health.php?check=orders`, looking for `"status":"ok"`.

---

## Smart QR Menu kit orders

- Sold on https://restrogrow.com/qr-menu-ordering/ (QR Menu ₹1,999, QR Ordering ₹4,999, extra standees ₹99, add-ons).
  The buyer pays ₹500 (or everything) to RestroGrow's PhonePe; the rest is collected when the standees are delivered.
- Every paid booking emails the team and appears in **Super Admin › QR kit orders**: WhatsApp the buyer for their menu
  photos and logo, set the status (Menu being built → Standees sent → Delivered), tick "Balance collected".
- "Not paid" lists people who started and didn't finish, to call back.
- **"Make your menu" on that page** reads a visitor's menu photo with Gemini (`GEMINI_API_KEY`) and shows it working on a
  phone in seconds. Limits: 4 an hour / 10 a day per visitor, 300 a day for the whole site (`QR_MENU_AI_DAILY` in
  `main/.env` changes it). If Gemini is down or the limit is hit, the visitor gets "Send on WhatsApp" instead.
  Dish photos come from the photo library on the server (the `images/` folder, same as Super Admin's menu import);
  a dish with no matching photo just shows without one. More photos in `images/` = more dishes with pictures.
  See **The dish photo library** below.
- **Separate QR kit dashboard:** https://restrogrow.com/main/qrkit/ (local: http://localhost/menuwebsite/main/qrkit/).
  Make a login for a sales or delivery person in Super Admin › QR kit orders › Dashboard logins; they see only these
  orders (numbers, chart by day, To do / Delivered / Cancelled / Not paid, search, CSV, status, balance, notes).
  Switch a login off there to lock them out.

## The dish photo library

Both Super Admin › Menu import and "Make your menu" give each imported dish a photo from `images/` on the server
(30-odd folders, a few thousand photos). `images/` itself is too big for git and is copied to each server by hand.

- **The catalogue is in git, so nothing has to be done on the live server.** `git pull` brings
  `main/uploads/cache/menu-images/catalogue.json` with it and menu import uses it straight away. It is one of the
  only things under `main/uploads/` that is tracked: the photo library is the same everywhere, so building it once
  saves every server half an hour and a few hundred Gemini calls.
- **Only after adding photos to `images/`**, on whichever machine has the new photos:
  `php main/tools/build_menu_image_catalogue.php`, then commit the changed `catalogue.json`.
  (`--status` to see where it is, `--all` to start over.) Gemini reads the library and writes down what each photo
  is of: the dish, what it is made of, and the other names it is sold under, Hindi and Devanagari included.
  Progress is saved after every batch, so it is safe to stop and re-run, and a second run only costs the photos
  added since. A few thousand photos take roughly half an hour.
- **Photos whose file name says nothing** (`NSS09821.JPG`) are looked at rather than read: the picture itself goes to
  Gemini. `--no-vision` skips them.
- **A photo in `images/` that the catalogue has never seen still works**, by its file name alone — so new photos are
  usable the moment they are copied up, and the build only sharpens them.
- **Without the catalogue everything still works**, just less well: matching falls back to the file name, which can
  tell a momo from a roti but not "Kaju Katli" from a cashew barfi.
- **How a dish gets its photo** (`main/includes/menu_image_matcher.php`): the catalogue is searched for photos of
  that dish — never limited to one folder, and anything made of the wrong thing (a chicken momo for "Veg Momo") is
  dropped outright — then Gemini picks one of the shortlist, or none. A dish it isn't sure about is left without a
  photo on purpose: no photo reads as "not set up yet", the wrong photo reads as a broken product.

## Rooms (hotel / lodge), for support

- **Switch on:** the restaurant's Settings › Ordering › Rooms (or "Switch on" on the Rooms page). Off by default.
  Super Admin › Restaurants › Access › Rooms switches the whole thing off for that restaurant, website included.
- **Set up:** Rooms › Room types (price, guests, how many rooms, **room numbers**, photos), then Rooms › Settings
  (times, cancellation, house rules, extra bed, room tax, bill title / prefix / note, room service).
- **Daily use:** Bookings tab (Confirm / Decline, Check in → pick the room, Check out → the bill opens), Calendar tab
  (who is in which room), Bill (extras, discount, advance, company GSTIN, Print / PDF, Send on WhatsApp, Mark paid).
- **Room service:** Rooms › Room service QR › Print all, one code in each room. "Make new QR codes" if old prints get
  out (the old ones stop working). "Add to my room bill" only works for the guest checked in to that room, with the
  phone number the room was booked with. Those orders are marked paid when the stay is marked paid.
- **Room tax (India):** "GST for hotel rooms" = 5% up to ₹7,500 a night, 18% above, shown as CGST + SGST. The owner
  should confirm the rate with their CA; they can pick "My own rate" or "No tax on rooms" instead.
- **Bill numbers:** prefix + 1, 2, 3 per restaurant, given the first time a bill is opened. A paid bill can't be
  changed; "Mark unpaid" first.
- **"How many rooms" is not decoration.** `room_count` caps bookings for those nights on the website *and* in the
  dashboard — `add_booking` refuses with "Only N room(s) of this type are free for those nights". An owner who has
  four of a room but left it at 1 will lose the other three, and so will the staff taking a walk-in. Check it first
  when someone reports "it won't let me book".
- **"Only N left" on the website** shows only when the type has more than one room (5 Nov 2026). A guest house whose
  room type is one room reads "Available", not "Only 1 left" every day of its life.
- **Photos when the owner can't reach the dashboard:** an API key with Read rooms / Change rooms can add them —
  `GET /api/v1/rooms`, then `POST /api/v1/rooms/{room_id}/photos` with a data URL or https link. The photo is written
  by the same code the Rooms page uses, so it survives later edits; nothing else may write `room_types.photos`.
- **Code:** `main/config/rooms.php`, `main/api/rooms_admin.php`, `main/api/rooms_public.php`,
  `main/assets/js/rooms-studio.js`, `main/website/rooms.php`, `main/website/room_bill.php`,
  `main/mcp/tools/rooms.php`. Rules in `AGENTS.md`.

## 8. What the product does: status

**✅ Built and working:**
- Customer website and QR ordering (dine-in, takeaway, delivery, scheduled orders), live order tracking, scratch cards, customer accounts.
- POS and kitchen tickets (KOT) with printing.
- Tables and live floor map, reservations, waiter calls.
- Rooms for hotels / lodges (switch on per restaurant in Settings › Ordering; Super Admin › Access › Rooms can block it):
  booking requests, calendar of every room, room bills (GST, extras, advance; print, PDF, WhatsApp link), room service
  QR codes (food on the room bill), policies and house rules, occupancy / ADR / RevPAR reports. See "Rooms" below.
- Delivery zones, map and rider page.
- Catering, and meal plans and subscriptions (switch on per restaurant in Super Admin).
- Coupons, offers, combos, upsell, today's specials, bestsellers, wallet.
- Inventory Studio, Marketing Studio (posters, videos, captions, calendar), referrals, customer segments, reports.
- Browser push alerts, multi-branch, SEO page.
- Super Admin panel.
- **Partner app 1.1.6** (Android, `com.restrogrow.app`, built locally as an APK) and its browser demo.
- Growth › **WhatsApp ordering (AI)** and **AI manager** (morning report), staff roles **Cashier** and **Delivery rider** (own riders switch), every automatic **email** (Super Admin › Email / Email book).
- **Blog** at restrogrow.com/blog with keyword plan, SEO tools, AI help and 10 ready-written starter posts.
- **Country defaults:** new restaurants get their country's currency, time zone and tax; WhatsApp goes to their country code; PhonePe is India-only.

**⏳ Built, waiting on setup:**

| Feature | What's missing |
|---|---|
| Loyalty Studio and Growth › WhatsApp | RepeatGrow templates approved, `REPEATGROW_GIFT_TEMPLATE`, crons added |
| Connect RepeatGrow | RepeatGrow side not built, plus the client ID and secret |
| Google Business | Google Cloud OAuth client, Google API approval, a Business Profile |
| Wallet cards | Apple and Google Wallet credentials |
| PhonePe live | Production credentials |
| Email | SMTP app password and real sender addresses on the server |
| Menus from photos, AI chatbot, AI replies | A valid Gemini key |

**📝 Planned (researched, not built):**
- From `docs/AI_TODO.md`: smart upsell, demand forecast, review replies and complaint summary, menu helpers, AI phone agent (the WhatsApp ordering assistant and the owner's summary are built, see above).
- From `docs/IMPORTANT_TODO.md`: Swiggy / Zomato / ONDC orders in the POS (#4), custom access per staff member (#5), restaurants outside India, Nepal first (#6: time zone everywhere, Nepal VAT bills, +91 links, Google showing INR, Nepali language, eSewa / Khalti).
- From the README roadmap: birthday bonus points, group cart, PDF/Excel reports, multi-language website, automated backups.

---

## 9. Partner app (Expo, `app/`)

- Expo SDK 57. The release APK is built locally (JDK 17 and Android SDK in `C:\Users\INDIA\dev`): run `./gradlew assembleRelease` in `app/android`. Copies are kept on the Desktop as `RestroGrow-Partner-<version>.apk`.
- Version is in `app/app.json` and `app/android/app/build.gradle` (now 1.2.0, versionCode 20). Staff app 1.0.3 (versionCode 4), Super Admin app 1.1.2 (versionCode 4); same two files in their folders.
- **Browser demo:** `app/demo/mockApi.js`, `app/demo/fixtures.json`, `app/demo/DemoDeepLink.js` (the `?screen=` links). Rebuild with `EXPO_PUBLIC_DEMO=1 EXPO_BASE_URL=/app-demo/app npx expo export --platform web --output-dir ../app-demo/app` and, for this PC, `EXPO_BASE_URL=/menuwebsite/app-demo-local/app … --output-dir ../app-demo-local/app` (in Git Bash also add `MSYS_NO_PATHCONV=1`).
- **Staff app in the browser:** in `staff-app/`, `EXPO_PUBLIC_DEMO_LOGIN=1 EXPO_BASE_URL=/staff-app-demo/app npx expo export -p web --output-dir ../staff-app-demo/app` (local: `/menuwebsite/staff-app-demo-local/app`). It uses the real demo restaurant; the login shows Manager / Waiter / Chef buttons and `?as=` / `&screen=` links work (`staff-app/demo/DemoDeepLink.js`).
- **Super Admin app in the browser:** in `superadmin-app/`, `EXPO_BASE_URL=/superadmin-app-web/app npx expo export -p web --output-dir ../superadmin-app-web/app` (local: `/menuwebsite/superadmin-app-web-local/app`). Real Super Admin login only.
- Browser builds of the Staff and Super Admin apps talk to the site they are opened from (`config/api.js`); phone builds still use restrogrow.com.
- Restaurant settings the app can edit are saved through `main/api/app_settings.php`. It saves only the fields it's sent; only the owner or a branch admin can use it.

### Super Admin app (`superadmin-app/`) and Staff app (`staff-app/`)

- **Super Admin app** (v1.1.2, `com.restrogrow.superadmin`): the Super Admin panel on a phone. Overview, restaurants (plan filters, 360 page, plan / features / password / OTP lock), renewals, support tickets, leads, chatbot, payments, **payment links, coupons, branch admins**, announcements, security, activity log, health, settings. Menus, settlements, the invoice generator and the error monitor open the web panel **inside the app**, already signed in. Code and details: `superadmin-app/README.md`.
- **Stays signed in:** `main/superadmin/app_auth.php` gives each phone a device token (only its hash is stored, table `sa_app_tokens`, 90 days from last use). It is cleared on sign-out, when the super admin is deactivated, or when their password changes.
- **Notifications:** new / updated tickets, new leads, and a daily "plans ending soon". The app checks itself (every minute while open, about every 15 minutes in the background), there is no push server. Switches are in the app's Settings.
- **Staff app** (v1.0.3, `com.restrogrow.staff`): for waiters, chefs and managers, built from the Partner app. Details: `staff-app/README.md`.
- Both APKs are built locally like the Partner app (`./gradlew assembleRelease` in `superadmin-app/android` or `staff-app/android`; the Desktop copies are `RestroGrow-SuperAdmin-<version>.apk` and `RestroGrow-Staff-<version>.apk`). They are signed with the debug key because they are for our own use, not the Play Store. If the build runs out of memory, close other programs and use `--max-workers=2`.
- After changing the server side (`app_auth.php`, `api.php`), push first: the installed apps talk to restrogrow.com.

---

## 10. Where things are written down

| Doc | What |
|---|---|
| `README.md` | Product overview, features, local setup, `.env`, deploy, structure |
| `docs/ADMIN_HANDBOOK.md` | This file |
| `docs/REPEATGROW_CONNECT.md` | The contract for the Connect RepeatGrow button |
| `docs/GOOGLE_BUSINESS_TODO.md` | Google Business setup steps |
| `docs/AI_TODO.md` | Researched AI features, not built |
| `docs/IMPORTANT_TODO.md` | The bigger features: built (#1 WhatsApp AI ordering, #2 AI manager) and queued (#4 Swiggy/Zomato, #5 custom access, #6 restaurants outside India) |
| `docs/FEATURES.md` | Every built feature, where it is and what it needs; known problems |
| `docs/EMAIL_PLAN.md`, `docs/RIDER_PLAN.md` | How emails and own riders work |
| `docs/BLOG_KEYWORD_PLAN.md` | Researched blog keywords, the first 10 posts and the paste-in block |
| `docs/SCALING_TO_1000_USERS.md`, `docs/CODEBASE_AUDIT_REPORT.md` | Scaling and audit notes |
| `main/docs/*` | Older technical notes (payments, email, QR codes, deployment, XAMPP) |
| `AGENTS.md` | Architecture, routing and conventions for developers and AI coding agents |

All of these can be read in Super Admin › Tools › Admin handbook. None can be opened on the public website.

---

## 11. Where RestroGrow is listed

The four social profiles are the footer icons on every marketing page and, with Product Hunt, the Organization `sameAs` that Google reads (index.html, about/index.html). When a listing is approved, change its status here, and add its link to `sameAs` if it is an official profile page.

| Where | Status (18 Oct 2026) | Link |
|---|---|---|
| Website | Live | https://restrogrow.com |
| LinkedIn | Live | https://www.linkedin.com/company/restro-grow/ |
| Instagram | Live | https://www.instagram.com/restrogrow/ |
| X (Twitter) | Live | https://x.com/restrogrow |
| YouTube | Live | https://www.youtube.com/@RestroGrow |
| Product Hunt | Live | https://www.producthunt.com/products/restrogrow |
| Medium article ("Commission-free online ordering system for restaurants") | Live | https://medium.com/@teamrestrogrow/commission-free-online-ordering-system-for-restaurants-how-to-cut-delivery-app-fees-in-2026-cd740f9fc3ed |
| Trustpilot | Made; not checked yet (Trustpilot's bot check blocked the automated look) | https://www.trustpilot.com/review/restrogrow.com |
| SoftwareSuggest | Submitted, waiting for approval (shows "Unapproved" in the vendor portal, 1–2 days) | Portal: https://www.softwaresuggest.com/vendorsportal/index.php?r=software · after approval probably https://www.softwaresuggest.com/restrogrow |
| AlternativeTo | Submitted, waiting for approval | Profile menu › My submissions |
| Demo video | Live | https://restrogrow.com/demo-video.mp4 |

Copy-paste answers for new directories: `docs/backlinks/BACKLINK_KIT.md` on this computer (not in Git).

---

## 12. Open items

- [x] Live: deploy, then press **Create demo** in Super Admin › Tools › Demo restaurant (17 Oct 2026).
- [x] Live: open the self-setup pages once: dashboard, My to-do, Blog (starter posts + keyword plan), Email (17 Oct 2026, see section 7).
- [ ] Live: confirm the other four crons are added.
- [ ] Live: check `SMTP_ENABLED`, the app password and the `MAIL_FROM_*` aliases.
- [ ] RepeatGrow: approve the WhatsApp templates, set `REPEATGROW_GIFT_TEMPLATE`, and build the Connect side.
- [ ] Google: OAuth client and API approval for Business Profile. Valid Maps and Gemini keys.
- [ ] PhonePe production credentials (live `PHONEPE_CLIENT_ID` / `SECRET` = RestroGrow's account; renewals need them).
- [ ] Restaurants outside India (Royal Sekuwa & Khaja Ghar first): set their time zone and tax in Settings (they signed up before country defaults). My to-do has the steps.
- [ ] Blog: the 10 starter posts and the keyword plan are in (17 Oct 2026). Still to do: review each, add covers, publish 2 a week, request indexing for each (My to-do).
- [ ] Super Admin password reset is hard-coded to one Gmail address. Consider moving it to `.env`.
- [x] `AGENTS.md` updated (no Composer, built-in web push, demo restaurant).
