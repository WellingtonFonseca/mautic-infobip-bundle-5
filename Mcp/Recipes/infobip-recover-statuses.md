---
name: infobip-recover-statuses
title: Recover Infobip SMS statuses stuck without a delivery report
description: Count the SMS sends stuck without a delivery report (dryRun), confirm with the user, ask Infobip for their status and explain the counts. Needs the "Recover SMS statuses" permission.
---
# Recover Infobip SMS statuses stuck without a delivery report

## When to use
Many SMS stay `pending` or `sent` long after sending (delivery reports did not arrive, e.g. the webhook was down). Same as the `infobip:sms:recover` command. To investigate ONE failed SMS use `infobip-sms-troubleshoot` instead. WRITES: updates the send log and fires the status-changed event; a real run calls Infobip.

## You need
- The window `maxAgeHours` (how far back to look). Ask the user; suggest 24.
- The user must have the "Recover SMS statuses" permission of the Infobip matrix.

## Steps
1. See the scope: `infobip_list_sms_sends` `{"status": "pending"}` and `{"status": "sent"}` (filters `from`/`to` as Y-m-d, `number`, `template`; use `infobip_sms_send_filter_options` for valid values). Show how many are stuck and from when.
2. Simulate: `infobip_recover_sms_sends` `{"maxAgeHours": <n>, "dryRun": true}`. Infobip is NOT called, nothing changes. It answers `candidates` and `numbers`.
3. Show them in plain words: "<candidates> sends on <numbers> numbers would be checked at Infobip." Ask: "Recover them? Reply yes or no." Stop and wait. Never run it in this same message.
4. On yes call `infobip_recover_sms_sends` `{"maxAgeHours": <n>, "dryRun": false}`. A real run makes at most 10 Infobip calls per request. While `truncated` is true, call again with `"afterId": <nextAfterId>` and the SAME `maxAgeHours` and `"dryRun": false` (changing them breaks the cursor). Stop when `truncated` is false.
5. Explain the totals: `asked` (sends checked), `applied` (status updated), `unknown` (Infobip has no status for them), `skippedNumbers`/`skippedSends` (numbers or sends that could not be checked, e.g. number unpublished or without a key), `errors`, `remaining`.

## Verify
Repeat step 1 and compare: fewer `pending`/`sent`. Open a case with `infobip_get_sms_send` `{"id": "<sendId>"}` if the user wants detail.

## On error
- Permission error: the user needs the "Recover SMS statuses" permission; tell them.
- `errors` > 0 or skipped numbers: run `infobip_test_number` on those numbers (see `infobip-onboard-number`).
- Never retry from the start after a partial run: continue with `afterId`, or run the dry run again to see what is left.
