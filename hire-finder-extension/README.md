# Hire Finder (Chrome extension)

Desktop version of the Hire Finder Android app. Saves the LinkedIn profile or #OpenToWork post
you are looking at to a hiring shortlist, with Excel export and an optional shared team Google Sheet.
It only reads the page on screen when you click the icon; it never browses LinkedIn by itself.

## Install
1. Unzip `hire-finder-extension.zip` (repo root).
2. Open `chrome://extensions`, switch on **Developer mode**, click **Load unpacked**, choose the folder.
3. Pin the icon (puzzle piece → pin).

## Use
- **Find**: choose role and city; each search opens in a new tab (people open to work, latest
  #OpenToWork posts, immediate joiners, role hashtag, Google search of public profiles).
- On a LinkedIn profile or post, click the icon: the form opens filled in (name, headline,
  location, Open to work, About/post text, phone and email if written in a post). Check it, **Save**.
  Select text on the page before clicking to put it in Notes.
- **Shortlist**: status, follow-ups, notes, copy a ready message, **Download Excel**, CSV,
  import your LinkedIn Connections.csv (use **Open in a tab** for file import).
- **Team sheet**: same Google Apps Script setup as the app (Shortlist → Team sheet). Every save is
  also sent to the sheet, so the extension and the phone app can fill the same sheet.
- **Job post**: writes a job ad and links to LinkedIn, Apna, WorkIndia and Naukri.

## Files
`popup.html`, `app.js` and `capture.js` are generated from the Android app by `build.py`
(`python3 build.py`), so fixes made there carry over. `shim.js` maps the app's bridge to Chrome
APIs; `ext.css` sizes the popup.
