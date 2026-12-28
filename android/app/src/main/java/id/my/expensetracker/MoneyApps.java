package id.my.expensetracker;

import java.util.Arrays;
import java.util.HashSet;
import java.util.Set;
import java.util.regex.Pattern;

/** Saringan di HP: hanya notifikasi yang lolos di sini yang dikirim ke server. */
final class MoneyApps {

    /** Sama dengan config/money_apps.php di website (dicek oleh test). */
    private static final Set<String> PACKAGES = new HashSet<>(Arrays.asList(
            "com.bca",
            "com.bca.mybca.omni.android",
            "com.bcadigital.blu",
            "id.co.bcasyariah.bsya",
            "id.co.bri.brimo",
            "id.co.bankraya.apps",
            "id.bmri.livin",
            "id.bni.wondr",
            "id.co.btn.mobilebanking.android",
            "com.bsm.activity2",
            "co.id.bankbsi.superapp",
            "id.co.cimbniaga.mobile.android",
            "net.myinfosys.PermataMobileX",
            "com.ocbcnisp.onemobileapp",
            "com.dbank.mobile",
            "com.dbs.id.pt.digitalbank",
            "com.jago.digitalBanking",
            "com.bnc.finance",
            "id.co.bankbkemobile.digitalbank",
            "com.btpn.dc",
            "com.alloapp.yump",
            "com.krom.android",
            "id.aladinbank.mobile",
            "id.dana",
            "ovo.id",
            "com.gojek.gopay",
            "com.gojek.app",
            "com.shopeepay.id",
            "com.shopee.id",
            "com.telkom.mwallet",
            "com.ada.astrapay",
            "com.isaku.app",
            "id.flip"
    ));

    private static final Pattern AMOUNT =
            Pattern.compile("\\b(rp|idr)\\s*\\.?\\s*\\d", Pattern.CASE_INSENSITIVE);

    private static final Pattern SECRET = Pattern.compile(
            "\\b(otp|kode (verifikasi|rahasia|akses|otorisasi)|verification code|passcode)\\b",
            Pattern.CASE_INSENSITIVE);

    private MoneyApps() {}

    static boolean isMoneyApp(String packageName) {
        // "adb shell cmd notification post" untuk uji coba, hanya di build debug.
        return PACKAGES.contains(packageName)
                || (BuildConfig.DEBUG && "com.android.shell".equals(packageName));
    }

    static boolean mentionsMoney(String text) {
        return AMOUNT.matcher(text).find() && !SECRET.matcher(text).find();
    }
}
