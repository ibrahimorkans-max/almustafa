# Mobile

- **`secure_app/`**: the MillNexa secure app for Android. It is the mill's web app in a window where
  screenshots and screen recording are blocked. See `secure_app/README.md`.
- Planned (phase 10): an offline-first Flutter app with encrypted SQLite (SQLCipher), biometric unlock and remote
  wipe, using the same sync API as the PWA (phase 2), authenticating with the device-bound token flow in
  `/api/v1/auth/*` (platform `android` / `ios`).
