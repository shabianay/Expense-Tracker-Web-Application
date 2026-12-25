# Expense Tracker — Aplikasi Android (APK)

Aplikasi Android ini membuka website https://expensetracker.my.id/ di WebView.
Data & login tetap di server Laravel, jadi setiap update website langsung terlihat di aplikasi
tanpa perlu build APK ulang.

## Build APK

Butuh Android SDK (sudah terpasang lewat Android Studio). Dari folder `android/`:

```bash
# Windows (Git Bash / PowerShell): pakai JDK bawaan Android Studio
export JAVA_HOME="/c/Program Files/Android/Android Studio/jbr"
./gradlew assembleRelease
```

Hasil: `app/build/outputs/apk/release/app-release.apk`

## Ganti URL / versi

- URL website: `APP_URL` di `gradle.properties`
- Versi: `versionCode` (naikkan +1 tiap rilis) dan `versionName` di `app/build.gradle`

## Kunci penandatangan (PENTING)

`release.jks` + `keystore.properties` dipakai untuk menandatangani APK dan **tidak di-commit**.
Simpan backup keduanya di tempat aman. Kalau hilang, APK versi baru tidak bisa
meng-update aplikasi yang sudah terpasang (harus uninstall dulu), dan tidak bisa update di Play Store.
