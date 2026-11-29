# Putting Sidus on IONOS

Target: `https://sidus.1111masterclass.com`, IONOS web space (contract 108730348), folder `/sidus`. Needs Apache with rewriting, and PHP 7.4 or newer with SQLite (PDO).

## Build

```
node tools/build-sidus.mjs
```

This writes `sidus/site/`. Upload exactly these into `/sidus` on the web space:

- `index.php`
- `app.html`
- `.htaccess`
- `fonts/` (the whole folder)
- `config.sample.php` (optional, for reference)

Do not edit `app.html` by hand.

## First install

1. **Remove the old static page.** Delete `/sidus/index.html` left from the first version. (The new `.htaccess` already stops it being served, so this is tidying.)
2. **Upload** the files above, replacing the old `.htaccess`.
3. **Create a data folder outside the site:** `/sidus-data`, next to `/sidus`, not inside it. PHP must be able to write to it. It will hold the member database and sessions.
4. **Create `/sidus/config.php`** from `config.sample.php`:
   - `data_dir`: leave as `dirname(__DIR__) . '/sidus-data'` if the folder is next to `/sidus`.
   - `setup_token`: a new random code of at least 32 characters. Generate it on the Mac (for example `openssl rand -hex 24`) and give it to Dylan directly. Never put it in the repository or in a chat.
   - `mail_from`, `notify`, `contact`: an address on the domain, or leave empty to send no emails.
5. **Check the PHP version** for the subdomain in IONOS (7.4 or newer).
6. **Create the admin.** Open `https://sidus.1111masterclass.com/`. It redirects to `/setup`. Dylan enters the setup code, his name, email and a password of at least 12 characters. The page then closes for good.
7. **Empty `setup_token`** in `config.php`.

## Check after deploying

Signed out, each of these must show the front door or log-in page, never film data, code or a database file:

- `/app.html`
- `/config.php`
- `/config.sample.php`
- `/data/` and `/sidus-data/` (the second should not exist under the site at all)
- `/admin`

Also check:

- `http://` redirects to `https://`.
- The response carries `Content-Security-Policy`, `Strict-Transport-Security`, `X-Frame-Options: DENY`.
- A request for access appears at `/admin`; after approval, that person can log in and sees their own name in the player's watermark.

## Updating later

Run the build and upload `index.php`, `app.html` and the `fonts/` folder. Replace the whole `fonts/` folder: delete what is in it on the server first, because font files are renamed from time to time. Keep `config.php` and `/sidus-data` as they are: they hold the members.
