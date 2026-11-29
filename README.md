# CaptchaLa for Joomla

Privacy-first CAPTCHA plugin for Joomla 4.4, 5 and 6. Most visitors pass
without a puzzle; suspicious traffic gets an interactive challenge. Every
token is verified server-side before Joomla acts on the form.

* Vendor: CaptchaLa — <https://captcha.la/>
* Dashboard: <https://dash.captcha.la/>
* Extension: `plg_captcha_captchala` (shown as **CAPTCHA - CaptchaLa**)
* License: GPL-2.0-or-later (see `LICENSE`)
* Supported: Joomla 4.4, 5.x and 6.x, PHP 8.1 or newer

## Requirements

* A CaptchaLa account: sign up at <https://dash.captcha.la/> (a free plan is
  available) and copy your site's **App Key** and **App Secret**.
* The Joomla server must be able to make outgoing HTTPS requests to
  CaptchaLa.

## Install

1. Download `plg_captcha_captchala-<version>.zip` from the
   [releases page](https://github.com/Captcha-La/captchala-joomla/releases).
   The ZIP already includes the bundled CaptchaLa PHP SDK.
2. In the Joomla administrator, go to **System → Install → Extensions** and
   upload the ZIP.
3. Open **System → Manage → Plugins**, find **CAPTCHA - CaptchaLa**, enable
   it and enter your **App Key** and **App Secret**.
4. Go to **System → Global Configuration → Site** and set
   **Default Captcha** to **CAPTCHA - CaptchaLa**.

Updates are offered through Joomla's own updater
(**System → Update → Extensions**).

### Protected forms

Every Joomla form that uses the site's default CAPTCHA, including:

* user registration
* username reminder and password reset
* contact forms (`com_contact`)

Joomla's core login form has no CAPTCHA field, so it is not covered.

### Settings

| Setting | Description |
|---|---|
| App Key / App Secret | From the CaptchaLa dashboard. The secret stays on the server. |
| Widget mode | Bind to the submit button (recommended), popup, floating badge or inline embed. |
| Language | A BCP-47 tag such as `ja` or `pt-BR`, or `auto` to follow the visitor's browser. |
| Skip CAPTCHA for logged-in users | On by default. |

### Test keys

Public test keys work against the live API without an account and are never
billed:

| Behaviour | App key | App secret |
|-----------|---------|------------|
| Always pass | `test_pass_7f3c9a2e5b18d4f6` | `test_secret_pass_c41e8b0d27a95f3e` |
| Always fail | `test_fail_2d9e6b4a0c7f1835` | `test_secret_fail_9b5f03e7d1a46c28` |

## How it works

* When a protected form renders, the plugin issues a single-use server token
  for the form and adds the CaptchaLa widget.
* The visitor completes the check; the widget puts the pass token into the
  `captchala_token` field and submits the form.
* The plugin validates the token once with the CaptchaLa API through the
  official PHP SDK (MIT, bundled in `vendor/`). A failed check is shown on
  the form and the submission is refused.

## Privacy

The widget script is loaded from the CaptchaLa CDN on pages that show a
protected form. See the privacy policy at <https://captcha.la/en/privacy>.

## Building from source

```sh
VERSION=1.0.1 ./build.sh
# -> release/plg_captcha_captchala-1.0.1.zip
```

Requires PHP and Composer 2.2 or newer.

## Support

* Issues: <https://github.com/Captcha-La/captchala-joomla/issues>
* Email: <supply@captcha.la>
