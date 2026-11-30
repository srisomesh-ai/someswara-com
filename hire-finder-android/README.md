# Hire Finder (Android app)

Helps you find people who are open to work on LinkedIn and keep track of them, without
scraping LinkedIn. You do the browsing; the app prepares the searches and keeps your shortlist.

## Tabs
- **Find**: pick a role and city, then open ready-made searches in the LinkedIn app:
  people with "open to work", the latest #OpenToWork posts, "immediate joiner" posts, the role's
  hashtag, and a Google search of public profiles.
- **Shortlist**: in LinkedIn, tap **Share** on a profile or post and choose **Hire Finder**. The
  app saves the link and name. Add their phone/email if they shared it, a status (New → Messaged →
  Replied → Interview → Hired), notes and a follow-up date. Buttons: open profile, WhatsApp with a
  ready message, call, copy message, edit. Import your own LinkedIn Connections.csv
  (Settings → Data privacy → Get a copy of your data). Save or share everything as CSV.
- **Job post**: writes a job ad from the role, salary, experience and your WhatsApp number, with
  links to post it on LinkedIn, Apna, WorkIndia and Naukri.

Data stays in the app (`candidates.json` in app storage).

## Build
JDK 17+, Android SDK platform 35 and build-tools 35.
```
echo "sdk.dir=/path/to/android-sdk" > local.properties
./gradlew assembleRelease
```
Output: `app/build/outputs/apk/release/app-release.apk` (signed with the build machine's debug key).
