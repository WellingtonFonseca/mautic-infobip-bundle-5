---
name: infobip-send-sms
title: Send an SMS to a contact through Infobip
description: Pick the Infobip number and a template (or text), simulate with infobip_send_sms (dryRun), show the final text, wait for the user's yes, then send for real.
---
# Send an SMS to a contact through Infobip

## When to use
The user asks to send an SMS to one contact through Infobip. One contact per run. WRITES: a real send goes to an external service and cannot be undone.

## You need
- The contact id (`contactId`) and a phone on that contact, or a `phone` the user gives.
- Whether the send is for a `campaign` or a `segment` (`origin`; ask the user, step 3).
- A number (sender) and either a published template of that number or a literal text.

## Steps
1. Call `infobip_list_numbers` with `{"published": 1, "limit": 100}` (an unpublished number is refused). The answer is paged: while `page * limit < total`, call again with `page` + 1 so no number is missed. Show `id`, `name`, `sender`. If only one is left, say you will use it; otherwise ask which one. Remember its `id` as `number`.
2. Ask: template or free text? For a template call `infobip_list_sms_templates` with `{"numberId": <id>, "published": 1, "limit": 100}` (follow pages the same way: while `page * limit < total`, request `page` + 1) and show `id`, `name`, `text`. Remember `templateId`. For free text take the exact `text` from the user.
3. Ask: is this send for a `campaign` or a `segment`? Remember it as `origin` (required; no other value).
4. Simulate. Call `infobip_send_sms` with `{"number": <id>, "contactId": <id>, "origin": "<campaign|segment>", "templateId": <id> or "text": "<text>", "dryRun": true}`. Optional `phone` only when the user asked for another phone. Nothing is sent or recorded.
5. Show the user, in plain words: the final `text` (template variables already filled), the destination `phone`, the contact, the number (sender) and the `origin` (campaign or segment). Ask: "Send it? Reply yes or no." Stop and wait. Never send in this same message. Never skip this simulation, even if the user says "just send".
6. In the user's next message: `no` ends the recipe, nothing was sent. `yes` goes to step 7. Anything unclear: ask again.
7. Send for real:
   Call `infobip_send_sms` again with the SAME arguments (including `origin`) and `"dryRun": false`. Call it once only: each call sends a new SMS. Any error after this call (HTTP 500, timeout, no `sendId`) must NEVER be retried: the SMS may already be accepted, a retry duplicates it. Tell the user, then call `infobip_list_contact_sms_sends` for the contact and check its latest send. To create or publish the number or template first, use the recipes `infobip-onboard-number` and `infobip-manage-templates`.
8. Read the answer. `sent: true`: tell the user it was sent (`sendId`, `messageId`). `sent: false`: the provider refused; show `error` and run the recipe `infobip-sms-troubleshoot` with the `sendId`.

## Verify
Call `infobip_get_sms_send` with `{"id": "<sendId>"}` and report its status (`pending` and `sent` are normal right after the send; `delivered` comes later). If access is denied (needs permission to view all Infobip sends), report the `sendId`/`messageId` from step 8 and never resend: it would duplicate the SMS.

## On error
- Contact under do-not-contact for SMS: the tool refuses. Tell the user; do not try another way around it.
- No phone on the contact: ask the user for a phone and repeat from step 4.
- Permission error (edit on the number, view on contact or template): tell the user which access is missing.
- Number not published: pick another published number from step 1.
- Template does not belong to the number or is not published: pick another from step 2.
- Error after the `dryRun: false` call (HTTP 500, timeout, no `sendId`): never retry, never call `infobip_send_sms` again. The SMS may already be accepted. Tell the user and check the contact's latest send with `infobip_list_contact_sms_sends`.
