# Ironeye Booking (WordPress plugin)

Booking pages with the Ironeye logo, a video and an appointment calendar connected to Google Calendar.

* Install: download `ironeye-booking.zip` from the latest [release](../../releases/latest) → WordPress → Plugins → Add New → Upload Plugin.
* Shortcodes: `[ironeye_booking id="123"]` (full page) and `[ironeye_booking_calendar id="123"]` (calendar only). Each calendar's shortcodes are shown in **Ironeye Booking → Calendars**.
* Google Calendar setup instructions and the redirect URL are in **Ironeye Booking → Google Calendar**.

## Releasing an update

```bash
bin/release.sh 1.0.1 "Short description of the change"
```

This bumps the version, commits and pushes to `main`. Whenever the version on `main` changes, the
**Release** GitHub Action builds `ironeye-booking.zip` and publishes release `v1.0.1`. (Editing the
version by hand in `ironeye-booking.php` – header and `IEB_VERSION` – and `readme.txt` works too.) Sites running the plugin then see the update in
**Dashboard → Updates** (or install it automatically if auto-updates are switched on for the plugin).
If this repository is private, each site needs a read-only GitHub token in **Ironeye Booking → Settings**.

## Development

* `bin/build-zip.sh` builds `dist/ironeye-booking.zip` locally.
* `php tests/integration-test.php /path/to/wordpress` runs the integration tests against a disposable
  WordPress install with the plugin active (Google and GitHub calls are mocked).
