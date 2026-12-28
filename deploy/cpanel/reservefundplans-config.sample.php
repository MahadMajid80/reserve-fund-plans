<?php
/*
  Reserve Fund Plans website settings (the quote form).

  HOW TO USE
  1. Put this file in your HOME folder (the folder that contains public_html) and rename it to
     reservefundplans-config.php
  2. Fill in smtp_pass and recaptcha_secret below (everything else is already filled in).
  3. Never put this file inside public_html.
*/
return [
    // Who receives the quote requests. One address, or several separated by commas.
    // Leave empty to send them to the website@ mailbox itself.
    'to' => '',

    // The sender shown on the email. Must be a real mailbox on this hosting account.
    'from' => 'website@reservefundplans.com.au',
    'from_name' => 'Reserve Fund Plans website',

    // SMTP: the same settings as a mail app (cPanel → Email Accounts → Connect Devices).
    'smtp_host' => 'mail.reservefundplans.com.au',
    'smtp_port' => 465,              // 465 = SSL/TLS
    'smtp_user' => 'website@reservefundplans.com.au',
    'smtp_pass' => '',               // the website@ mailbox password

    // Google reCAPTCHA v2 "I'm not a robot" SECRET key (the secret one, not the site key).
    // Leave empty to switch the check off.
    'recaptcha_secret' => '',
];
