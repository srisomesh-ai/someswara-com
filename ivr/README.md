# Bharat GPS Tracker: AI call agent dashboard

Admin dashboard for the AI call-receiving system. Step 1 of the build: the dashboard
and a browser test call in Telugu. No phone line yet.

## Use it
1. Open `/ivr` on the site. The first visit asks you to choose the admin password.
2. Settings: paste the Sarvam API key (dashboard.sarvam.ai) and pick a voice.
3. Overview: tap **Talk to the agent here**, allow the microphone, and speak after the
   agent's greeting. Pause for about a second and the agent replies.

## How a test call works
Browser microphone → `api.php` → Sarvam speech-to-text → Sarvam chat model → Sarvam
text-to-speech → played in the browser. One turn at a time, so replies are slower than
the real phone line will be.

## Files
- `index.php`: the dashboard page
- `api.php`: login, settings, test-call backend, call log
- `lib.php`: helpers, the agent's instructions (`SYSTEM_PROMPT`) and greeting
- Saved data (settings, call log, training) lives in `ivr-data/` next to the website folder, outside
  what a deploy replaces. `data/` inside this folder is only the fallback, blocked from the web and not in git

## Notes
- Forgot the password: delete `settings.json` in the `ivr-data` folder (File Manager, one level above
  `public_html`) and set up again.
- The folder can be moved to another path or site as it is. Copy the `ivr-data` folder
  to keep the settings and call log.
- Prices: the owner types his own list on the Products and prices page (`products.json` in the data folder). She says exactly those prices; the website is not read.
- Call email: after every real phone call a summary goes to the team for that kind of call (`MAIL_TO` in `lib.php`), with a copy to `MAIL_COPY`.
- GPS servers: on a renewal call she looks the vehicle number up on the three tracking servers (read only) and tells the expiry date. The server keys are typed on the GPS servers page and kept in `settings.json`, never in this code.
- Caller memory: when a mobile number calls again within 30 days she is given the end of its last call.
- After a phone call: the call is read once more to see what it was. Complaints, new bookings, re-adding and other requests become an unassigned task in TaskManager (`TASK_URL` in `lib.php`); renewals are only emailed. Every call is emailed to the right team.
- Recordings: the call server keeps every answered phone call as one sound file with both voices (`rec/` beside `server.js` on the VPS, 30 days). Call history plays it through a short-lived pass (`rec_token`, `rec_check`).
- Service areas: the owner lists where each technician works from and a service distance. When a caller says a place she checks it on the map (Google with the owner's Maps key, otherwise the free OpenStreetMap search) and learns whether it is inside the service area.
- Not built yet: leads page, staff transfer.

## Live call server (ivr/live/)
Talk tests use a small Node server on a VPS when it is reachable (`LIVE_URL` in `lib.php`), and fall
back to the turn-by-turn PHP path when it is not. The live server keeps one open connection per call:
audio streams to Sarvam speech-to-text while the caller talks, the reply streams back sentence by
sentence, and the caller can interrupt.

- Install or update on the VPS (as root): `curl -fsSL https://someswara.com/ivr/live/install.sh | bash`
- Remove: `curl -fsSL https://someswara.com/ivr/live/install.sh | bash -s -- remove`
- Logs: `journalctl -u bgt-call -n 50`
- Apart from call recordings it stores nothing. Per call it trades a one-time token with `api.php` for the Sarvam key, voice,
  language and instructions, and sends the transcript back the same way.

## Phone line (Exotel)
Real calls reach the same live server at `PHONE_URL` (`lib.php`). The dashboard's Phone line page shows
the full address with its secret key; it goes into an Exotel Voicebot applet (default 8000 Hz).
`phone_config` in `api.php` checks the key and the caller's number: in "test numbers only" other callers
hear a call-back message and the call ends. Phone calls are saved in the call log with the caller's number.

## Outgoing calls (renewal reminders)

- Page: Outgoing calls. The owner pastes the Vobiz Auth ID and Auth Token (kept in `settings.json`, never in the code) and can make a test call.
- Who is called is decided by TaskManager (WhatsApp Renewals page, "AI renewal calls"): customers who got the WhatsApp reminder and have not paid after the set days, one call per customer mobile for all their vehicles, up to three tries about two hours apart. TaskManager keeps the list, the calling hours and the on/off switch.
- The call server nudges `api.php?action=out_tick` every 30 seconds. Each nudge asks TaskManager (`ai-call-task.php`, `call_next`, same key as for tasks) for the next call and places at most one through the Vobiz calling API (`POST /api/v1/Account/{auth_id}/Call/`). The job is kept in `out.json` for a day.
- When the customer picks up, Vobiz fetches the usual Answer URL with `&out=tm<job id>`; `phone_config` then gives the reminder as the opening line (the vehicle number for one vehicle, the count for two or more). The call server reads the answer (yes, later or no, wrong person) and says a fixed line, reports it with `out_result`, and ends the call. The result goes back to TaskManager (`call_result`); on a yes TaskManager sends the WhatsApp pay link again.
- A yes is emailed to the sales address with "send the payment link". No task is created for these calls.


## Business profiles (Hamara Service)

- The dashboard serves two businesses. The switch is at the top of the side menu; the choice is kept in the browser and every request then carries `&biz=hs`. Without it everything is Bharat GPS Tracker, exactly as before.
- Hamara Service has its own Answer URL key (`settings.json` → `hs.phone_key`), so a phone call is known by its key. Its test numbers, voice, greeting, rules and examples (`training_hs.json`) and "What she knows" text are its own. Its calls carry `biz: hs` and show only in its call history.
- On these calls she only explains (`HS_PROMPT` in `lib.php`): no booking, no task, no email, no outgoing calls. The default knowledge (`HS_KNOW`) was written from the hamaraservice.com catalogue and can be edited on the "What she knows" page.
- Language is automatic. The call server gets one prompt and one language code per language (`HS_LANGS`, eleven languages) and `plain: true`, which switches off the Bharat GPS fixed scripts and bookings. It follows the caller by the script of their words (`detectAny` in `server.js`, version 37).

## Masked calls (test version)

- Page: Masked calls (Bharat GPS Tracker). Pairs of one technician mobile and one customer mobile are typed there and kept in `mask.json`.
- Before the call server streams a Vobiz call to her, it asks `api.php?action=mask_find` (phone key, caller number). If the caller is in a pair, it answers Vobiz with `<Dial callerId="the Vobiz number"><Number>the other mobile</Number></Dial>`, so the two talk and each sees only the Vobiz number. Anyone else gets the AI agent as before.
- Vobiz posts the result (`DialStatus`) to `api.php?action=mask_done`, shown under "Latest masked calls".
- TaskManager sets a pair with `POST api.php?action=mask_set` (`auth` = the SHA-256 it keeps of the call-agent key, `tech`, `cust`, `note`; `remove=1` drops the pair). The newest pair of a technician is the customer his next call reaches; a customer reaches the technician of their newest pair.
- Both voices are recorded by Vobiz (`<Record recordSession>` before the Dial); `mask_rec` copies the file into the data folder and `mask_audio` plays it for the logged-in owner.
- Customer Care (Masked calls page, section 2): when a care mobile is saved, a customer who calls is rung through to Customer Care instead of the technician (`<Dial digitsMatchBLeg="0,1,…" callbackUrl=mask_key action=/vobiz/care>`). A key pressed by Customer Care reaches `mask_key`, which moves the customer's side of the call with the Vobiz transfer API to `mask_fwd` (a Dial to the customer's own technician for 0, or the technician saved on keys 1 to 9) and ends Customer Care's side. If Customer Care does not pick up, the call server's `/vobiz/care` hands the call to the AI agent.
