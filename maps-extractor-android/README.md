# Maps Extractor (Android app)

Phone version of the Maps Business Extractor Chrome extension. Opens Google Maps inside the app,
reads the search results, and saves business name, phone, website, address, category, rating,
reviews, plus code, coordinates and the Maps link.

## Install
1. Copy `maps-extractor.apk` (repo root) to the phone, or download it there, and tap it.
2. Allow "Install unknown apps" for your file manager / browser when Android asks.
3. If Play Protect warns about an unknown developer, tap **More details → Install anyway**.

## Use
1. In the app, search Google Maps as usual, e.g. `plumbers in Visakhapatnam`.
2. Choose **Full details** (opens every place, about 1–2 s each) or untick it for a quick list read
   (about 100 places in 30 s, but some categories don't show phones in the list).
3. Set **Max**, tap **Start**. The screen stays on while it runs; tap **Stop** any time.
4. Tap **Results** to filter by search, then **Save CSV** (to Downloads), **Share CSV**,
   **Share vCard**, **Add to Contacts**, **Copy phones** or **Share list**.
   Tapping a phone number opens the dialer.

### City run (a whole city, hands-free)
1. Tap **City run**. Type the city (e.g. `Hyderabad`), optionally a list of areas (one per line,
   e.g. `Ameerpet`, `Kukatpally`), and keep or edit the 47 built-in business types.
2. Tap **Start new**. The app runs every search (type × area) one after another, with full details
   if that box is ticked. Keep the phone on charge with the app open; the screen stays on.
3. Tap **Stop** to pause. Progress is saved, so after a stop, crash or restart tap
   **City run → Resume** to carry on from the same search.
4. Export from **Results** as usual. Without full details it's about 1 minute per search;
   with full details add 1–2 s per new business.

Results from every search are kept in the app (duplicates merged) until **Clear all**.

## How it works
- A WebView loads `google.com/maps` with a desktop browser identity, which gives the results list
  layout the scripts read (it still fits the phone screen).
- `assets/list.js` scrolls the list and sends each card to the app.
- For full details the app loads each place's own page and `assets/details.js` reads the phone,
  website, full address and plus code. The app keeps the queue, so page reloads don't matter.
- Data is stored only in the app (`places.json` in app storage). No server.

## Build
Needs JDK 17+ and the Android SDK (platform 35, build-tools 35).
```
echo "sdk.dir=/path/to/android-sdk" > local.properties
./gradlew assembleRelease
```
The APK is at `app/build/outputs/apk/release/app-release.apk`. It is signed with the build
machine's debug key, so an APK built on another machine can't update an installed copy:
export your data, uninstall, then install the new one.

## Notes
- If Google changes the Maps page and fields come back empty, update the selectors in
  `assets/list.js` and `assets/details.js` (same as the Chrome extension's `scraper.js`).
- Automated collection is against Google's Terms of Service; keep runs modest and follow
  TRAI/DPDP rules when contacting businesses.
