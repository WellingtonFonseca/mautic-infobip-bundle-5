---
name: infobip-manage-templates
title: Manage Infobip SMS templates
description: List, inspect, create/edit, clone, publish/unpublish and delete Infobip SMS templates. Every write is simulated first (dryRun), shown to the user, and applied only after their yes. Delete is refused while a campaign uses the template.
---
# Manage Infobip SMS templates

## When to use
The user wants to see, create, change, copy, publish, unpublish or delete an Infobip SMS template. Writes change data; none of these tools sends an SMS.

## You need
- For a new template: `name`, the number (`infobipNumberId`) and the `text`.
- For an existing one: its `id` (find it in step 1).

## Steps
1. Find it. Call `infobip_list_sms_templates` (filters: `numberId`, `published`, `search`; page while `page * limit < total`). Show `id`, `name`, number, `text`, published.
2. Inspect. Call `infobip_get_sms_template` `{"id": <id>}`. Show text, variables, `canEdit`/`canDelete` and `campaignUsages` (null = you cannot view campaigns).
3. Pick the action and ALWAYS simulate first with `"dryRun": true` (it is the default):
   - Create or edit: `infobip_save_sms_template`. Without `id` it needs `name`, `infobipNumberId` (published number from `infobip_list_numbers`) and `text`. With `id` only the fields you send change. The report shows `template` and, on edit, `changes` {field: {from, to}}.
   - Clone: `infobip_clone_sms_template` `{"id": <id>}`. Creates an UNPUBLISHED copy; the original stays.
   - Publish / unpublish: `infobip_set_sms_template_published` `{"id": <id>, "isPublished": true|false}`. Only published templates can be used to send.
   - Delete: `infobip_delete_sms_template` `{"id": <id>}`. The report has `wouldDelete` and `usages` (campaigns using it).
4. Show the report in plain words (what will be created/changed/deleted; for edits the old and new values). Ask: "Apply it? Reply yes or no." Stop and wait. Never apply in this same message, even if the user says "just do it".
5. In the user's next message: `no` ends the recipe, nothing was written. `yes`: call the SAME tool with the SAME arguments and `"dryRun": false`, once only (clone and create make one more record per call; after an error, check with step 1 before retrying).
6. Delete only: if `wouldDelete` is false, or the real call is refused, the template is in use. List the campaigns in `usages` and tell the user to change them first. Never try another way around it. If `usages` is null, say the list is hidden because the user cannot view campaigns.

## Verify
Call `infobip_get_sms_template` `{"id": <id>}` (for delete, `infobip_list_sms_templates` and confirm it is gone) and report the new state.

## On error
- Permission error (create, edit or delete on the template): tell the user which access is missing.
- Number not found, not published or not visible: pick another from `infobip_list_numbers`.
- Template not published cannot send: publish it (steps 3 to 5) before using the recipe `infobip-send-sms`.
