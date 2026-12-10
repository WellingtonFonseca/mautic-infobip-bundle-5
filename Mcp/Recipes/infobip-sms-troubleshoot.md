---
name: infobip-sms-troubleshoot
title: Find out why an Infobip SMS failed
description: List the SMS sends of a contact, open the failed one, explain the status and error in plain words and suggest the next step. Read-only.
---
# Find out why an Infobip SMS failed

## When to use
The user says an SMS did not arrive, or `infobip_send_sms` answered `sent: false`. Read-only: nothing is sent or changed.

## You need
- The contact id, or the `sendId` / Infobip message id when you already have it (then go to step 3).
- Without a contact: filter all sends with `infobip_list_sms_sends` (needs permission to view all sends): `status` (e.g. `failed`), `number`, `template`, `campaign`, `source`, `from`/`to` (Y-m-d), `search`. Valid values: `infobip_sms_send_filter_options`. Then go to step 3.

## Steps
1. Call `infobip_list_contact_sms_sends` with `{"contactId": <id>}` (page with `start`/`limit` if `total` is larger than the page).
2. Show the recent sends: id, date, status, number, text start. Pick the one the user means (latest `failed` by default); ask when it is unclear.
3. Call `infobip_get_sms_send` with `{"id": "<send id or message id>"}`. Read `status`, `error`, the history, `report` and `responseBody` (raw provider answer, may hold the provider's error code).
4. Explain in plain words, no jargon:
   - `pending`: accepted, no delivery report yet. Wait a few minutes and check again.
   - `sent`: left Infobip, the phone has not confirmed yet.
   - `delivered`: it arrived. The problem is not delivery.
   - `failed`: the provider or operator refused it: immediately (credentials, balance, sender not allowed) or later (operator/phone). Use `error`, `report` and `responseBody` to say why.
   - `not_sent`: the campaign step is in test mode or paused, so the SMS was held and not sent. No error is expected. Not a refusal by the plugin.
5. Suggest the next step by cause:
   - Invalid or unreachable phone: fix the contact phone (or use `phone`) and send again with the recipe `infobip-send-sms`.
   - Contact under do-not-contact for SMS: do not retry; the contact opted out.
   - Account or number error (credentials, balance, sender not allowed): an admin must fix the Infobip number or account; list it with `infobip_list_numbers`.
   - Temporary failure (pending too long, operator error): retry later with the recipe `infobip-send-sms`.
   - Many sends stuck in `pending`/`sent` without report: use the recipe `infobip-recover-statuses`.
   Do not resend by yourself; sending needs the user's yes in that recipe.

## Verify
After the user fixes something and a new SMS is sent, run steps 1 and 3 again and confirm the new status.

## On error
- Contact or send not found: check the id with the user.
- Permission error: the user needs permission to view all Infobip sends and the contact; tell them.
