# Testing the cPanel package locally

The package is tested under real Apache + PHP, laid out like cPanel:

- `/home/rfpuser/public_html` = the unzipped `public_html/`, with `AllowOverride All` (so `.htaccess` applies)
- `/home/rfpuser/reservefundplans-config.php` = the settings file, pointing at the test mail server:
  `smtp_host` `127.0.0.1`, `smtp_port` `2525`, `smtp_secure` `none`, `smtp_local_fallback` `false`,
  `smtp_pass` `test-password`, `to` `office@example.com, second@example.com`
- Apache on http :8080 and https :8443 (any self-signed certificate)

Then:

```bash
node deploy/cpanel/test/smtp-catch.mjs &    # local mail server that requires the mailbox login
node deploy/cpanel/test/test-cpanel.mjs     # 123 checks: pages, redirects, 410s, headers, blocked files, the form, the email
```
