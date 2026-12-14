# HamaraService sign-up forms

Two public forms and an admin page for HamaraService (home-services marketplace, Visakhapatnam).

| Page | For | Link to share |
|---|---|---|
| `book.html` | Customers who need a service | someswara.com/hamaraservice/book.html |
| `join.html` | Workers who want to join as providers | someswara.com/hamaraservice/join.html |
| `index.html` | Start page with both choices | someswara.com/hamaraservice/ |
| `admin.html` | You and your team | someswara.com/hamaraservice/admin.html |

## Use it
1. Open `admin.html`. The first visit asks you to choose the admin password.
2. Share the form links (WhatsApp status, Facebook, QR posters). Add `?src=poster`, `?src=facebook` etc.
   to see in the admin page where each sign-up came from.
3. Admin page: call or WhatsApp each person in one tap, set the status, write notes, assign a provider
   to a customer request, and download Excel (CSV). Settings: an email address to get every new sign-up.

## How it works
- Every form has a required consent box ("you can call or WhatsApp me"). The optional "send me offers" box
  is stored as `offers` = Yes/No; only send promotions to people with Yes.
- Customers' requests show the verified/active providers who do that service in that area.
- Each person who signs up gets a share link with their ID (`?ref=`), so you can see who referred whom.
- Providers who sign up again with the same mobile update their entry instead of adding a second one.
- Spam guards: hidden field robots fill, 8 sign-ups per internet address per hour, custom request header.
- The forms ask no Aadhaar, bank or medical details; IDs are checked in person.

## Files
- `lists.js`: services (English + Telugu), areas, statuses and the WhatsApp number. Edit here.
- `form.css`, `form.js`: the two forms. `admin.js`: the admin page.
- `api.php`, `lib.php`: saving sign-ups, login, settings.
- Data (`customers.json`, `providers.json`, `settings.json`) lives in `hs-data/` next to the website folder,
  outside what a deploy replaces. `data/` here is only the fallback, blocked from the web and not in git.
- Forgot the password: delete `settings.json` in `hs-data` (File Manager, one level above `public_html`).
- To run it on hamaraservice.com instead, copy this folder there as it is (needs PHP).
