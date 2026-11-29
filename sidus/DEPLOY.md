# Putting Sidus on IONOS

Target: `https://sidus.1111masterclass.com`, IONOS web space (contract 108730348), folder `/sidus`. Needs Apache with rewriting, and PHP 7.4 or newer with SQLite (PDO).

## Build

```
node tools/build-sidus.mjs
```

This writes `sidus/site/`. Upload exactly these into `/sidus` on the web space:

- `index.php`
- `api.php` (films, files and approvals)
- `s3.php` (Object Storage for screeners)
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
   - `mail_from`, `notify`, `contact`: an address on the domain. **Set `mail_from` and `site_url`**: without them Sidus cannot confirm that applicants own the email address they typed, and the admissions page shows a warning.
5. **Check the PHP version** for the subdomain in IONOS (7.4 or newer).
6. **Create the admin.** Open `https://sidus.1111masterclass.com/`. It redirects to `/setup`. Dylan enters the setup code, his name, email and a password of at least 12 characters. The page then closes for good.
7. **Empty `setup_token`** in `config.php`.

## Object Storage for screeners

Documents, stills and press packs are stored in `/sidus-data/files`, outside the website. Screeners are films of several gigabytes: the web space does not accept uploads that large, so they go to Object Storage, which keeps everything at IONOS.

1. In IONOS, create an Object Storage bucket (for example `sidus-screeners`). Keep it private: no public access.
2. Create an access key for it. IONOS shows a key and a secret.
3. In `/sidus/config.php`, fill in `s3`: the endpoint and region IONOS shows for the bucket, the bucket name, the key and the secret. Type the key and secret there, on the server, only: never in a chat, an email or the repository.
4. Open `/admin`, find **Storage**, and press **Check the connection**, then **Allow uploads from this site**. The second button lets browsers on `sidus.1111masterclass.com` send screeners straight to the bucket, in parts, through addresses that expire after an hour.

Without Object Storage, screeners are kept in the data folder too, but only up to the size PHP accepts (shown on the Storage panel).

## Sample content

The fictional sample films and actors are shown next to real ones while `sample_content` is `true` in `config.php`. Set it to `false` once real films are online.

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

Run the build and upload `index.php`, `api.php`, `s3.php`, `app.html` and the `fonts/` folder. Replace the whole `fonts/` folder: delete what is in it on the server first, because font files are renamed from time to time. Keep `config.php` and `/sidus-data` as they are: they hold the members.
