---
name: infobip-onboard-number
title: Set up and publish an Infobip number
description: Create the number, have the user paste the API key in the Mautic screen, test the connection, publish and then send a test SMS. Every write is simulated first and applied only after the user's yes.
---
# Set up and publish an Infobip number

## When to use
The user wants to add a new Infobip sender number, or finish setting up one that is not published yet. The API key is NEVER handled here: no tool sets or returns it.

## You need
- `name`, `baseUrl` (Infobip base URL of the account) and optionally `sender` and `optOutKeywords`.
- The user's own phone (with country code) for the test SMS.

## Steps
1. Check it does not exist: `infobip_list_numbers` `{"search": "<name>"}`. If it exists, use its `id` and go to step 4 (use `infobip_get_number` to read `hasApiKey`).
2. Simulate: `infobip_save_number` `{"name": ..., "baseUrl": ..., "sender": ..., "dryRun": true}`. Show the report `number`. It will be created UNPUBLISHED and WITHOUT an API key. Ask: "Create it? Reply yes or no." Stop and wait.
3. On yes, call the same tool with the SAME arguments and `"dryRun": false`, once only. Remember the new `id`.
4. API key. `infobip_get_number` `{"id": <id>}`: if `hasApiKey` is false, tell the user to open Mautic at `/s/infobip/numbers/edit/<id>`, paste the API key in the form and save (the key can only be typed there; never ask them to paste it in the chat). Stop and wait until they say it is done, then call `infobip_get_number` again and confirm `hasApiKey` is true.
5. Test the connection: `infobip_test_number` `{"id": <id>}` (dryRun true runs the probe and saves nothing; NO SMS is sent). Read `ok`, `passed`, `failed` and `message`. If `ok` is false, explain which checks failed (usually wrong key, wrong `baseUrl` or missing Infobip permission) and go back to step 4 or fix with `infobip_save_number`. To record the tested permissions on the number, ask the user's yes and repeat with `"dryRun": false` (needs edit access).
6. Publish: simulate `infobip_set_number_published` `{"id": <id>, "isPublished": true, "dryRun": true}`, show `changes`, ask yes/no, then repeat with `"dryRun": false`. WARNING: publishing makes the number LIVE: campaigns and users can send with it from now on. Tell the user before asking yes. Publishing without an API key is refused. Publish BEFORE the test SMS: `infobip_send_test_sms` refuses an unpublished number.
7. Test SMS (needs edit access on numbers). Simulate: `infobip_send_test_sms` `{"id": <id>, "phone": "<user phone>", "dryRun": true}`. Show the phone and the fixed text. Ask: "Send this real test SMS? Reply yes or no." Stop and wait. On yes call again with `"dryRun": false`, once only; never retry after an error (check `infobip_list_sms_sends` `{"source": "test", "number": <id>}` instead; if access is denied, ask the user whether the SMS arrived). Check `ok`; if false show `message` and offer two options: unpublish the number (`infobip_set_number_published` `{"id": <id>, "isPublished": false, "dryRun": true}`, show `changes`, on yes repeat with `"dryRun": false`) or fix the number (step 4/`infobip_save_number`). After unpublishing and fixing, publish again (step 6: new dry run, show `changes`, ask yes, then `"dryRun": false`) and then send ONE new test SMS (step 7: new dry run and a new yes). Until a test SMS returns `ok` true the number is NOT usable yet.

## Verify
`infobip_get_number` `{"id": <id>}`: `published` true, `hasApiKey` true, AND the test SMS of step 7 returned `ok` true. If the test SMS failed or was not sent, the number is not usable yet (unpublish it or fix it, see step 7). Only then the number can be used by the recipes `infobip-manage-templates` and `infobip-send-sms`.

## On error
- Permission error (create or edit on numbers): tell the user which access is missing.
- Publish refused: no API key yet, go to step 4.
- Test SMS refused by Infobip (`ok` false): show `message`; do not resend; unpublish the number or fix it first (step 7).
