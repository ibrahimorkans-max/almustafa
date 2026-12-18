# MillNexa secure app (Android)

The mill's system (the PWA at `/admin`) inside an Android window that **cannot be captured**:

- Android refuses **screenshots and screen recordings** of the app (`FLAG_SECURE`, set in
  `android/app/src/main/kotlin/.../MainActivity.kt`). Casting to a TV shows black, and the recent-apps list
  shows a blank card.
- Only the mill's own site opens inside; any other link opens in the phone's browser.
- Sign-in, uploads with the camera and the phone's location (for the "only inside the mill" sign-in rule) work
  as in the browser.
- **Files are not saved on the phone**, because they would leave the secure window. Printing and downloads are
  for the office computer.
- No backups of the app's data; https only.

A web page or PWA cannot block a phone's own screenshot. Only an app like this one can, and only on Android.
On iPhone, no app can block a screenshot.

## Installing on a phone

1. Copy `MillNexa-secure.apk` to the phone (WhatsApp it to yourself, a USB cable or Google Drive).
2. Open it. Android asks to allow installing from that app (*Install unknown apps*). Allow it once.
3. Open **MillNexa**, type the mill's address (e.g. `https://erp.yourmill.com`) and sign in as usual.

To make the screenshot block effective, staff should use only this app on their phones. In the Owner's sign-in
rules, *new phones and computers must be approved* keeps other browsers out.

## Building (on the build PC)

Needs Flutter, the Android SDK and Java 17.

```bash
flutter build apk --release
```

The address can be built in, so nobody types it:

```bash
flutter build apk --release --dart-define=SERVER_URL=https://erp.yourmill.com
```

The APK is `build/app/outputs/flutter-apk/app-release.apk`.

**Signing:** `android/key.properties` points to the release keystore in `app/storage/app/private/android/`.
Both are kept out of git. Keep a copy of the keystore and its password in a safe place: an update to the app
must be signed with the same key, or phones refuse to install it over the old one. Without `key.properties`,
the build is signed with the debug key, which is for testing only.

Android build tools: AGP 8.11 with Gradle 8.14 (`flutter_inappwebview` does not build with AGP 9 yet).
