# Name Dial

An ad-free Android phone app (dialer) that shows caller names in the call log,
even for numbers you have not saved.

## Why

Since November 2026, Indian networks (Jio, Airtel, Vi, BSNL) show the caller's
registered name on incoming calls (CNAP). Most phone apps show it only while the
phone rings; the call log shows a bare number. Name Dial saves that name on the
phone when the call arrives and shows it in Recents, on missed-call
notifications, on the keypad, and when you call the number back.

## How it works

- Becomes the default phone app (Android "Phone app" role), so Android hands it
  every call through `InCallService` (`CallService.kt`).
- Reads the network name from `Call.Details.getCallerDisplayName()` (and, as a
  fallback, any CNAP-like extra) and stores it in a local SQLite table keyed by
  the last 10 digits (`NameStore.kt`).
- Call log = Android's own call log + saved contacts + those stored names.
  Contact names always win; network names carry a green "network name" tag.
- Names are kept only on the phone. Nothing is uploaded; no ads, no internet permission.

## Features

Recents (grouped, missed in red, long-press: SMS, copy, save contact with the
name filled in, set/forget name, delete), keypad (shows whose number you typed),
contacts search, in-call screen (answer/decline, mute, speaker/Bluetooth, keypad
tones, hold, swap calls, choose SIM, proximity screen-off), incoming-call
full-screen pop-up, missed-call notification with name and Call back.

Menu → Diagnostics shows exactly what the network sent for the last 10 calls,
to check where the name arrives on a given phone.

## Limits

- Only calls received while Name Dial is the phone app get a name; older log
  entries stay as numbers.
- The name is the SIM's registered (KYC) name, which can be a family member or a company.
- Android only.

## Build

Built by GitHub Actions on every push to `main` touching `name-dial/`; the APK is
published to the `name-dial-latest` release. Fixed signing key
(`app/release.jks`) so new APKs install over old ones.
