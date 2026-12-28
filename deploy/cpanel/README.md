# Reserve Fund Plans on cPanel: www.reservefundplans.com.au (no Node.js)

Apache serves the pages (plain HTML, CSS and JavaScript, the same site as the Vercel version).
PHP handles the quote form and sends the email from website@reservefundplans.com.au over SMTP
(mail.reservefundplans.com.au, port 465, SSL), logging in like a mail app. The password is kept in a
settings file in your home folder, never in public_html.

This zip contains:

- `public_html/`: the whole website (pages, images, the `.htaccess` rules and the form in `api/`)
- `reservefundplans-config.sample.php`: the settings file for the form
- this README

## 1. Back up and clear public_html

1. cPanel → **File Manager** → open `public_html` (the folder for reservefundplans.com.au).
   Tip: File Manager → **Settings** → tick **Show Hidden Files**, so you can see `.htaccess`.
2. Select everything inside it **except** `.well-known` and `cgi-bin` (if present), **Compress** it to a
   backup zip, and move that zip to your home folder.
3. Delete the old files from `public_html` (keep `.well-known` and `cgi-bin`).

The old site is WordPress. Its database is not touched, and the backup zip lets you put the files back
(see "Going back" below).

## 2. Upload the site

1. Upload `reservefundplans-cpanel.zip` to your **home folder** (the folder that contains `public_html`).
2. Right-click → **Extract**. The site lands in `public_html`, and `reservefundplans-config.sample.php`
   and this README land next to it in the home folder.

## 3. Settings for the form

1. In your home folder, rename `reservefundplans-config.sample.php` to **`reservefundplans-config.php`**
   (it must stay in the home folder, NOT inside public_html).
2. Edit it and fill in:
   - `smtp_pass`: the password of the website@reservefundplans.com.au mailbox
     (`smtp_host`, `smtp_port` and `smtp_user` are already filled in)
   - `recaptcha_secret`: your reCAPTCHA **secret** key (the same one you put in Vercel as
     RECAPTCHA_CHECKBOX_SECRET_KEY)
   - `to`: who receives the quote requests, e.g. `'rfplans@rfplans.com.au'` (several: separate with commas).
     Left empty, they go to the website@ mailbox.
3. Right-click `reservefundplans-config.php` → **Change Permissions** → `600` (only your account can read it).

## 4. HTTPS and reCAPTCHA

- cPanel → **SSL/TLS Status**: `reservefundplans.com.au` and `www.reservefundplans.com.au` need a valid
  certificate (run AutoSSL if not). The site sends everyone to https://www.reservefundplans.com.au.
- Google reCAPTCHA admin (google.com/recaptcha/admin) → your key → Settings → **Domains**: make sure
  `reservefundplans.com.au` is listed (www is covered automatically). Without it the tickbox shows an error.

## 5. Check

- https://www.reservefundplans.com.au/ shows the site; `http://` and the address without `www` go to it.
- https://www.reservefundplans.com.au/api/quote/ shows
  `"recaptchaSecretKeySet":true,"emailDelivery":"smtp","missing":[]`.
  If it says `"configFound":false`, the settings file was not found. Put `reservefundplans-config.php` in your
  home folder (or in `public_html/api/_lib/`, which is blocked from the web) and reload.
- https://www.reservefundplans.com.au/api/quote/?check=mail logs in to the mailbox (sends nothing) and shows
  `"ok (logged in)"` for the route that works, or the error for each route
  (e.g. `auth-password 535` = wrong password). If the mail hostname is blocked from PHP, the form uses the same
  mail server via localhost, then PHP mail().
- Send a test from the Request a Quote page (tick "I'm not a robot") and check the inbox.
  If sending fails, the reason is in `public_html/error_log` (or cPanel → **Errors**), e.g.
  `SMTP send failed (auth-password 535)` = wrong mailbox password.
  If it sends but does not arrive: cPanel → **Track Delivery**, and **Email Deliverability**
  (SPF and DKIM for reservefundplans.com.au should both be valid).

## Updating later

Upload the new zip to the home folder and **Extract**, choosing to overwrite. Your
`reservefundplans-config.php` is not in the zip, so the settings are kept.

## Going back

Delete the new files from `public_html` and extract the backup zip from step 1 into it.

The form needs PHP 7.4 or newer (cPanel → **MultiPHP Manager**; 8.1 or newer recommended).
The building photos load from Unsplash's image service (images.unsplash.com), as on Vercel.
