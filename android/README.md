# Expense Tracker — Aplikasi Android (APK)

Aplikasi Android ini membuka website https://expensetracker.my.id/ di WebView.
Data & login tetap di server Laravel, jadi setiap update website langsung terlihat di aplikasi
tanpa perlu build APK ulang.

Yang dikerjakan aplikasi sendiri (bukan website):

- **Rekap Notifikasi Uang**: `MoneyNotificationListener` membaca notifikasi, `MoneyApps` menyaring,
  `SendNotificationsJob` mengirim. Aktifkan dari menu Rekap Notifikasi di aplikasi.
- **Foto struk**: membuka kamera / galeri untuk tombol Scan struk.

Android 13+ membatasi akses notifikasi untuk aplikasi dari file APK. Kalau tombol izinnya abu-abu: Info aplikasi >
menu titik tiga > **Izinkan setelan terbatas**.

Sebagian HP (Xiaomi, OPPO, vivo) menghentikan layanan ini walau izinnya menyala. Aplikasi menyambungkannya lagi
setiap dibuka, dan menampilkan peringatan kalau gagal. Pengguna perlu menyalakan **Mulai otomatis** (Autostart).

Uji coba dengan build debug (menerima notifikasi dari `adb shell`):

```bash
./gradlew assembleDebug -PAPP_URL=http://10.0.2.2:8000/   # server lokal, dari emulator
adb shell "cmd notification post -t 'GoPay' tes 'Pembayaran Rp25.000 ke Kopi Kenangan berhasil'"
```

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
