# Coin Live

Android home-screen widget (wide 4×2) showing a selected crypto coin's live USD price in big numbers.

- Price source: Delta Exchange India public API (`api.india.delta.exchange/v2`), no key needed
- Refreshes every 5 s (or 10 s, set in the app) while the screen is on, via a foreground service
- 24h % change, 24h high/low, 24h sparkline (hourly candles + live price)
- Pick / change coin: on adding the widget, or long-press widget → reconfigure
- Tap widget = refresh now

Built by GitHub Actions on every push to `main`; APK is published to the `latest` release.
Fixed signing key (`app/release.jks`) so new APKs install over old ones.
