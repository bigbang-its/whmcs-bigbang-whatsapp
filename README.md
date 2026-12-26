# BIGBANG WhatsApp for WHMCS

A free, open-source addon that connects WHMCS to the official WhatsApp Business Platform (Meta Cloud API). Chat with your clients from the admin area, send reminders for invoices, domains and services, and run template campaigns. Built and maintained by [BIGBANG ITS](https://its.ae), UAE.

## Features

- **Conversations**: read and answer WhatsApp messages in the WHMCS admin area, with text, images, files and voice notes
- **Reminders** for due invoices, overdue invoices, domains and services, plus a welcome message. Each one is off until you turn it on.
- **Campaigns** with your approved Meta templates, sent now or on a schedule, to filtered clients, chosen clients or a list you upload
- **Templates**: fetch them from Meta, or create one and submit it for approval
- **Delivery reports**: sent, delivered, read, failed and skipped, with CSV and JSON export
- **Client choices**: clients pick which messages they get, in the client area, in English or Arabic
- **Opt-out**: a reply of STOP or UNSUBSCRIBE blocks the number straight away
- **Appointments** with reminders 60, 30 and 10 minutes before
- **Optional AI**: a writing assistant and an automatic reply agent, with your own OpenAI or Anthropic key. Off by default.
- **Sandbox mode** for Meta's test number

## What you need

- WHMCS 8.6 or later, or 9.x, with the WHMCS cron running every 5 minutes
- PHP 8.1 or later with curl, mbstring and zip
- HTTPS on your WHMCS address
- Your own Meta app with WhatsApp, a WhatsApp Business account and a phone number registered on the Cloud API
- Optional: ffmpeg at `/usr/bin/ffmpeg`, to send voice notes recorded in the browser

Meta charges you directly for the messages you send. If you use the AI features, OpenAI or Anthropic charges you too.

## Installation

1. Copy this folder to `modules/addons/bigbang_whatsapp` in your WHMCS folder. The folder must be named `bigbang_whatsapp`.
2. In the admin area, open the **Addon Modules** page and activate **BIGBANG WhatsApp**.
3. Click **Configure**, choose which admin roles may use it, and save.
4. Open **Addons > BIGBANG WhatsApp > Settings** and enter the WABA ID, Phone Number ID, access token, app secret and a verify token.
5. In your Meta app, open **WhatsApp > Configuration** and enter the callback URL shown in Settings, with the same verify token. Subscribe to `messages`, `message_template_status_update` and `account_update`.
6. Click **Test connection**, then open **Templates** and click **Refresh from Meta**.
7. Try it with **Sandbox** on first. While it is on, messages go only to the numbers you list.

If your clients use a different number for WhatsApp, add a client custom field of type Text Box with "WhatsApp" in its name. That number is used first, and the account phone number is the fallback.

## Sending rules

- Meta requires people to agree before you message them on WhatsApp. Collecting that consent is your responsibility, including for lists you upload.
- Marketing campaigns reach only clients who switched on "Offers & news" in the client area. If you already have their consent, you can change that in Settings.
- Outside the 24 hours after a customer's last message, Meta accepts approved templates only.
- Each client gets one automatic reminder a day at most. If several are due, the nearest one goes out.
- If Meta reports a problem with your account, automatic sending pauses and WHMCS emails your admins.

## Privacy

- Messages, phone numbers and delivery statuses are stored in your WHMCS database. Mention WhatsApp in your privacy policy.
- The access token, app secret and AI key are encrypted with WHMCS's own encryption.
- Files from chats are not stored on your server. They are fetched from Meta when an admin opens them, and Meta deletes them after a limited time.
- Images and videos you upload for a template header are placed in the public `media` folder, because Meta downloads them from there.
- Nothing goes to an AI provider until you save a key. After that, the drafts you rewrite are sent to it, and so are conversations when the reply agent or appointment detection is on. Client account data is included only if you tick that option.
- An AI reply can be wrong. Try the agent on your own number first, using **Restrict to numbers**.
- A webhook call without Meta's valid signature is refused.

## Removing the module

Deactivating keeps your data. To remove everything, deactivate the module, delete the folder, and delete the tables that start with `mod_bbwa_`.

## Support

Open an issue on GitHub, or contact BIGBANG ITS at [its.ae/contact-us](https://its.ae/contact-us/). Help with installation is free.

## Licence

MIT. See [LICENSE](LICENSE). This is an independent module. It is not affiliated with or endorsed by WHMCS, Meta or WhatsApp.
