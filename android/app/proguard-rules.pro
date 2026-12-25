# Aplikasi tidak memakai reflection / JavascriptInterface, aturan default sudah cukup.
# Hapus log debug di build rilis.
-assumenosideeffects class android.util.Log {
    public static int v(...);
    public static int d(...);
}
