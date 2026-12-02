# Hire Finder (Android app)

Helps you and your staff find people who are open to work on LinkedIn and keep track of them.
You browse LinkedIn inside the app; one tap on **Save this person** captures the profile or
#OpenToWork post on screen. The app never browses, scrolls or opens profiles by itself.

## Built-in LinkedIn browser
- **Open LinkedIn in the app** (Find tab) or tap any search card. Sign in with email and password
  (Google sign-in is blocked inside apps).
- On a profile: **Save this person** reads name, headline, location, the "Open to work" badge, the
  About text and the link. On a post: the author, their headline, the post text, and any phone
  number or email written in it. A confirm box lets you fix anything before saving.
- Selecting text on the page before tapping Save puts that text in Notes.
- Saving the same profile again updates it instead of adding a duplicate.

## Excel and team sheet
- **Download Excel / Share Excel** creates a real .xlsx (bold, frozen header). CSV is also available.
- **Team sheet**: Shortlist tab → Team sheet. Copy the setup script into a Google Sheet's Apps Script,
  deploy it as a Web app (Execute as: Me, Access: Anyone), and paste the /exec link on every staff
  phone with each person's name. Every save is sent to the sheet; rows are matched by profile link.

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
