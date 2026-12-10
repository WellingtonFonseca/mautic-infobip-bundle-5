---
name: infobip-recover-statuses
title: Recover Infobip SMS statuses stuck without a delivery report
description: Count the SMS sends stuck without a delivery report (dryRun), confirm with the user, ask Infobip for their status and explain the counts. Needs the "Recover SMS statuses" permission.
---
# Recover Infobip SMS statuses stuck without a delivery report

## When to use
Many SMS stay `pending` or `sent` long after sending (delivery reports did not arrive, e.g. the webhook was down). Same as the `infobip:sms:recover` command. To investigate ONE failed SMS use `infobip-sms-troubleshoot` instead. WRITES: updates the send log and fires the status-changed event; a real run calls Infobip.

## You need
- The window `maxAgeHours` (how far back to look). Ask the user; suggest 24. Allowed range 1-48 hours: sends older than that are NOT recovered.
- The user must have the "Recover SMS statuses" permission of the Infobip matrix.
- Optional: the access `infobip:sends:viewother` to list sends of other users (step 1 and Verify). Without it step 1 shows only the user's own sends; the dry run does not need it.

## Steps
1. See the scope: `infobip_list_sms_sends` `{"status": "pending"}` and `{"status": "sent"}` (set `from` = today minus `maxAgeHours`, as Y-m-d, so the count matches the window; other filters `to`, `number`, `template`; use `infobip_sms_send_filter_options` for valid values). Show how many are stuck and from when.
2. Simulate: `infobip_recover_sms_sends` `{"maxAgeHours": <n>, "dryRun": true}`. Infobip is NOT called, nothing changes. It answers `candidates` and `numbers`.
3. Show them in plain words: "<candidates> sends on <numbers> numbers would be checked at Infobip." Ask: "Recover them? Reply yes or no." Stop and wait. Never run it in this same message.
4. On yes call `infobip_recover_sms_sends` `{"maxAgeHours": <n>, "dryRun": false}`. A real run makes at most 10 Infobip calls per request. While `truncated` is true, call again with `"afterId": <nextAfterId>` and the SAME `maxAgeHours` and `"dryRun": false` (changing them breaks the cursor). Stop when `truncated` is false.
5. Explain the totals: `asked` (sends checked), `applied` (status updated), `unknown` (Infobip has no status for them), `skippedNumbers`/`skippedSends` (numbers or sends that could not be checked because the number's API key lacks the `sms:logs:read` permission: Infobip answers 403; unpublished numbers are not candidates at all), `errors`, `remaining`.

## Verify
Repeat step 1 (needs `infobip:sends:viewother` to see other users' sends) and compare: fewer `pending`/`sent`. Open a case with `infobip_get_sms_send` `{"id": "<sendId>"}` if the user wants detail.

## On error
- Permission error: the user needs the "Recover SMS statuses" permission; tell them.
- `errors` > 0 or skipped numbers: get the numbers of the stuck sends with `infobip_list_sms_sends` (field `number`), then run `infobip_test_number` on each (see `infobip-onboard-number`); the key probably lacks `sms:logs:read`.
- Never retry from the start after a partial run: continue with `afterId`, or run the dry run again to see what is left.
