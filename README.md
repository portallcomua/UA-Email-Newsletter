# UA Email Newsletter

Standalone WordPress email campaign plugin by UAServer.

- WordPress 6.0+
- PHP 7.4+
- Text domain: `ua-email-newsletter` (translation-ready)
- GitHub Releases updater
- Reusable email templates
- Paste recipient lists or upload TXT/CSV/LOG/MD files
- Clean noisy text down to unique email addresses
- AJAX batch sending with progress and per-recipient report
- Independent **Email розсилка** module inside UA Project Manager when both plugins are active

Repository: https://github.com/portallcomua/UA-Email-Newsletter  
Website: https://uaserver.pp.ua/

## Installation

Download the ZIP from the latest GitHub Release and install it through **Plugins → Add New → Upload Plugin**.

## Recipient cleanup

Paste text containing email addresses or choose a text/CSV file, then press **Очистити від мотлоху**. The plugin extracts valid addresses, lowercases and deduplicates them, places the clean list in the recipient field, and clears the selected file.

## Sending

Messages are sent in small AJAX batches through WordPress `wp_mail()`. Successful queueing by WordPress does not guarantee inbox delivery; configure and test a reliable SMTP provider.
